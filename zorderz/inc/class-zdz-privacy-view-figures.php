<?php
/**
 * ZDZ_Privacy_View_Figures -- totals an account at the level "Aggregate figures" may read, and how such a reply is masked.
 *
 * Charts answers the account at that level with totals over groups of a few customers or more: never a name, a row or a
 * list. This class is Privacy View's side of it:
 *
 *   the door    Charts' own class says which requests are the account's (FIELDS: action => fields) and whether its door
 *               is open for this account now (pv_open()). Both are asked directly, never through a filter anyone could
 *               answer. Without the class, without the level, or with any answer but exactly true: closed.
 *   one reply   in the one reply to a request the gate let by, a number the reply gives as a figure of its own stays a
 *               figure, although the ledger may hold it as an invoice number; and Charts' own labels (towns, products)
 *               are spared the rule that GUESSES names. Every rule that KNOWS a person or reads a contact detail, a street
 *               or a document runs as in every other reply. After that reply, every masking is the ordinary one.
 *   the chat    where the account's chat is totals only (ZDZ_Privacy_View::chat_aggregate()), the chat names, for each of
 *               its own answers the reply carries, the figures and labels written in it (ZANA_Agg_Lane::chat_figures()).
 *               They hold for exactly those texts and for nothing else in the reply.
 *
 * A LABEL SHIELDS ITSELF AND NOTHING ELSE, and only from the guess: the name rule, the same guess inside a machine value,
 * and the second reader. It is never set aside from the other rules, so a label that is also somebody's name is still
 * coded where the rules know the person. And it is taken only when it is no person this site knows, no contact detail and
 * no document (label_ok()), and stands in the reply where a label stands (places_in()).
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Privacy_View_Figures {

	/** The chat's replies that can carry totals; the chat's lane may name more (REPLY_ACTIONS). */
	const CHAT_ACTIONS = array( 'zana_send_message', 'zana_load_session' );
	/** What one reply of the chat may name: entries, and for each its text, numbers and labels. More, or longer: dropped. */
	const CHAT_MAX = array( 'entries' => 300, 'text_bytes' => 262144, 'numbers' => 5000, 'labels' => 1000, 'number_bytes' => 32, 'label_bytes' => 1000 );
	/** The figures of a reply's "total", by name: a number under any other name there is no figure. */
	const TOTAL_KEYS = array( 'value', 'customers', 'jobs', 'revenue' );
	/** Names read from one ledger table at most; a list this long may have been cut short, so it counts as unreadable. */
	const NAMES_MAX = 60000;
	/** A number near one of these words reads as a document's number, whatever else it is. */
	const DOC_WORDS = '(?:invoices?|invs?|estimates?|ests?|quot\w*|jobs?|refs?|references?|p\.?\s?o\.?|pos|w\.?\s?o\.?|work\s*orders?|bills?|billing|docs?|documents?|receipts?|orders?|tickets?|statements?|payments?|no\.|nr\.?|nbr|numbers?|num|ids?|\x{2116}|n[\x{BA}\x{B0}]|facturas?|cotizaci[o\x{F3}]n(?:es)?|presupuestos?|recibos?|folios?|cases?|accounts?|claims?|contracts?)';
	/** Characters nobody sees; taken out before a number's neighbours are read. */
	const UNSEEN = '\p{Cf}\p{Co}\p{Cn}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{E0100}-\x{E01EF}';

	/** The classes asked: Charts' totals door, the hub's client (for its "not reachable" sentence), and the chat's lane. */
	private static $door = 'ZCH_Agg';
	private static $hub  = 'ZCH_Hub_Client';
	private static $lane = 'ZANA_Agg_Lane';

	private static $let       = '';       // the admin-ajax action the gate let by in this request, once the whole request had passed
	private static $asked     = false;    // the door is being asked (a door that asks back gets "no")
	private static $done      = false;    // a totals reply has been masked: every later masking of this request is the ordinary one
	private static $numbers   = array();  // while a totals reply (or one of the chat's texts) is masked: the numbers it explains itself (digits => true)
	private static $labels    = array();  // ... its labels, longest first
	private static $patterns  = null;     // ... and the patterns that find them (worked out on first use)
	private static $places    = null;     // ... and where its own words stand: array( labels, whole, zips ); null outside such a reply
	private static $one_words = null;     // the ledger's one-word customer names, read once a request; false: not readable
	private static $scope     = null;     // while the chat's reply is masked: text => its figures
	private static $chat_asked = false;   // the chat's lane is being asked
	private static $chat_done = false;    // the chat's reply has been masked with its figures

	/** Forget what this request noted (tests). */
	public static function forget() {
		self::$let        = '';
		self::$asked      = false;
		self::$done       = false;
		self::$one_words  = null;
		self::$scope      = null;
		self::$chat_asked = false;
		self::$chat_done  = false;
		self::clear();
	}

	private static function clear() {
		self::$numbers  = array();
		self::$labels   = array();
		self::$patterns = null;
		self::$places   = null;
	}

	/* ================================================================== the door */

	/** Is a totals door of the agreed shape on this site? */
	private static function has_door() {
		return class_exists( self::$door ) && method_exists( self::$door, 'guard' ) && method_exists( self::$door, 'pv_open' );
	}

	/** The account's requests for totals, each with its fields, as the door names them. Empty without one. */
	public static function rows() {
		$rows = self::has_door() && defined( self::$door . '::FIELDS' ) ? constant( self::$door . '::FIELDS' ) : array();
		return is_array( $rows ) ? $rows : array();
	}

	/** Is this action a request for totals? */
	public static function is_action( $action ) {
		return is_string( $action ) && '' !== $action && isset( ZDZ_Privacy_View::figures_rows()[ $action ] );
	}

	/**
	 * Is the door open for this account now (the signed-in user by default)? Only while its level is "Aggregate figures",
	 * and only for the person signed in: the answer is about THIS session's passkey, and asking may wait for the hub, so
	 * an administrator's page that asks about the account gets "no" at once. Any answer but exactly true, any error, and
	 * a door that asks back while it is being asked: no.
	 */
	public static function ready( $user_id = null ) {
		if ( ZDZ_Privacy_View::before_sign_in() ) {
			return false;   // too early to ask who is signed in
		}
		$me  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$uid = null === $user_id ? $me : (int) $user_id;
		if ( $uid <= 0 || $uid !== $me || ZDZ_Privacy_View::LEVEL_AGG !== ZDZ_Privacy_View::level( $uid ) || self::$asked || ! self::has_door() ) {
			return false;
		}
		self::$asked = true;
		try {
			$open = new ReflectionMethod( self::$door, 'pv_open' );
			if ( ! $open->isPublic() || ! $open->isStatic() || $open->getNumberOfParameters() < 1 ) {
				return false;   // a door that cannot be told whose account it is asked about
			}
			return true === call_user_func( array( self::$door, 'pv_open' ), $uid );
		} catch ( \Throwable $e ) {
			return false;
		} finally {
			self::$asked = false;
		}
	}

	/** The gate's own word: it let this action by, the whole request read ('' when it begins to judge one). */
	public static function let_by( $action ) {
		self::$let = (string) $action;
	}

	public static function was_let_by( $action ) {
		return '' !== self::$let && $action === self::$let;
	}

	/** The action this request names, when the gate let exactly that one by; else ''. */
	private static function action() {
		if ( 'ajax' !== ZDZ_Privacy_View::request_kind() || ! function_exists( 'get_current_user_id' ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- read only to know whose reply this is; compared with the gate's own word
		$a = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? $_REQUEST['action'] : '';
		return self::was_let_by( $a ) ? $a : '';
	}

	/** Is this a request for totals that the gate let by, from the account at the level? */
	public static function request() {
		$a = self::action();
		if ( '' === $a || ! self::is_action( $a ) ) {
			return false;
		}
		$uid = (int) get_current_user_id();
		return $uid > 0 && ZDZ_Privacy_View::LEVEL_AGG === ZDZ_Privacy_View::level( $uid );
	}

	/* ================================================================== one totals reply */

	/** Is the reply about to be masked the one reply of a request for totals? */
	public static function reply_due() {
		return ! self::$done && self::request();
	}

	/** That reply's masking begins: what it explains itself, where its labels stand, and which labels are taken. */
	public static function begin( $buffer ) {
		self::clear();
		$d              = json_decode( trim( (string) $buffer ), true );
		$data           = is_array( $d ) && is_array( $d['data'] ?? null ) ? $d['data'] : null;
		self::$numbers  = self::numbers_in( $data );
		self::$places   = self::places_in( $data );
		$given          = array();
		try {
			$given = function_exists( 'apply_filters' ) ? apply_filters( 'zdz_privacy_view_own_names', array() ) : array();
		} catch ( \Throwable $e ) {
			$given = array();
		}
		self::$labels = self::placed( self::taken( is_array( $given ) ? $given : array() ) );
	}

	/** ... and is done: from here on every masking of this request is the ordinary one. */
	public static function end() {
		self::clear();
		self::$done = true;
	}

	/** While such a reply is masked: the numbers it explains itself (digits => true). Otherwise none. */
	public static function numbers() {
		return self::$numbers;
	}

	/**
	 * The numbers a totals reply explains itself, taken ONLY from its own figure fields: each row's figure
	 * (data.rows[*][2]), the figures of data.total by name, the least group (5 to 99), its postal codes (zips_in()), and
	 * the N of "the last N months". Never a number that stands anywhere else: in a text, a label, a key, a field of another
	 * name. A body without that shape explains nothing.
	 */
	private static function numbers_in( $data ) {
		$out = array();
		if ( ! is_array( $data ) || ! is_array( $data['rows'] ?? null ) || array_values( $data['rows'] ) !== $data['rows'] ) {
			return $out;
		}
		$num = function ( $v ) use ( &$out ) {
			if ( is_int( $v ) ) {
				$out[ ltrim( (string) $v, '-' ) ] = true;
			} elseif ( is_float( $v ) && is_finite( $v ) && floor( $v ) === $v && abs( $v ) < 1e15 ) {
				$out[ sprintf( '%.0f', abs( $v ) ) ] = true;
			}
		};
		foreach ( $data['rows'] as $r ) {
			if ( is_array( $r ) && 4 === count( $r ) && array_values( $r ) === $r ) {   // a row is a list of four: period, group, figure, small
				$num( $r[2] );
			}
		}
		$total = is_array( $data['total'] ?? null ) ? $data['total'] : array();
		foreach ( self::TOTAL_KEYS as $k ) {
			$num( $total[ $k ] ?? null );
		}
		foreach ( self::least_groups( $data ) as $m ) {
			if ( $m <= 99 ) {   // a least group is written with one or two digits
				$num( $m );
			}
		}
		foreach ( self::zips_in( $data ) as $z ) {
			$out[ $z ] = true;
		}
		$spec = is_array( $data['spec'] ?? null ) ? $data['spec'] : array();
		foreach ( is_array( $spec['periods'] ?? null ) ? $spec['periods'] : array() as $p ) {
			if ( is_string( $p ) && 1 === preg_match( '/\Alast_(\d{1,3})[my]\z/', $p, $pm ) ) {
				$out[ $pm[1] ] = true;
			}
		}
		return $out;
	}

	/** The least group a reply names (5 or more), in either of its two places. */
	private static function least_groups( array $data ) {
		$out = array();
		foreach ( array( $data['min_customers'] ?? null, is_array( $data['meta'] ?? null ) ? ( $data['meta']['min_customers'] ?? null ) : null ) as $m ) {
			if ( is_int( $m ) && $m >= 5 && $m <= 1000000 ) {
				$out[] = $m;
			}
		}
		return $out;
	}

	/** A reply's postal codes, four to six digits each: those its spec filters by; in one grouped by postal code, also the
	 *  code each group is, or begins with. */
	private static function zips_in( array $data ) {
		$spec = is_array( $data['spec'] ?? null ) ? $data['spec'] : array();
		$list = is_array( $spec['filters'] ?? null ) && is_array( $spec['filters']['zips'] ?? null ) ? $spec['filters']['zips'] : array();
		if ( is_array( $data['split'] ?? null ) && 'zip' === ( $data['split']['key'] ?? null ) ) {
			foreach ( is_array( $data['groups'] ?? null ) ? $data['groups'] : array() as $g ) {
				$z      = self::zip_place( $g );
				$list[] = $z ? $z[0] : $g;
			}
		}
		return array_values( array_filter( $list, function ( $z ) {
			return is_string( $z ) && 1 === preg_match( '/\A\d{4,6}\z/', $z );
		} ) );
	}

	/** "10010 Springfield": array( the code, the place ), or null. */
	private static function zip_place( $s ) {
		return is_string( $s ) && 1 === preg_match( '/\A(\d{4,6}) ([^\d].*)\z/su', $s, $z ) ? array( $z[1], $z[2] ) : null;
	}

	/**
	 * Where a totals reply's own words stand:
	 *   labels  the texts a label must be, whole, to be taken: each group and chip, the measure, split and grain, the head
	 *           of a "read as" line, a note or the message when it is one of Charts' fixed sentences, the place after a
	 *           group's postal code, the X of a chip "Not X", and in the reply that lists the choices, each choice;
	 *   whole   each group and chip exactly as written, and
	 *   zips    the reply's postal codes (both for zip_group()).
	 */
	private static function places_in( $data ) {
		$out = array( 'labels' => array(), 'whole' => array(), 'zips' => array() );
		if ( ! is_array( $data ) ) {
			return $out;
		}
		$add = function ( $x, $whole = false ) use ( &$out ) {
			if ( is_string( $x ) && '' !== trim( $x ) ) {
				$out['labels'][ trim( $x ) ] = true;
				if ( $whole ) {
					$out['whole'][ $x ] = true;
				}
			}
		};
		foreach ( is_array( $data['groups'] ?? null ) ? $data['groups'] : array() as $g ) {
			$add( $g, true );
			$z = self::zip_place( $g );
			if ( $z ) {
				$add( $z[1] );
			}
		}
		foreach ( is_array( $data['chips'] ?? null ) ? $data['chips'] : array() as $c ) {
			$l = is_array( $c ) ? ( $c['label'] ?? null ) : null;
			$add( $l, true );
			if ( is_string( $l ) && 0 === strpos( $l, 'Not ' ) ) {
				$add( substr( $l, 4 ) );
			}
		}
		foreach ( array( 'measure', 'split', 'grain' ) as $k ) {
			$add( is_array( $data[ $k ] ?? null ) ? ( $data[ $k ]['label'] ?? null ) : null );
		}
		foreach ( is_array( $data['read_as'] ?? null ) ? $data['read_as'] : array() as $line ) {
			$at = is_string( $line ) ? strpos( $line, ': ' ) : false;
			if ( false !== $at && $at > 0 ) {
				$add( substr( $line, 0, $at ) . ':' );
			}
		}
		$fixed = self::fixed_sentences( $data );   // any other note or message is free text, read as such
		foreach ( is_array( $data['notes'] ?? null ) ? $data['notes'] : array() as $n ) {
			if ( is_string( $n ) && isset( $fixed[ $n ] ) ) {
				$add( $n );
			}
		}
		if ( is_string( $data['message'] ?? null ) && isset( $fixed[ $data['message'] ] ) ) {
			$add( $data['message'] );
		}
		if ( is_array( $data['filters'] ?? null ) && isset( $data['measures'] ) ) {
			$f = $data['filters'];
			foreach ( array( 'areas', 'regions', 'zip_places', 'products', 'work_types' ) as $k ) {
				foreach ( is_array( $f[ $k ] ?? null ) ? $f[ $k ] : array() as $x ) {
					$add( $x );
				}
			}
			foreach ( is_array( $f['tags'] ?? null ) ? $f['tags'] : array() as $g ) {
				$add( is_array( $g ) ? ( $g['group'] ?? null ) : null );
				foreach ( is_array( $g ) && is_array( $g['tags'] ?? null ) ? $g['tags'] : array() as $x ) {
					$add( $x );
				}
			}
			foreach ( array( 'measures', 'grains', 'splits' ) as $k ) {
				foreach ( is_array( $data[ $k ] ?? null ) ? $data[ $k ] : array() as $p ) {
					$add( is_array( $p ) ? ( $p['label'] ?? null ) : null );
				}
			}
		}
		foreach ( self::zips_in( $data ) as $z ) {
			$out['zips'][ $z ] = true;
		}
		return $out;
	}

	/** The sentences Charts itself writes into a reply: its notes (with the reply's least group) and its fixed messages. */
	private static function fixed_sentences( array $data ) {
		$out = array();
		if ( ! class_exists( self::$door ) ) {
			return $out;
		}
		$least = self::least_groups( $data );
		$min   = $least ? (int) end( $least ) : 5;
		$notes = defined( self::$door . '::NOTES' ) ? constant( self::$door . '::NOTES' ) : array();
		foreach ( is_array( $notes ) ? $notes : array() as $n ) {
			if ( is_string( $n ) ) {
				$out[ str_replace( '%%', '%', str_replace( '%d', (string) $min, $n ) ) ] = true;
			}
		}
		foreach ( array( 'REFUSAL', 'NOT_HERE', 'TOO_BIG', 'BUSY', 'FAILED', 'STALE' ) as $c ) {
			$s = defined( self::$door . '::' . $c ) ? constant( self::$door . '::' . $c ) : null;
			if ( is_string( $s ) ) {
				$out[ $s ] = true;
			}
		}
		$out[ 'fewer than ' . $min ] = true;
		try {
			// what is said while the hub does not answer
			if ( class_exists( self::$hub ) && is_callable( array( self::$hub, 'unavailable' ) ) ) {
				$u = call_user_func( array( self::$hub, 'unavailable' ) );
				if ( is_array( $u ) && is_array( $u['error'] ?? null ) && is_string( $u['error']['message'] ?? null ) ) {
					$out[ $u['error']['message'] ] = true;
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return $out;
	}

	/* ================================================================== a number that may stay */

	/**
	 * May a number the reply explains stay as written at byte $at of $t? Not when it reads as a document's number: a
	 * document word, or a "#", stands within about 12 characters before or after it ("Ref 1002", "1002 (invoice)"). Not
	 * when it is part of a link, a path, a query or an attribute's value. The neighbours are read twice, as written and as
	 * they would look (full-width letters as plain ones, any run of spaces as one), with the characters nobody sees taken
	 * out. A text this cannot read, or a run of more than 2 KB without a space: it does not stay. One of the reply's own
	 * postal codes, said to be one right before it, is no document's number for the word before that ("Jobs in ZIP 10010").
	 */
	public static function may_stay( $t, $at, $len ) {
		$pre  = substr( $t, max( 0, $at - 400 ), min( $at, 400 ) );
		$post = substr( $t, $at + $len, 400 );
		// a character split at the cut (counted in bytes) is taken off first, so both pieces stay UTF-8
		$pre  = (string) preg_replace( '/\A[\x80-\xBF]+/', '', $pre );
		$post = (string) preg_replace( '/[\xC0-\xFF][\x80-\xBF]*\z/', '', $post );
		$pre  = self::seen( $pre );
		$post = self::seen( $post );
		if ( null === $pre || null === $post ) {
			return false;
		}
		// the 80 characters next to the number, by walking the bytes
		for ( $i = strlen( $pre ), $c = 0; $i > 0 && $c < 80; ) {
			--$i;
			if ( 0x80 !== ( ord( $pre[ $i ] ) & 0xC0 ) ) {
				++$c;
			}
		}
		$pre = substr( $pre, $i );
		for ( $i = 0, $c = 0, $n = strlen( $post ); $i < $n; ++$i ) {
			if ( 0x80 !== ( ord( $post[ $i ] ) & 0xC0 ) && ++$c > 80 ) {
				break;
			}
		}
		$post = substr( $post, 0, $i );
		if ( '' !== $pre && false !== strpos( '=/?&#%+', substr( $pre, -1 ) ) ) {
			return false;
		}
		// an attribute's or a query's value: ="1002, = 1002, href=...1002
		if ( 0 !== preg_match( '/(?:=\s?["\'\x{FF02}\x{FF07}]?|(?<![\p{L}\p{N}])(?:href|src)\s?=\s?\S*)\z/iu', $pre ) ) {
			return false;
		}
		$np = self::looks( $pre );
		$nq = self::looks( $post );
		if ( null === $np || null === $nq ) {
			return false;
		}
		$word = '(?:(?<![\p{L}\p{N}])' . self::DOC_WORDS . '(?![\p{L}\p{N}])|[#\x{FF03}\x{FE5F}])';
		$zip  = is_array( self::$places ) && isset( self::$places['zips'][ substr( $t, $at, $len ) ] )
			&& 1 === preg_match( '/(?<![\p{L}\p{N}])(?:zips?|zip codes?|postal codes?|postcodes?) (?:\d{4,6}(?:,| and| or| &)? ){0,12}\z/iu', $np );
		foreach ( array( array( $pre, $post ), array( $np, $nq ) ) as $look ) {
			if ( ( ! $zip && 0 !== preg_match( '/' . $word . '.{0,12}\z/isu', $look[0] ) ) || 0 !== preg_match( '/\A.{0,12}?' . $word . '/isu', $look[1] ) ) {
				return false;   // a document word near it, or a text the pattern cannot read
			}
		}
		return ! self::in_a_link( $t, $at, $len );
	}

	/** A text without the characters nobody sees, its control characters read as spaces; null when it is not UTF-8. */
	private static function seen( $s ) {
		$s = preg_replace( '/[' . self::UNSEEN . ']+/u', '', (string) $s );
		return null === $s ? null : preg_replace( '/[\p{Cc}\p{Zl}\p{Zp}]/u', ' ', $s );
	}

	/** A text as it would look: compatibility forms as their plain letters, any run of spaces as one; null when unreadable. */
	private static function looks( $s ) {
		$n = class_exists( 'Normalizer' ) ? Normalizer::normalize( $s, Normalizer::FORM_KC ) : $s;
		return is_string( $n ) ? preg_replace( '/[\s\p{Z}]+/u', ' ', $n ) : null;
	}

	/** Does the run of text without spaces around the number look like a web address, a path or a query (or is it too long to say)? */
	private static function in_a_link( $t, $at, $len ) {
		$lo    = max( 0, $at - 2048 );
		$left  = substr( $t, $lo, $at - $lo );
		$from  = -1;
		$right = substr( $t, $at + $len, 2048 );
		$to    = -1;
		foreach ( array( ' ', "\n", "\t", "\r" ) as $sp ) {
			$k = strrpos( $left, $sp );
			if ( false !== $k ) {
				$from = max( $from, $k + 1 );
			}
			$k = strpos( $right, $sp );
			if ( false !== $k ) {
				$to = -1 === $to ? $k : min( $to, $k );
			}
		}
		if ( ( -1 === $from && $lo > 0 ) || ( -1 === $to && strlen( $t ) > $at + $len + 2048 ) ) {
			return true;
		}
		$run = substr( $left, max( 0, $from ) ) . substr( $t, $at, $len ) . ( -1 === $to ? $right : substr( $right, 0, $to ) );
		// any "/" or "scheme:" in the run, "www.", a query, a %-escape, an entity
		return 0 !== preg_match( '#/|(?<![a-z0-9+.\-])[a-z][a-z0-9+.\-]*:|www\.|[?&][^\s=&]*=|%[0-9a-f]{2}|&[a-z]+;#iu', $run );
	}

	/**
	 * Is this text, which reads like a street ("10010 Example Point"), a postal code's group of the totals reply being
	 * masked? Only when its place is on the site's own list of places, and it is, whole, one of the reply's groups or
	 * chips, or its digits are a postal code the reply filters by.
	 */
	public static function zip_group( $s, array $known_places ) {
		if ( ! is_array( self::$places ) ) {
			return false;
		}
		$s = rtrim( (string) $s, '., ' );
		$z = self::zip_place( $s );
		return null !== $z && isset( $known_places[ mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $z[1] ) ) ) ] )
			&& ( isset( self::$places['whole'][ $s ] ) || isset( self::$places['zips'][ $z[0] ] ) );
	}

	/* ================================================================== the labels */

	/** Of the labels given, those label_ok() takes, trimmed, once each, longest first. */
	private static function taken( array $given ) {
		$out = array();
		foreach ( $given as $g ) {
			if ( is_string( $g ) && ! isset( $out[ trim( $g ) ] ) && self::label_ok( $g ) ) {
				$out[ trim( $g ) ] = true;
			}
		}
		$out = array_map( 'strval', array_keys( $out ) );
		usort( $out, function ( $a, $b ) { return mb_strlen( $b ) - mb_strlen( $a ); } );
		return $out;
	}

	/** Of the labels taken, those that stand, whole, where this reply holds a label. */
	private static function placed( array $labels ) {
		$places = is_array( self::$places ) ? self::$places['labels'] : array();
		return array_values( array_filter( $labels, function ( $l ) use ( $places ) {
			return isset( $places[ trim( (string) $l ) ] );
		} ) );
	}

	/**
	 * May a label be spared the guess? Not when it is shorter than 3 or longer than 200 characters; a contact detail or a
	 * document (an "@", a telephone's shape, five digits in a row, seven digits in all); a tag, or a web address's shape;
	 * a person this site knows (the whole label, or any run of two or more of its words, on the coder's lists or a team
	 * member; any one word a customer the ledger names in one word); or anything the rules that know a person or read a
	 * detail would change when it stands alone. When the lists cannot be read, or the ledger's is empty, nothing is
	 * taken: a ledger that could not be read looks the same from here as one that holds nobody.
	 */
	private static function label_ok( $x ) {
		$x = trim( (string) $x );
		if ( mb_strlen( $x ) < 3 || mb_strlen( $x ) > 200 || false !== strpos( $x, '@' ) ) {
			return false;
		}
		if ( 0 !== preg_match( '/\d{5}|(?<!\d)\(?\d{3}\)?[\s.\-]{0,2}\d{3}[\s.\-]{1,2}\d{4}(?!\d)/', $x ) || preg_match_all( '/\d/', $x ) >= 7
			|| 0 !== preg_match( '/\d+[^\p{L}\d]+\d+[^\p{L}\d]+\d+|\d{3}[^\p{L}\d]{1,3}\d{4}/u', $x ) ) {
			return false;
		}
		if ( 1 !== preg_match( '/^[^<>\x{E000}-\x{F8FF}]+$/u', $x ) || ( false !== strpos( $x, '.' ) && false === strpos( $x, ' ' ) ) ) {
			return false;   // (text that is not UTF-8 too)
		}
		try {
			$idx = ZDZ_Privacy_View::coder_lists();
			$one = self::one_words();
			if ( ! is_array( $idx ) || ! is_array( $idx['ledger'] ?? null ) || ! $idx['ledger'] || ! is_array( $one ) ) {
				return false;
			}
			$other = is_array( $idx['other'] ?? null ) ? $idx['other'] : array();
			$team  = is_array( $idx['team'] ?? null ) ? $idx['team'] : array();
			$w     = array_values( array_filter( explode( ' ', ZDZ_Privacy_View::norm( $x ) ), 'strlen' ) );
			$k     = count( $w );
			if ( 0 === $k ) {
				return false;
			}
			$whole = implode( ' ', $w );
			if ( isset( $idx['ledger'][ $whole ] ) || isset( $other[ $whole ] ) || ZDZ_Privacy_View::staff_exact( $x ) > 0 ) {
				return false;
			}
			foreach ( $w as $word ) {
				if ( isset( $one[ $word ] ) ) {
					return false;
				}
			}
			for ( $len = 2; $len <= $k; $len++ ) {
				for ( $i = 0; $i + $len <= $k; $i++ ) {
					$run = implode( ' ', array_slice( $w, $i, $len ) );
					if ( isset( $idx['ledger'][ $run ] ) || isset( $other[ $run ] ) || isset( $team[ $run ] ) ) {
						return false;
					}
				}
			}
			return ZDZ_Privacy_View::rules_leave( $x );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** The ledger's tables, as the coder reads them (its filter, its way of cleaning a name). */
	private static function ledger_tables() {
		$mine = defined( 'ZDZ_Private::LEDGER_TABLES' ) ? ZDZ_Private::LEDGER_TABLES : array( 'zana_ledger_invoices', 'zana_ledger_estimates' );
		$list = function_exists( 'apply_filters' ) ? apply_filters( 'zdz_private_ledger_tables', $mine ) : $mine;
		return array_values( array_filter( array_map( function ( $t ) {
			return is_scalar( $t ) ? (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $t ) ) : '';
		}, is_array( $list ) ? $list : $mine ), 'strlen' ) );
	}

	/**
	 * The customers the ledger names in ONE word: the coder's lists keep only names of two words or more, so no rule
	 * codes them, and a label holding one would be spared the guess that hides it. Read once a request from the tables
	 * that exist; false when one that exists could not be read, or may have been cut short.
	 */
	private static function one_words() {
		if ( null !== self::$one_words ) {
			return self::$one_words;
		}
		global $wpdb;
		self::$one_words = false;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return false;
		}
		$out = array();
		foreach ( self::ledger_tables() as $t ) {
			$table = ( $wpdb->prefix ?? 'wp_' ) . $t;
			if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				continue;   // not there: it names nobody
			}
			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the table's name is WordPress's prefix and letters, digits and _ only (ledger_tables()); the limit is a constant
			$rows = $wpdb->get_results( "SELECT DISTINCT customer_name FROM {$table} WHERE customer_name <> '' LIMIT " . (int) self::NAMES_MAX, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
			if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) || count( $rows ) >= self::NAMES_MAX ) {
				return false;
			}
			foreach ( $rows as $r ) {
				$k = ZDZ_Privacy_View::norm( (string) ( is_array( $r ) ? ( $r['customer_name'] ?? '' ) : ( $r->customer_name ?? '' ) ) );
				if ( '' !== $k && false === strpos( $k, ' ' ) ) {
					$out[ $k ] = true;
				}
			}
		}
		return self::$one_words = $out;
	}

	/** Are any labels to be spared now? */
	public static function has_labels() {
		return array() !== self::$labels;
	}

	/**
	 * Where the labels taken stand in a text: byte spans [from, to), each a whole label, in any case, never inside a longer
	 * word. A text this cannot read has none.
	 */
	public static function label_spans( $s ) {
		if ( ! self::$labels || ! is_string( $s ) || '' === $s ) {
			return array();
		}
		if ( null === self::$patterns && ! self::make_patterns() ) {
			return array();
		}
		$out = array();
		foreach ( self::$patterns as $rx ) {
			if ( preg_match_all( $rx, $s, $mm, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $mm[0] as $x ) {
					$out[] = array( $x[1], $x[1] + strlen( $x[0] ) );
				}
			}
		}
		return $out;
	}

	/** A few patterns of at most about 16 KB each, longest label first. One that will not compile: no label is spared. */
	private static function make_patterns() {
		self::$patterns = array();
		$part = array();
		$size = 0;
		$last = count( self::$labels ) - 1;
		foreach ( self::$labels as $i => $l ) {
			$q      = preg_quote( (string) $l, '/' );
			$part[] = $q;
			$size  += strlen( $q ) + 1;
			if ( $size <= 16000 && $i !== $last ) {
				continue;
			}
			$rx = '/(?<![\p{L}\p{N}])(?:' . implode( '|', $part ) . ')(?![\p{L}\p{N}])/iu';
			if ( false === @preg_match( $rx, '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a pattern that does not compile is answered here, once
				self::$patterns = array();
				self::$labels   = array();
				return false;
			}
			self::$patterns[] = $rx;
			$part = array();
			$size = 0;
		}
		return true;
	}

	/** Is the byte span [from, to) inside one of the spans given? */
	public static function in_spans( array $spans, $from, $to ) {
		foreach ( $spans as $sp ) {
			if ( $sp[0] <= $from && $to <= $sp[1] ) {
				return true;
			}
		}
		return false;
	}

	/* ================================================================== the chat's answers made of totals */

	/** The chat's replies that may carry totals: Core's two, and what the chat's lane names. */
	private static function chat_actions() {
		$more = class_exists( self::$lane ) && defined( self::$lane . '::REPLY_ACTIONS' ) ? constant( self::$lane . '::REPLY_ACTIONS' ) : array();
		return array_merge( self::CHAT_ACTIONS, array_filter( is_array( $more ) ? $more : array(), 'is_string' ) );
	}

	/**
	 * For the chat's reply being masked now: which of its texts are answers made of totals, and which figures and labels
	 * each holds (text => figures); null when the reply is masked like any other. Asked only when all of this holds: no
	 * such reply has been masked in this request yet; the gate let this very chat request by; the account's chat is
	 * totals only; the totals door is open for it now. Then the chat's lane is asked once, directly, whose account and
	 * which reply it is about. Nothing it calls may print here. Any error: null.
	 */
	public static function chat_entries() {
		$a = self::$chat_done || self::$chat_asked ? '' : self::action();
		if ( '' === $a || ! in_array( $a, self::chat_actions(), true ) ) {
			return null;
		}
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 || ! ZDZ_Privacy_View::chat_aggregate( $uid ) || ! class_exists( self::$lane ) || ! method_exists( self::$lane, 'chat_figures' ) ) {
			return null;
		}
		$shown = function_exists( 'ini_get' ) ? ini_get( 'display_errors' ) : false;
		if ( false !== $shown && function_exists( 'ini_set' ) ) {
			@ini_set( 'display_errors', '0' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.display_errors_Disallowed -- this can run inside the output filter, where nothing may be printed; put back below
		}
		self::$chat_asked = true;
		try {
			$lane = new ReflectionMethod( self::$lane, 'chat_figures' );
			if ( ! $lane->isPublic() || ! $lane->isStatic() || $lane->getNumberOfParameters() < 2 || true !== self::ready( $uid ) ) {
				return null;
			}
			self::$chat_done = true;
			$got = call_user_func( array( self::$lane, 'chat_figures' ), $uid, $a );
			return is_array( $got ) ? self::entries_ok( $got ) : null;
		} catch ( \Throwable $e ) {
			return null;
		} finally {
			self::$chat_asked = false;
			if ( false !== $shown && function_exists( 'ini_set' ) ) {
				@ini_set( 'display_errors', (string) $shown ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.display_errors_Disallowed -- as it was
			}
		}
	}

	/** The lane's entries, each checked on its own; one that is not well formed is dropped. None left: null. */
	private static function entries_ok( array $got ) {
		if ( array_values( $got ) !== $got ) {
			return null;
		}
		$map = array();
		foreach ( array_slice( $got, 0, self::CHAT_MAX['entries'] ) as $e ) {
			$one = self::entry_ok( $e );
			if ( null !== $one && ! isset( $map[ $one[0] ] ) ) {
				$map[ $one[0] ] = $one[1];
			}
		}
		return $map ? $map : null;
	}

	/**
	 * One entry: exactly array( 'text' => ..., 'numbers' => list, 'labels' => list ), either list left out or not. Every
	 * number written as a figure is written ("412", "1,234", "15,413.50" with a currency sign or none); a leading zero only
	 * in a postal code. A number is kept only where it stands in that text as a whole token, a label only where it stands
	 * in it as written. Returns array( text, array( numbers, labels, whole ) ), or null.
	 */
	private static function entry_ok( $e ) {
		if ( ! is_array( $e ) || array_diff( array_keys( $e ), array( 'text', 'numbers', 'labels' ) ) ) {
			return null;
		}
		$text = $e['text'] ?? null;
		if ( ! is_string( $text ) || '' === $text || strlen( $text ) > self::CHAT_MAX['text_bytes'] || 1 !== preg_match( '//u', $text ) ) {
			return null;
		}
		$out = array( 'numbers' => array(), 'labels' => array(), 'whole' => array() );
		foreach ( array( 'numbers', 'labels' ) as $k ) {
			$list = $e[ $k ] ?? array();
			if ( ! is_array( $list ) || array_values( $list ) !== $list || count( $list ) > self::CHAT_MAX[ $k ] ) {
				return null;
			}
			foreach ( $list as $x ) {
				if ( ! is_string( $x ) || '' === $x || strlen( $x ) > self::CHAT_MAX[ 'numbers' === $k ? 'number_bytes' : 'label_bytes' ] || 1 !== preg_match( '//u', $x ) ) {
					return null;
				}
				if ( 'numbers' === $k ) {
					if ( 1 !== preg_match( '/\A\p{Sc}?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?\z/u', $x ) || ( 1 === preg_match( '/\A\p{Sc}?0\d/u', $x ) && 1 !== preg_match( '/\A0\d{3,5}\z/', $x ) ) ) {
						return null;
					}
					if ( 1 === preg_match( '/\A\d+\z/', $x ) && 1 === preg_match( '/(?<![\d.,$])' . $x . '(?!\d|[.,]\d)/', $text ) ) {
						$out['numbers'][ $x ] = true;   // digits alone: the only form a document rule ever codes on its own
					}
					continue;
				}
				$t = trim( $x );
				if ( '' === $t ) {
					return null;
				}
				if ( false === strpos( $text, $t ) ) {
					continue;
				}
				$out['labels'][ $t ] = true;
				$z = self::zip_place( $t );
				if ( $z ) {
					$out['whole'][ $t ]               = true;
					$out['labels'][ trim( $z[1] ) ] = true;
				}
			}
		}
		$out['labels'] = array_map( 'strval', array_keys( $out['labels'] ) );
		return $out['numbers'] || $out['labels'] ? array( $text, $out ) : null;
	}

	/** Masks one reply of the chat ($fn) with those entries in reach; for_text() applies each to its own text. */
	public static function scoped( array $map, $fn ) {
		self::$scope = $map;
		try {
			return $fn();
		} finally {
			self::$scope = null;
		}
	}

	public static function in_scope() {
		return null !== self::$scope;
	}

	/**
	 * A text of that reply is being masked ($fn does it): when it is, as it came, exactly one entry's text, that entry's
	 * figures and labels hold while this text alone is masked, by the totals reply's own rules. Otherwise null: masked
	 * like any other text.
	 */
	public static function for_text( $text, $fn ) {
		$figs = is_string( $text ) && is_array( self::$scope ) ? ( self::$scope[ $text ] ?? null ) : null;
		if ( ! is_array( $figs ) ) {
			return null;
		}
		$map         = self::$scope;
		self::$scope = null;   // the masking of this text reaches no other entry
		self::clear();
		self::$numbers = $figs['numbers'];
		self::$places  = array( 'labels' => array_fill_keys( $figs['labels'], true ), 'whole' => $figs['whole'], 'zips' => array() );
		try {
			self::$labels = self::placed( self::taken( $figs['labels'] ) );
			return $fn();
		} finally {
			self::clear();
			self::$scope = $map;
		}
	}
}
