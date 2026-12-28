<?php
/**
 * ZDZ_Privacy_View_Links -- keys to public pages, and photo addresses, in what an account in Privacy View is sent.
 *
 * Some pages open for anyone who has their address: a receipt, an agreement to sign, a payment page, a shared document.
 * The last piece of such an address is the key, and the page behind it names a customer. An app that makes such pages
 * names the family on zdz_privacy_view_secret_links, and in everything the account is sent each key of that family is
 * taken out ("link-hidden-in-privacy-view"), whichever app's reply or text carries it. Only an address of the account's
 * own (a page an app opens to it: zdz_privacy_view_front_pages) stays, whole.
 *
 * A row is a path's name ('receipt': whatever follows /receipt/ is a key), or
 *   array(
 *     'path'   => 'receipt',      the address begins with it, after any other part ("vault/l" is two parts)
 *     'query'  => 'the_var',      the query variable that opens the same page on any address, where there is one
 *     'key'    => 'words',        words joined by "-"; or 'token': letters and digits in a row
 *     'whole'  => 4,              how many words, or characters, a whole key has (without it, a token split by line breaks
 *                                 goes with every piece that follows)
 *     'words'  => callable,       words only: the list the keys are drawn from (a list of lower-case words)
 *     'dashes' => true,           token only: "-" and "_" are characters of the key too
 *   )
 *
 * A key is found however an address can be written: its slashes escaped as JSON, an address or HTML writes them; an
 * invisible character, a <wbr> or a line break inside it; its words joined by spaces. Then what is left is read once more
 * the way a browser reads it (left()). A text a pattern cannot read, or one a key can still be read in, is refused:
 * the caller sends nothing.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Privacy_View_Links {

	/** What a key becomes: an address that opens nothing. */
	const GONE = 'link-hidden-in-privacy-view';
	/** A "/" as a text can carry it: plain; escaped as JSON escapes it, at any depth; inside another address ("%2F",
	 *  "%252F"); or as an HTML entity. Each piece is matched whole and never given back, so a run of thousands costs no
	 *  more than its length. */
	const SEP = '(?:(?<!\\\\)(?:\\\\)*+/|(?<!\\\\)(?:\\\\)++u002F|%(?:25)*+2F|&(?:amp;)*+(?:\#0*+47(?![0-9]);?|\#x0*+2F(?![0-9A-Fa-f]);?|sol;)|(?<!\\\\)(?:\\\\)++x2F)';
	/** What a reader passes over inside an address: <wbr>, a soft hyphen, a zero-width space or joiner, a word joiner, a
	 *  byte-order mark -- as characters, as entities, or as JSON writes them. */
	const UNSEEN = '(?:<wbr\b[^<>]*+>|&lt;wbr\s*/?&gt;|\xC2\xAD|\xE2\x80[\x8B-\x8D]|\xE2\x81\xA0|\xEF\xBB\xBF|&(?:amp;)*+(?:shy;?|\#0*+(?:173|820[3-5]|8288|65279)(?![0-9]);?|\#x0*+(?:AD|200[B-D]|2060|FEFF)(?![0-9A-Fa-f]);?)|(?<!\\\\)(?:\\\\)++u(?:00AD|200[B-D]|2060|FEFF))';
	/** What a browser drops from an address: tabs, line breaks and carriage returns, however a text writes them, and the
	 *  soft break of an e-mail's encoding ("=" at a line's end). */
	const BREAK_CHAR = '[\t\r\n]|(?<!\\\\)(?:\\\\\\\\)*+\\\\(?:[tnr]|u000[9aAdD])|&(?:amp;)*+(?:\#(?:0*+(?:9|1[03])|x0*+[9aAdD])(?![0-9A-Fa-f]);?|Tab;|NewLine;)';
	const BREAKS     = '(?:' . self::BREAK_CHAR . '|=(?:\r?\n|(?<!\\\\)(?:\\\\\\\\)*+\\\\r\\\\n|(?<!\\\\)(?:\\\\\\\\)*+\\\\n))++';
	/** A character or two an app drops beside a word of a key. */
	const STRAY = '[^\sA-Za-z0-9/?\#"<>&\\\\%]{0,2}';

	/** What stands between two words of a key that are joined by spaces. */
	const SPACES = '(?:\s|%20|\xC2\xA0|&(?:amp;)*+(?:\#0*+32;?|\#x0*+20;?|nbsp;?)|' . self::BREAKS . ')';

	/** The families as last read from the filter: array( rows => what it returned, families => as held to their shape ). */
	private static $made  = null;
	/** Each family's word list, read once: path => [ word => true ], or false when it is not one to be trusted. */
	private static $words = array();

	/** Forget what this request read (tests). */
	public static function forget() {
		self::$made  = null;
		self::$words = array();
	}

	/* ================================================================== the families */

	/** The families the apps name, each held to its shape; a row that is not one is dropped. */
	public static function families() {
		$rows = array_values( ZDZ_Privacy_View::added( 'zdz_privacy_view_secret_links', array() ) );
		if ( null !== self::$made && self::$made['rows'] === $rows ) {
			return self::$made['families'];
		}
		$out = array();
		foreach ( $rows as $r ) {
			$r    = is_array( $r ) ? $r : array( 'path' => $r );
			$path = is_string( $r['path'] ?? null ) ? strtolower( trim( $r['path'], '/' ) ) : '';
			if ( ! preg_match( '#\A[a-z0-9_\-]{2,40}(?:/[a-z0-9_\-]{1,40}){0,3}\z#', $path ) || isset( $out[ $path ] ) || count( $out ) >= 40 ) {
				continue;
			}
			$query = is_string( $r['query'] ?? null ) && preg_match( '/\A[A-Za-z][A-Za-z0-9_]{2,59}\z/', $r['query'] ) ? strtolower( $r['query'] ) : '';
			$kind  = in_array( $r['key'] ?? null, array( 'words', 'token' ), true ) ? $r['key'] : 'any';
			$whole = is_int( $r['whole'] ?? null ) ? $r['whole'] : 0;
			$known = $whole >= 8 && $whole <= 200;
			$whole = 'words' === $kind ? ( $whole >= 2 && $whole <= 20 ? $whole : 4 ) : ( $whole >= 8 && $whole <= 200 ? $whole : 32 );
			$out[ $path ] = array(
				'path'   => $path,
				'query'  => $query,
				'kind'   => $kind,
				'whole'  => $whole,
				'known'  => $known,
				'dashes' => 'token' === $kind && true === ( $r['dashes'] ?? false ),
				'words'  => 'words' === $kind && is_callable( $r['words'] ?? null ) ? $r['words'] : null,
			);
		}
		uksort( $out, function ( $a, $b ) { return strlen( $b ) - strlen( $a ); } );
		self::$made = array( 'rows' => $rows, 'families' => array_values( $out ) );
		return self::$made['families'];
	}

	/** A word as a pattern, with $gap allowed between its letters. */
	private static function spell( $word, $gap ) {
		return implode( $gap, array_map( function ( $c ) { return preg_quote( $c, '#' ); }, str_split( (string) $word ) ) );
	}

	/** A family's path as a pattern: each part spelled, the parts joined by a slash as $sep writes one. */
	private static function path_pattern( array $f, $sep, $gap ) {
		return implode( $gap . $sep . $gap, array_map( function ( $part ) use ( $gap ) { return self::spell( $part, $gap ); }, explode( '/', $f['path'] ) ) );
	}

	/** Its query variable as a pattern: PHP reads "." " " and "[" in a name as "_" too. */
	private static function query_pattern( array $f, $gap, $joint ) {
		return implode( $gap . $joint . $gap, array_map( function ( $part ) use ( $gap ) { return self::spell( $part, $gap ); }, explode( '_', $f['query'] ) ) );
	}

	/** Every family as one alternative, each in a group of its own (f0, f1 ...), so a match says whose it is. */
	private static function any_of( array $families, $pattern ) {
		$out = array();
		foreach ( $families as $i => $f ) {
			$p = $pattern( $f );
			if ( '' !== $p ) {
				$out[] = '(?<f' . $i . '>' . $p . ')';
			}
		}
		return implode( '|', $out );
	}

	private static function family_of( array $m, array $families ) {
		foreach ( $families as $i => $f ) {
			if ( isset( $m[ 'f' . $i ] ) && '' !== $m[ 'f' . $i ] ) {
				return $f;
			}
		}
		return null;
	}

	/** How many words more than its first any family's key can have, joined by spaces. */
	private static function more_words( array $families ) {
		$n = 0;
		foreach ( $families as $f ) {
			$n = 'words' === $f['kind'] && null !== $f['words'] ? max( $n, $f['whole'] - 1 ) : $n;
		}
		return $n;
	}

	/* ================================================================== is it a key? */

	/** The words of a key of words, as an app reads one: lower case, spaces, "_" and "+" as "-", anything else but letters dropped. */
	private static function words_of( $t ) {
		$c = strtolower( trim( (string) $t ) );
		$c = (string) preg_replace( '/[\s_+]+/', '-', $c );
		$c = (string) preg_replace( '/[^a-z\-]/', '', $c );
		$c = trim( (string) preg_replace( '/-+/', '-', $c ), '-' );
		return '' === $c ? array() : explode( '-', $c );
	}

	/** The list a family's words are drawn from, as a set; false when what it gives does not look like one. */
	private static function word_list( array $f ) {
		if ( ! array_key_exists( $f['path'], self::$words ) ) {
			$set = array();
			try {
				$raw = call_user_func( $f['words'] );
				$raw = is_string( $raw ) ? preg_split( '/\s+/', trim( $raw ) ) : $raw;
				$raw = is_array( $raw ) ? $raw : array();
				if ( array() !== $raw && array() === array_filter( array_keys( $raw ), 'is_int' ) ) {
					$raw = array_keys( $raw );   // keyed by word
				}
				foreach ( $raw as $w ) {
					$w = is_string( $w ) ? strtolower( trim( $w ) ) : '';
					if ( ! preg_match( '/\A[a-z]{2,24}\z/', $w ) ) {
						$set = array();
						break;
					}
					$set[ $w ] = true;
				}
			} catch ( \Throwable $e ) {
				$set = array();
			}
			self::$words[ $f['path'] ] = count( $set ) >= 50 ? $set : false;
		}
		return self::$words[ $f['path'] ];
	}

	/** Do these words, joined by spaces, make a whole key of this family (each on its list; without one, by their shape)? */
	private static function whole_words( array $f, array $words ) {
		if ( null === $f['words'] || count( $words ) !== $f['whole'] ) {
			return false;
		}
		$list = self::word_list( $f );
		foreach ( $words as $w ) {
			if ( is_array( $list ) ? ! isset( $list[ $w ] ) : ! preg_match( '/\A[a-z]{3,8}\z/', (string) $w ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Could this run open a page of the family, or be most of a key? Words: two or more, or letters and digits together (an
	 * older link may be a street's: "1450-example"). A token: half of a whole one in a row (12 to 20 characters), or three
	 * quarters of one with the joiners between its pieces taken out. Any other family: anything at all.
	 */
	private static function could_open( array $f, $t ) {
		$t = (string) $t;
		if ( 'any' === $f['kind'] ) {
			return '' !== trim( (string) preg_replace( '/[^A-Za-z0-9]+/', '', $t ) );
		}
		if ( 'words' === $f['kind'] ) {
			return count( self::words_of( $t ) ) >= 2 || ( 1 === preg_match( '/[A-Za-z]/', $t ) && 1 === preg_match( '/[0-9]/', $t ) );
		}
		$least = max( 12, min( 20, intdiv( $f['whole'], 2 ) ) );
		if ( $f['dashes'] ) {
			return (bool) preg_match( '/[A-Za-z0-9_\-]{' . $least . '}/', (string) preg_replace( '/[.~+]+/', '', $t ) );
		}
		return preg_match( '/[A-Za-z0-9]{' . $least . '}/', $t )
			|| preg_match( '/[A-Za-z0-9]{' . (int) ceil( $f['whole'] * 3 / 4 ) . '}/', (string) preg_replace( '/[._~+\-]+/', '', $t ) );
	}

	/**
	 * A token split by line breaks: how many of its pieces make a whole key exactly at a piece's end, and where the key
	 * ends in the last of them: array( pieces, at ); array( 0, 0 ) when they make none. The words on the line after the key
	 * are not counted, and ordinary lines rarely add up to exactly a key's length at a break. A family that gives no length:
	 * every piece, once together they are half a key or more.
	 */
	private static function pieces_make( array $f, array $pieces ) {
		if ( 'token' === $f['kind'] && ! $f['known'] ) {
			$n = count( $pieces );
			return $n > 1 && strlen( (string) preg_replace( '/[^A-Za-z0-9_\-]+/', '', implode( '', $pieces ) ) ) >= intdiv( $f['whole'], 2 )
				? array( $n, strlen( (string) end( $pieces ) ) ) : array( 0, 0 );
		}
		$cls  = $f['dashes'] ? 'A-Za-z0-9_\-' : 'A-Za-z0-9';
		$join = $f['dashes'] ? '.~+' : '-._~+';
		$have = 0;
		foreach ( 'token' === $f['kind'] ? array_values( $pieces ) : array() as $i => $p ) {
			$p = (string) $p;
			$n = strlen( (string) preg_replace( '/[^' . $cls . ']+/', '', $p ) );
			if ( $have + $n === $f['whole'] ) {
				return array( $i + 1, strlen( $p ) );
			}
			if ( $have + $n > $f['whole'] ) {
				// the key ends inside this piece: a key only when a joiner follows it there ("...-thanks")
				$need = $f['whole'] - $have;
				for ( $c = 0, $len = strlen( $p ); $c < $len; $c++ ) {
					if ( preg_match( '/[' . $cls . ']/', $p[ $c ] ) && 0 === --$need ) {
						return $c + 1 < $len && false !== strpos( $join, $p[ $c + 1 ] ) ? array( $i + 1, $c + 1 ) : array( 0, 0 );
					}
				}
				return array( 0, 0 );
			}
			$have += $n;
		}
		return array( 0, 0 );
	}

	/** Is this run a key already taken out, with at most one word after it ("...'s")? */
	private static function is_gone( $t ) {
		$t = strtolower( (string) $t );
		return 0 === strpos( $t, self::GONE ) && count( self::words_of( (string) substr( $t, strlen( self::GONE ) ) ) ) <= 1
			&& ! preg_match( '/[a-z0-9]{12}/', (string) substr( $t, strlen( self::GONE ) ) );
	}

	/** The address (below the site's home) of this family's page with this key, when an app opens it to the account itself; else ''. */
	private static function own_address( array $f, $key ) {
		if ( strlen( (string) $key ) > 200 || ! preg_match( '/\A[A-Za-z0-9_\-]+\z/', (string) $key ) ) {
			return '';
		}
		$a = '/' . $f['path'] . '/' . ( 'words' === $f['kind'] ? strtolower( (string) $key ) : (string) $key );
		return ZDZ_Privacy_View::own_page( $a ) ? $a : '';
	}

	/* ================================================================== taking them out */

	/**
	 * Every key of every family taken out of a text. $hold( string ) sets one text aside (the address of the account's own
	 * page, so no later rule changes a word of it). Throws when the text cannot be read, or a key can still be read in it.
	 */
	public static function take_out( $s, $hold ) {
		$families = self::families(); // phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.famRemoved -- a method of this class, not the removed fam extension
		if ( ! $families || false === strpbrk( $s, '/%&\\=' ) ) {
			return $s;
		}
		$may = false !== strpbrk( $s, "%&<\\\t\r\n" );   // an escape, a tag or a break may split the words
		foreach ( $families as $f ) {
			$may = $may || false !== stripos( $s, strtok( $f['path'], '/' ) ) || ( '' !== $f['query'] && false !== stripos( $s, strtok( $f['query'], '_' ) ) );
		}
		if ( ! $may ) {
			return $s;
		}
		// named once and called wherever they stand: between any two letters of a path there may be a gap
		$def  = '(?(DEFINE)(?<brk>' . self::BREAKS . ')(?<gap>(?:' . self::UNSEEN . '|(?&brk))*+)(?<sep>' . self::SEP . '))';
		$gap  = '(?&gap)';
		$path = function ( $f ) use ( $gap ) { return self::path_pattern( $f, '(?&sep)', $gap ); };
		$var  = function ( $f ) use ( $gap ) { return '' === $f['query'] ? '' : self::query_pattern( $f, $gap, '(?:[._ \[]|%20)' ); };
		$run  = '(?:[A-Za-z0-9_.~+\-]++|%(?!(?:25)*+(?:2F|26)))++';
		$span = '(?<span>' . $run . '(?:(?&brk)' . $run . '){0,32})';
		$ext  = '(?<ext>(?:' . self::STRAY . '(?:' . self::SPACES . '|[\-_+])++' . self::STRAY . '[A-Za-z]{2,24}[0-9]{0,2}(?![A-Za-z])){0,' . self::more_words( $families ) . '})';
		$last = '(?:(?<slash>(?&sep)(?=\?))?(?<query>\?[A-Za-z0-9_]{1,40}=[A-Za-z0-9_\-]{1,64}(?![A-Za-z0-9_&;=%\-]))|' . $ext . ')';
		$bare = implode( '|', array_map( $path, $families ) );
		$pats = array( '#' . $def . '(?<lead>(?&sep)' . $gap . '(?:' . self::any_of( $families, $path ) . ')' . $gap . '(?:(?&sep)' . $gap . ')++)(?!(?:' . $bare . ')' . $gap . '(?&sep))' . $span . $last . '#i' );
		$vars = self::any_of( $families, $var );
		if ( '' !== $vars ) {
			// the gap before "=" leaves out an e-mail's soft break, which would take the "=" itself
			$pats[] = '#' . $def . '(?<lead>(?:' . $vars . ')(?:' . self::UNSEEN . '|' . self::BREAK_CHAR . ')*+(?:=|%(?:25)*+3D)' . $gap . ')' . $span . $last . '#i';
		}
		$cb = function ( $m ) use ( $families, $hold ) {
			return self::one( $m, self::family_of( $m, $families ), $hold ); // phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.famRemoved -- a method of this class, not the removed fam extension
		};
		foreach ( $pats as $p ) {
			$r = preg_replace_callback( $p, $cb, $s, -1, $count, PREG_UNMATCHED_AS_NULL );
			if ( ! is_string( $r ) ) {
				throw new RuntimeException( 'secret links could not be read' );   // refused by the caller, never sent as it is
			}
			$s = $r;
		}
		self::left( $s, $families );
		return $s;
	}

	/** One address found: as it is, with its key taken out, or set aside whole when it is the account's own. */
	private static function one( array $m, $f, $hold ) {
		if ( null === $f ) {
			return $m[0];
		}
		$lead  = (string) $m['lead'];
		$span  = (string) $m['span'];
		$slash = (string) ( $m['slash'] ?? '' );
		$query = (string) ( $m['query'] ?? '' );
		$ext   = (string) ( $m['ext'] ?? '' );
		// the pieces of the run, between the breaks a browser drops
		$bits  = preg_split( '#(' . self::BREAKS . ')#', $span, -1, PREG_SPLIT_DELIM_CAPTURE );
		$bits  = is_array( $bits ) ? $bits : array( $span );
		$first = (string) $bits[0];
		$rest  = (string) substr( $span, strlen( $first ) );
		$tail  = '';
		if ( '' === $rest && preg_match( '#[._~+]+\z#', $first, $tm ) ) {
			$tail  = $tm[0];   // a full stop after a link ends the sentence, not the link
			$first = (string) substr( $first, 0, -strlen( $tail ) );
		}
		$one = rawurldecode( $first );
		if ( '' === $first || self::GONE === strtolower( $one ) ) {
			return $m[0];   // no key, or already taken out (a second pass)
		}
		// one word, then more after spaces, breaks or "-": a key when they make a whole one of the family's own words
		$more = $rest . $ext;
		$need = $f['whole'] - 1;
		if ( 'words' === $f['kind'] && null !== $f['words'] && '' === $tail && '' !== $more && 1 === count( self::words_of( $one ) )
			&& preg_match_all( '#\G' . self::STRAY . '(?:' . self::SPACES . '|[\-_+])++' . self::STRAY . '([A-Za-z]{2,24})[0-9]{0,2}(?![A-Za-z])#', $more, $wm, PREG_OFFSET_CAPTURE ) >= $need
			&& self::whole_words( $f, array_merge( self::words_of( $one ), array_map( 'strtolower', array_column( array_slice( $wm[1], 0, $need ), 0 ) ) ) ) ) {
			return $lead . self::GONE . (string) substr( $more, $wm[0][ $need - 1 ][1] + strlen( $wm[0][ $need - 1 ][0] ) );
		}
		if ( self::could_open( $f, $one ) ) {
			$mine = '' === $rest ? self::own_address( $f, $one ) : '';
			if ( '' !== $mine ) {
				return $lead . ( '' === $tail && ( '' === $query || ZDZ_Privacy_View::own_page_query( $mine, $query ) )
					? $hold( $first . $slash . $query ) : $hold( $first ) . $tail . $slash . $query ) . $ext;
			}
			return $lead . self::GONE . $tail . $rest . $slash . $ext;   // the key whole in its first piece; what its address asked for goes with it
		}
		if ( 'token' === $f['kind'] ) {
			$pieces = array();
			for ( $n = 0; $n < count( $bits ); $n += 2 ) {
				$pieces[] = rawurldecode( (string) $bits[ $n ] );
			}
			list( $k, $cut ) = self::pieces_make( $f, $pieces );
			if ( $k > 1 ) {
				// pieces 1 to k-1, and piece k up to where the key ends in it
				$used  = implode( '', array_slice( $bits, 0, 2 * ( $k - 1 ) ) ) . substr( (string) $bits[ 2 * ( $k - 1 ) ], 0, $cut );
				$after = (string) substr( $span, strlen( $used ) );
				return $lead . self::GONE . ( preg_match( '#[._~+]+\z#', $used, $lm ) ? $lm[0] : '' ) . $after . $slash . $query . $ext;
			}
		}
		return $m[0];   // too short to open a page, or one word and no more: not a key
	}

	/* ================================================================== read once more, as a browser would */

	/**
	 * The text as take_out() leaves it, read the way a browser or a person would read a link in it. A run after a family's
	 * path or query variable that could still open a page refuses the text (thrown), never sent. Nothing here changes it.
	 */
	private static function left( $s, array $families ) {
		$def   = '(?(DEFINE)(?<brk>' . self::BREAKS . ')(?<gap>(?&brk)*+))';
		$gap   = '(?&gap)';
		$run   = '[A-Za-z0-9_.~+\-\x80-\xFF]++';
		$span  = '(?<span>' . $run . '(?:(?&brk)' . $run . '){0,32})';
		$path  = function ( $f ) use ( $gap ) { return self::path_pattern( $f, '/', $gap ); };
		$var   = function ( $f ) use ( $gap ) { return '' === $f['query'] ? '' : self::query_pattern( $f, $gap, '[._ \[]' ); };
		$bare  = implode( '|', array_map( $path, $families ) );
		$paths = '/' . $gap . '(?:' . self::any_of( $families, $path ) . ')' . $gap . '/' . $gap . '(?!(?:' . $bare . ')' . $gap . '/)';
		$vars  = self::any_of( $families, $var );
		$leads = array( $paths );
		if ( '' !== $vars ) {
			$leads[] = '(?:' . $vars . ')(?:' . self::BREAK_CHAR . ')*+=' . $gap;
		}
		$more  = self::more_words( $families );
		foreach ( self::as_read( $s ) as $x ) {
			foreach ( $leads as $lead ) {
				$pats = array( '#' . $def . $lead . $span . '#i' );
				if ( $more > 0 ) {
					// words joined by spaces, breaks, "-", "_" or "+"
					$pats[] = '#' . $def . $lead . '(?<span>[A-Za-z]{2,24}[0-9]{0,2}(?:[^\sA-Za-z0-9/?\#"<>&\\\\]{0,2}(?:[\s_+\-]|(?&brk))++[^\sA-Za-z0-9/?\#"<>&\\\\]{0,2}[A-Za-z]{2,24}[0-9]{0,2}){1,' . $more . '})(?![A-Za-z])#i';
				}
				foreach ( $pats as $i => $p ) {
					if ( false === preg_match_all( $p, $x, $all, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL ) ) {
						throw new RuntimeException( 'secret links could not be read' );
					}
					foreach ( $all as $m ) {
						$f = self::family_of( $m, $families ); // phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.famRemoved -- a method of this class, not the removed fam extension
						if ( null !== $f && self::still_a_key( $f, (string) $m['span'], 1 === $i ) ) {
							throw new RuntimeException( 'a secret link could not be taken out' );   // refused by the caller
						}
					}
				}
			}
		}
	}

	/** Could this run, as a browser reads it, still open a page of the family that is not the account's own? */
	private static function still_a_key( array $f, $span, $spaced ) {
		if ( $spaced ) {
			if ( null === $f['words'] || 0 === stripos( $span, 'link-hidden' ) ) {
				return false;
			}
			return self::whole_words( $f, array_slice( self::words_of( (string) preg_replace( '#' . self::BREAKS . '#', ' ', $span ) ), 0, $f['whole'] ) );
		}
		$pieces = preg_split( '#' . self::BREAKS . '#', $span );
		$pieces = is_array( $pieces ) ? $pieces : array( $span );
		$t      = (string) preg_replace( '/[\x80-\xFF]+/', '', (string) $pieces[0] );   // (an app drops them all; what take_out() set aside is one)
		if ( '' === $t || self::is_gone( $t ) ) {
			return false;
		}
		if ( self::could_open( $f, $t ) ) {
			$key = 'words' === $f['kind'] ? implode( '-', self::words_of( $t ) ) : rtrim( $t, '._~+' );
			return '' === self::own_address( $f, $key );
		}
		return self::pieces_make( $f, $pieces )[0] > 1;
	}

	/**
	 * The views of a text a browser or a person would read: escapes, %-encoding and entities undone (three times at most),
	 * invisible characters taken out, "/./" and "//" read as "/"; and, when it has tags, the same with its tags taken out (a
	 * link whose words an inline tag splits still shows whole). None when no "/" or "=" is left in it.
	 */
	private static function as_read( $s ) {
		$v = preg_replace( '#(?<!\\\\)\\\\++(?=/)#', '', (string) $s );   // "\/" at any depth
		if ( is_string( $v ) && false !== strpos( $v, '\\' ) ) {
			$v = preg_replace_callback( '#(?<!\\\\)\\\\++(?:u([0-9a-fA-F]{4})|x([0-9a-fA-F]{2}))#', function ( $m ) {
				$c = mb_chr( (int) hexdec( '' !== $m[1] ? $m[1] : $m[2] ), 'UTF-8' );
				return false === $c ? '' : $c;
			}, $v );
		}
		for ( $i = 0; $i < 3 && is_string( $v ); $i++ ) {
			$w = rawurldecode( $v );
			if ( false !== strpos( $w, '&' ) ) {
				$w = preg_replace_callback( '/&#(?:[xX]([0-9a-fA-F]{1,8})|([0-9]{1,10}));?/', function ( $m ) {
					$cp = '' !== $m[1] ? hexdec( $m[1] ) : (float) $m[2];
					$c  = ( $cp > 0 && $cp <= 0x10FFFF ) ? mb_chr( (int) $cp, 'UTF-8' ) : false;
					return false === $c ? "\xEF\xBF\xBD" : $c;   // what a browser shows for a number that is no character
				}, $w );
				$w = is_string( $w ) ? preg_replace( '/&(?:amp;)*+shy;?/i', "\xC2\xAD", $w ) : null;
				$w = is_string( $w ) ? preg_replace( '/&(?:amp;)*+nbsp;?/i', "\xC2\xA0", $w ) : null;
				$w = is_string( $w ) ? html_entity_decode( $w, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : null;
			}
			if ( $w === $v ) {
				break;
			}
			$v = $w;
		}
		// Unicode's default ignorable characters, as bytes
		$unseen = '#\xC2\xAD|\xCD\x8F|\xD8\x9C|\xE1\x85[\x9F\xA0]|\xE1\x9E[\xB4\xB5]|\xE1\xA0[\x8B-\x8F]|\xE2\x80[\x8B-\x8F\xAA-\xAE]|\xE2\x81[\xA0-\xAF]|\xE3\x85\xA4|\xEF\xB8[\x80-\x8F]|\xEF\xBB\xBF|\xEF\xBE\xA0|\xF0\x9B\xB2[\xA0-\xA3]|\xF0\x9D\x85[\xB3-\xBA]|\xF3\xA0[\x80-\xBF][\x80-\xBF]#';
		$v = is_string( $v ) ? preg_replace( $unseen, '', $v ) : null;
		$v = is_string( $v ) ? preg_replace( '#<wbr\b[^<>]*+>#i', '', $v ) : null;
		$v = is_string( $v ) ? preg_replace( '#/(?:\.?/)++#', '/', $v ) : null;
		if ( ! is_string( $v ) ) {
			throw new RuntimeException( 'secret links could not be read' );
		}
		if ( false === strpbrk( $v, '/=' ) ) {
			return array();
		}
		$views = array( $v );
		if ( false !== strpos( $v, '<' ) ) {
			// the words a person sees: an inline tag taken out, any other tag read as a space
			$t = preg_replace( '#</?(?:b|strong|i|em|u|span|a|mark|small|font|sup|sub|abbr|s|del|ins|q|cite|wbr|bdi|bdo|time|data)\b[^<>]*+>#i', '', $v );
			$t = is_string( $t ) ? preg_replace( '#<[^<>]*+>#', ' ', $t ) : null;
			$t = is_string( $t ) ? preg_replace( '#/(?:\.?/)++#', '/', $t ) : null;
			if ( ! is_string( $t ) ) {
				throw new RuntimeException( 'secret links could not be read' );
			}
			$views[] = $t;
		}
		return $views;
	}

	/* ================================================================== photo addresses */

	/**
	 * The account's photo addresses are its own. A photo's address is the same for everyone, and a browser may keep a photo a
	 * team member opened: in a browser used by both, the account's page could be shown that kept, real photo without the
	 * server ever being asked. So in everything the account is sent, a photo's number is written as nobody else's is, with a
	 * leading zero (?zdz_media=041). The photo server reads the same number and lets no browser keep a photo asked for that
	 * way. However an encoder wrote the "&" before it or the "=" after its name. A failure sends nothing.
	 */
	public static function own_photo_addresses( $s ) {
		$s = (string) $s;
		if ( false === strpos( $s, 'zdz_media' ) ) {
			return $s;
		}
		$out = preg_replace( '/(?:(?<![A-Za-z0-9_])|(?<=u0026)|(?<=[xX]26)|(?<=%26)|(?<=%3[Ff]))zdz_media(=|%3[Dd]|&#0?61;|&#[xX]3[dD];|\\\\u003[dD])(?!0)(\d{1,20})(?!\d)/', 'zdz_media${1}0${2}', $s );
		return is_string( $out ) ? $out : '';
	}

	/**
	 * The number in a photo's address set aside (already written as the account's own): it is a photo's number and nothing
	 * else, and the ledger may hold the same number as an invoice's, which would code it and break the picture. Only where it
	 * is a photo's address, its own key after it (&t=...): the words "zdz_media=" in front of a number are not enough.
	 */
	public static function photo_numbers( $s, $hold ) {
		if ( false === strpos( $s, 'zdz_media=' ) ) {
			return $s;
		}
		return (string) preg_replace_callback( '/(?<![A-Za-z0-9_])zdz_media=(\d{1,12})(?=(?:&amp;|&#0?38;|&|\\\\u0026)t=[A-Za-z0-9_\-]{8,})/', function ( $m ) use ( $hold ) {
			return 'zdz_media=' . $hold( ( '0' === $m[1][0] ? '' : '0' ) . $m[1] );
		}, $s );
	}
}
