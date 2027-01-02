<?php
/**
 * A customer's own words, pasted into New estimate: what they want done, each thing on a line of its own, and who they are. What
 * says neither is kept apart and told, so that nothing of a message is lost without a word.
 *
 * Only for one person (ZEST_Any_Words). PURE: no database, no settings but the sign of money.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Customer_Words {

	/** Letters in a line that was made of a message, and how many such lines there are at most. */
	const LONGEST = 110;
	const MOST    = 12;

	const HELLO = '/\A\s*(?:hi|hello|hey|hiya|yo|hola|dear|good\s+(?:morning|afternoon|evening|day)|greetings)\b(?:\s+(?:there|again)\b)?(?:\s+(?:(?:mr|mrs|ms|miss|dr)\.?\s+)?\pL[\pL\'\-]*(?=\s*[,!.:\n]|\s+-|\s+(?:it\'?s|this|i\'?m|i|my|we|can|could|would)\b))?[\s,!.:;\-]*(?:(?:how\s+are\s+you|how\s+is\s+it\s+going|(?:i\s+)?hope\s+(?:you\s+are|you\'re|all\s+is|this\s+finds\s+you))(?:\s+(?:doing|all|well|good|today))*[\s,!.?:;\-]*)?/iu';
	const BYE   = '/[\s,.!?;\-]*\b(?:thanks|thank\s+you|thx|cheers|kind\s+regards|best\s+regards|regards|sincerely)\b(?:\s+(?:so\s+much|very\s+much|again|in\s+advance|a\s+lot))?[\s,.!:;\-]*(?<name>\pL[\pL\'\-]+(?:\s+\pL[\pL\'\-]+)?)?[\s.,!]*\z/iu';
	const SELF  = '/(?:\A|(?<=[\s,.!]))(?:this\s+is|my\s+name\s+is|i\s+am|i\'?m|it\'?s)\s+(?-i:(?<name>\p{Lu}\p{Ll}[\pL\'\-]*(?:\s+\p{Lu}[\pL\'\-]+)?))(?=\h*\R|\s*(?:[,.!;\-]|\z|(?:and|from|(?:my|our|the)\s+\pL+\s+(?:is|are)|next\s+door|i|we|it|calling|again)\b))(?:\s+(?:from\s+[^,.!;]{2,40}|next\s+door))?[\s,.!;\-]*(?:and\s+)?/iu';   // a number that stood behind the name is a line end by then
	/** "Riley here." */
	const HERE  = '/\A(?<name>\p{Lu}\p{Ll}[\pL\'\-]*(?:\s+\p{Lu}[\pL\'\-]+)?)\s+here\b(?=\s*(?:[,.!;:\-]|\R|\z|from\b|and\b))(?:\s+from\s+[^,.!;]{2,40})?[\s,.!;:\-]*(?:and\s+)?/u';
	/** The same without a capital letter, at the start only: "its riley, can u ..." */
	const SMALL = '/\A(?:this\s+is|my\s+name\s+is|i\s+am|i\'?m|it\'?s)\s+(?<name>\pL{2,15})(?:\s+here)?(?=\s*,|\s+(?:can|could|would|from|and|i|we)\b)(?:\s+from\s+[^,.!;]{2,40})?[\s,.!;\-]*(?:and\s+)?/iu';

	/** How people ask for something, before they say what. */
	const ASKS = '/\A(?:(?:just|so|also|and)\s+)*(?:(?:any\s+chance\s+(?:that\s+)?you\s+(?:can|could)|(?:i|we)(?:\s+(?:am|was|are|were)|\'?m|\'?re)?\s+(?:wondering|hoping)\s+(?:if\s+)?(?:you|someone|somebody)\s+(?:can|could|would|might)|are\s+you\s+able\s+to|(?:can|could|would|will)\s+(?:you|u|someone|somebody))\s+(?:also\s+)?(?:please\s+|pls\s+)?(?:be\s+able\s+to\s+)?(?:(?:come|stop|swing)\s+(?:over\s+|by\s+|out\s+)?(?:(?:today|tomorrow|tonight|sometime|soon|(?:this|next|on)\s+\pL+|\pL+day)\s+(?=and\b|to\b))?(?:and\s+|to\s+)?)?(?:(?:give|send|get)\s+(?:me|us)\s+(?:an?\s+)?(?:price|quote|estimate)\s+(?:for|on|to)\s+|(?:quote|price)\s+(?:me\s+|us\s+)?(?:for\s+|on\s+)?)?|(?:can|could|may)\s+(?:i|we)\s+(?:please\s+)?(?:get|have)\s+(?:(?:an?\s+)?(?:price|quote|estimate)\s+(?:for|on|to)\s+)?|do\s+you\s+(?:guys\s+|folks\s+|also\s+)*(?:(?:do|offer|make)\s+|(?=(?:fix|repair|replace|install|clean|paint|build|mount|hang|trim|mow|haul|move|remove|seal)\b))|(?:i|we)(?:\s+am|\s+are|\'?m|\'?re)?\s*(?:\s(?:also\s+)?(?:need|needing|want|wanting|would\s+like|looking)|\'?d\s+(?:also\s+)?like)\s+(?:for\s+)?(?:(?:you|someone|somebody)\s+)?(?:to\s+)?(?:(?:have|get)\s+)?(?:an?\s+(?:price|quote|estimate)\s+(?:for|on|to)\s+)?|(?:need(?:ing)?|looking\s+for|in\s+need\s+of)\s+(?:someone|somebody)\s+(?:to|who\s+can)\s+|need(?:ing)?\s+(?:to\s+(?:have|get)\s+)?(?:an?\s+(?:price|quote|estimate)\s+(?:for|on|to)\s+)?|(?:price|quote|estimate)\s+(?:for|on|to)\s+(?=(?-i:\p{Ll}|\d))|looking\s+to\s+(?:have|get)\s+|please\s+(?:also\s+)?|pls\s+|(?:how\s+much|what)\s+(?:would\s+(?:it|you)\s+(?:be|cost|charge)\s+|(?:do|would)\s+you\s+charge\s+|is\s+it\s+|does\s+it\s+cost\s+)(?:for\s+(?:you\s+)?)?(?:to\s+)?|how\s+much\s+(?:for\s+(?:you\s+)?)?(?:to\s+)?)/iu';

	/** One more thing. */
	const MORE = '/\A(?:(?:oh|and|also|plus|then|additionally|secondly|lastly|finally|another\s+thing|one\s+more\s+thing)\b[,:\s]*)+/iu';
	/** Words about something named before, or about the day and themselves: no work of their own. */
	const TALK = '/\A(?:\pL+\s+(?:it|this|that|them|these|those|me|us|you|by|over|out)\b(?!\s+\pL+\s+\pL+ing\b)|(?:it\'?s?|this|that\'?s?|they|these|those|he|she|there\'?s?|i|i\'?m|i\'?ve|i\'?d|we|we\'?re|we\'?ve|you|if|when|what|where|who|why|how|are|is|do|does|did|let|hope|hoping|as|following|looking|saw|got|found|love|ok|okay|yes|no|sorry|come|stop|swing|drop|call|text|email|contact|give|tell|send|be|have|happy|great|good|best|available|free|any\s?time|(?:mon|tues|wednes|thurs|fri|satur|sun)days?|today|tomorrow|mornings?|afternoons?|evenings?|weekdays?|weekends?|asap|no\s+rush|number|by|on|before|after|until)\b)/iu';
	/** Courtesy, and questions about coming: nothing to tell. */
	const POLITE = '/\A(?:thanks?|thank\s+you|please|pls|ok|okay|(?:i|we)\s+hope|hope|hoping|let\s+(?:me|us)\s+know|looking\s+forward|have\s+a\s+(?:good|great|nice)|best|regards|sincerely|hi|hello|hey|talk\s+(?:to\s+you\s+)?soon|sent\s+from|get\s+back\s+to)\b/iu';

	/**
	 * What is told here: $out['name'], where the words say it, $out['message'], and $out['rest']. Told by its greeting, its thanks,
	 * its name, or the way it asks; an ordinary line has none of these and comes back as it is.
	 */
	public static function read( string $text, array &$out ): string {
		$is = 0;
		$s  = (string) preg_replace( self::HELLO, '', self::form( trim( $text ), $out, $is ), 1, $n );
		$is += $n;
		$s   = (string) preg_replace( '/\s*^\s*(?:sent|get\s+outlook)\s+(?:from|for)\s+.*\z/imsu', '', $s );
		// An address or a number behind the thanks stands in the way of the name: both are taken aside, and put back.
		$own  = array();
		$s    = (string) preg_replace_callback( '/(?<![\pL])(?i:please\s+)?(?i:call|text|contact|reach|ask\s+for)\s+(\p{Lu}\p{Ll}[\pL\'\-]*(?:\s+\p{Lu}[\pL\'\-]+)?)\s+(?=(?:at|on)\s+(?:\+?\d|\())/u', static function ( array $m ) use ( &$out ): string {
			if ( '' !== $out['name'] || 1 === preg_match( ZEST_Any_Words::NO_NAME, $m[1] ) ) {
				return $m[0];
			}
			$out['name'] = $m[1];   // "call Morgan at 701 555 0166"
			return 'call me ';
		}, $s );
		$tell = '(?:[\s,;(\-]*(?<![\pL\'])(?:(?:(?:please|pls|you\s+can|or|and|just)\s+)*(?:call|text|reach|ring|phone|e?-?mail|contact|message|write)(?:\s*(?:\/|or)\s*(?:call|text|e?-?mail))?(?:\s+(?:to\s+)?(?:me|us))?(?:\s+back)?(?:\s+(?:at|on|to|via))?|(?:(?:my|our|the)\s+)?(?:(?:cell|mobile|phone|home|work|contact)\s+)?(?:number|cell|mobile|phone|tel|telephone|e?-?mail)(?:\s+(?:number|address))?(?:\s+is)?)\s*:?\s+)?';
		$s    = (string) preg_replace_callback( '/' . $tell . '[\s,]*(?:\((?!\d{3}\))\s*)?(?<own>' . ZEST_Typed_Estimate::MAIL . '|' . ZEST_Typed_Estimate::PHONE . ')(?!\d)[\s,.)]*/iu', static function ( array $m ) use ( &$own ): string {
			$own[] = trim( $m['own'], " \t\n\r.," );
			return "\n";
		}, $s );
		if ( preg_match( self::BYE, $s, $m, PREG_OFFSET_CAPTURE ) ) {
			++$is;
			$name = isset( $m['name'] ) && $m['name'][1] >= 0 ? (string) $m['name'][0] : '';
			$s    = substr( $s, 0, (int) $m[0][1] ) . ( '?' === substr( ltrim( (string) $m[0][0] ), 0, 1 ) ? '?' : '' );
			if ( '' !== $name && 1 !== preg_match( ZEST_Any_Words::NO_NAME, $name ) ) {
				$out['name'] = ZEST_Any_Words::as_a_name( $name );
			}
		}
		if ( preg_match( self::SELF, $s, $m ) && 1 !== preg_match( ZEST_Any_Words::NO_NAME, $m['name'] ) ) {
			++$is;
			$out['name'] = 0 === stripos( $out['name'], $m['name'] ) ? $out['name'] : $m['name'];   // "this is Jamie. ... Thanks, Jamie O'Example"
			$s           = (string) preg_replace( self::SELF, '', $s, 1 );
		}
		if ( '' === $out['name'] && preg_match( self::HERE, $s, $m ) && 1 !== preg_match( ZEST_Any_Words::NO_NAME, $m['name'] ) ) {
			++$is;
			$out['name'] = $m['name'];
			$s           = substr( $s, strlen( $m[0] ) );
		}
		if ( '' === $out['name'] && preg_match( self::SMALL, $s, $m ) && 1 !== preg_match( ZEST_Any_Words::NO_NAME, $m['name'] ) && ! ZEST_Any_Words::is_work( $m['name'] ) ) {
			++$is;
			$out['name'] = ZEST_Any_Words::as_a_name( $m['name'] );
			$s           = substr( $s, strlen( $m[0] ) );
		}
		$s     = trim( (string) preg_replace( self::HELLO, '', $s ) );
		$s     = $is > 0 ? self::spoken( $s ) : $s;
		$asked = 1 === preg_match( self::ASKS, $s ) || 1 === preg_match( '/,\s*(?:can|could|would|will)\s+(?:you|u|someone|somebody)\b|(?:[.!?]\s|[\r\n])\s*' . substr( self::ASKS, 3, -3 ) . '/iu', $s );
		if ( 0 === $is && ! $asked ) {
			return $text;
		}
		$short = '/\A\s*(?:need(?:ing)?\s+(?!(?:someone|somebody)\b)(?:to\s+(?:have|get)\s+)?|(?:price|quote|estimate)\s+(?:for|on|to)\s+(?=(?-i:\p{Ll}|\d)))/iu';
		if ( 0 === $is && 1 === preg_match( $short, $text ) && 1 !== preg_match( '/[.!?]\s+\S|[\r\n]/u', $s ) ) {
			return (string) preg_replace( $short, '', $text );   // "need 3 lamps 45 each, Mike": a line in a hurry, not a customer's
		}
		if ( '' === $out['name'] && preg_match( '/(?:[\-\x{2013}\x{2014}\r\n]|[.!?]\s)\s*(\p{Lu}\p{Ll}[\pL\'\-]*(?:\s+\p{Lu}[\pL\'.\-]*)?)\s*[.!]?\s*\z/u', $s, $m ) && ZEST_Any_Words::may_be_a_name( $m[1] ) ) {
			$out['name'] = $m[1];   // signed at the end: "... - Lee"
			$s           = substr( $s, 0, -strlen( ltrim( $m[0], '.!?' ) ) );
		}
		if ( '' === $out['name'] && preg_match( '/(?:[.!?]\s|[\r\n])\s*(\p{Ll}{2,12})\s*[.!]?\s*\z/u', $s, $m ) && 1 !== preg_match( self::TALK, $m[1] ) && 1 !== preg_match( self::POLITE, $m[1] ) && 1 !== preg_match( '/\A(?:urgent|urgently|quote|estimate|price|help)\z/u', $m[1] ) && 1 !== preg_match( ZEST_Any_Words::NO_NAME, $m[1] ) && ! ZEST_Any_Words::is_work( $m[1] ) ) {
			$out['name'] = ZEST_Any_Words::as_a_name( $m[1] );   // "... 8 birch ln. jo"
			$s           = substr( $s, 0, -strlen( ltrim( $m[0], '.!?' ) ) );
		}
		$out['message'] = true;
		if ( 1 === preg_match( '/' . preg_quote( ZEST_Any_Words::sign(), '/' ) . '\s*\d/u', $s ) ) {
			$s = (string) preg_replace( array( self::ASKS, '/(?<=[\pL\d])(?<!\bmr)(?<!\bms)(?<!\bdr)(?<!\bmrs)[.?!]+(?=\s|\z)\s*/iu' ), array( '', "\n" ), $s );
			return trim( $s . ( $own ? "\n" . implode( ', ', $own ) : '' ) );   // prices stand in it: the reader takes the rest
		}
		$jobs = self::jobs( $s, $out['rest'] );
		return trim( implode( "\n", $jobs ) . ( $own ? "\n" . implode( ', ', $own ) : '' ) );
	}

	/** What a voice mail has around the work, written down by the phone: "uh", "I was calling about", "if you could give me a call back". */
	private static function spoken( string $s ): string {
		$s = (string) preg_replace( '/(?<![\pL\'])(?:uh+|um+|uhm|erm|hmm+)(?![\pL\'])[,\h]*/iu', '', $s );
		$s = (string) preg_replace( '/[\h,.]*(?<![\pL\'])(?:(?:so|and|anyway)\h+)?(?:(?:if|when)\h+you\h+(?:could|can|would|get\h+a\h+chance)\h*,?\h*|please\h+|(?:could|can|would)\h+you\h+(?:please\h+)?)?(?:just\h+)?(?:give\h+(?:me|us)\h+a\h+(?:call|ring|shout)|call\h+(?:me|us)\h+back)(?:\h+back)?(?:\h+(?:that|when|as\h+soon|at\h+your|whenever|today|tomorrow)\b[^.!?\r\n]*)?(?=[\h]*(?:[.!?\r\n]|\z))/iu', '', $s );
		return trim( (string) preg_replace( '/(\A|[.!?\r\n]\s*)(?:(?:and|so)\s+)?(?:i|we)(?:\s+(?:was|were|am|are)|\'m|\'re)\s+(?:just\s+)?(?:calling|texting|writing|reaching\s+out|messaging|emailing)\s+(?:you\s+)?(?:about|regarding|because\s+of)\s+/iu', '$1', $s ) );
	}

	/** What a contact form on a website sends: "Name: ...", "Phone: ...", "Message: ...". The labels go, and what they name is known. */
	private static function form( string $s, array &$out, int &$is ): string {
		$label = '/^[ \t]*(?:(?:your|full|customer|client|contact)[ \t]+)?(name|from|first[ \t]+name|last[ \t]+name|town|city|state|province|zip|zip[ \t]+code|postal[ \t]+code|subject|date|sent|to|cc|message|comments?|details?|description|request|project|job|service|notes?|phone|phone[ \t]+number|e?-?mail|address|street)[ \t]*:[ \t]*(.*)$/imu';
		if ( preg_match_all( $label, $s ) < ( 1 === preg_match( '/\Afrom:/iu', $s ) ? 1 : 2 ) ) {
			return $s;
		}
		++$is;
		$name = array();
		$s    = (string) preg_replace( '/\A(?:(?![^\r\n]{0,30}:)[^\r\n]*(?:\R|\z)){0,2}?[^\r\n:]*\b(?:new|web(?:site)?|contact|online)\b[^\r\n:]*\b(?:messages?|leads?|submission|inquiry|enquiry|requests?|form|quote|website)\b[^\r\n:]*[:.!]?[ \t]*\R/iu', '', $s );   // "New message from your website"
		$s    = (string) preg_replace_callback( $label, static function ( array $m ) use ( &$out, &$name ): string {
			$k = (string) preg_replace( '/\s+/u', ' ', strtolower( $m[1] ) );
			$v = trim( $m[2] );
			if ( in_array( $k, array( 'name', 'from', 'first name', 'last name' ), true ) ) {
				$name[] = trim( (string) preg_replace( array( '/<.*\z/u', '/' . ZEST_Typed_Estimate::MAIL . '/iu' ), '', $v ), " \t\"'" );
				return preg_match( '/' . ZEST_Typed_Estimate::MAIL . '/iu', $v, $at ) ? $at[0] : '';
			}
			$to = array( 'town' => 'city', 'city' => 'city', 'state' => 'state', 'province' => 'state', 'zip' => 'zip', 'zip code' => 'zip', 'postal code' => 'zip' );
			if ( isset( $to[ $k ] ) ) {
				$out[ $to[ $k ] ] = '' === $out[ $to[ $k ] ] ? $v : $out[ $to[ $k ] ];
				return '';
			}
			return in_array( $k, array( 'subject', 'date', 'sent', 'to', 'cc' ), true ) ? '' : $v;
		}, $s );
		$name = array_values( array_unique( array_filter( $name, 'strlen' ) ) );
		if ( $name ) {
			$out['name'] = ZEST_Any_Words::as_a_name( implode( ' ', array_slice( $name, 0, 2 ) ) );
		}
		return trim( $s );
	}

	/** The things to do in these words, each ready to be a line; $rest: the sentences that name none. */
	private static function jobs( string $s, array &$rest ): array {
		$does = substr( ZEST_Any_Words::DOES, 3, -3 );
		$s    = (string) preg_replace( '/(?<![.!?:;\s])[ \t]*\r?\n[ \t]*(?=\p{Ll})(?!' . $does . ')/iu', ' ', $s );   // a line that only went on below
		$all  = array();
		foreach ( (array) preg_split( '/(?<=[.!?])(?<!\bmr\.|\bms\.|\bdr\.|\bst\.|\bno\.|\bft\.|\bsq\.|\bmrs\.|\bapprox\.)\s+|[\r\n;]+/iu', $s ) as $said ) {
			$said = trim( (string) $said );
			$w    = (string) preg_replace( '/\A(?:[\-*\x{2022}\x{2013}]|\d{1,2}[.)])\s+/u', '', $said, 1, $item );
			$w    = (string) preg_replace( self::MORE, '', $w, 1, $more );
			$w    = (string) preg_replace( self::ASKS, '', $w, 1, $asks );
			$w    = (string) preg_replace( '/\A(?:help\s+(?:me|us)\s+(?:(?:with|to)\s+)?|do\s+(?=(?:the|my|our|an?|some|\d+)\b))/iu', '', $w );
			$w    = self::short( $w );
			if ( 1 !== preg_match( '/\pL{2}/u', $w ) ) {
				continue;
			}
			$talk  = 1 === preg_match( self::TALK, $w ) || ( ! $asks && 1 === preg_match( self::POLITE, $said ) ) || self::how_they_came( $w );
			$all[] = array(
				'said'  => $said,
				'words' => $w,
				'talk'  => $talk,
				'asks'  => $asks > 0,
				'job'   => ! $talk && ( $item || $more || $asks || 1 === preg_match( ZEST_Any_Words::DOES, $w ) || 1 === preg_match( '/\bneeds?\s+(?:an?\s|new\s|to\s+be\s|some\s|\pL+(?:ing|ed)\b)|\A\d{1,3}\s+(?!' . ZEST_Typed_Estimate::MEASURE . ')\pL/iu', $w ) ),
			);
		}
		if ( $all && ! $all[0]['talk'] ) {
			$all[0]['job'] = true;   // "My kitchen faucet drips."
		}
		if ( $all && ! array_filter( array_column( $all, 'job' ) ) ) {
			$plain                  = array_keys( array_filter( $all, static function ( array $a ): bool { return ! $a['talk']; } ) );
			$k                      = $plain[0] ?? 0;
			$all[ $k ]['job']       = true;
			$all[ $k ]['words']     = (string) preg_replace( '/\A(?:i|we)(?:\'?ve)?\s+(?:have|got|had)\s+(?:got\s+)?(?:an?\s+|the\s+|some\s+)?(?=\pL|\d)/iu', '', $all[ $k ]['words'] );   // "We have a leaky roof"
		}
		$jobs = array();
		foreach ( $all as $a ) {
			if ( $a['job'] && count( $jobs ) < self::MOST ) {
				$jobs[] = $a['words'];
			} elseif ( preg_match( '/\d|\S+\s+\S+\s+\S/u', $a['said'] ) && ! ( $a['talk'] && $a['asks'] ) && 1 !== preg_match( self::POLITE, $a['said'] ) && 1 !== preg_match( '/\A(?:when|what\s+time|how\s+soon|how\s+long|what\s+day)\b/iu', $a['said'] ) && ! self::how_they_came( $a['said'] ) ) {
				$rest[] = $a['said'];
			}
		}
		return $jobs;
	}

	/** "Riley Reed gave me your number", "is this Oak Street Handyman", "I found you online": nothing to do. */
	private static function how_they_came( string $s ): bool {
		return 1 === preg_match( '/\A(?:\pL[\pL\'\-]*\s+){1,4}(?:gave|recommended|referred|told|suggested|sent)\s+(?:me|us|you)\b|\b(?:your|ur)\s+(?:number|name|card|info|website|web\s?site|page|ad)\b|\A(?:is\s+this|am\s+i\s+(?:speaking|talking)|(?:i|we)\s+(?:found|saw)\s+you)\b/iu', $s );
	}

	/** One sentence as a line on a paper: without its question, its "my", and its end. */
	private static function short( string $s ): string {
		$s = (string) preg_replace( '/(?<=\pL{3})\s*[,.;\-]?\s*\b(?:can|could|would|will|when\s+can)\s+(?:you|someone|somebody)\b.*\z/isu', '', $s );   // "the door is torn, can you fix it?"
		$s = (string) preg_replace( array( '/\A(?:my|our|an?|the)\s+(?=\pL{2})/iu', '/\b(?:my|our)\b/iu' ), array( '', 'the' ), $s );
		$s = trim( (string) preg_replace( array( '/\?.*\z/su', '/\s+/u', '/\s+(?:please|pls)\W*\z/iu', '/(?<=\pL)\s+for\s+(?:me|us)\W*\z/iu' ), array( '', ' ', '', '' ), $s ), " \t,.;:!?-" );
		if ( mb_strlen( $s ) > self::LONGEST ) {
			$s = trim( (string) preg_replace( '/\s+\S*\z/u', '', mb_substr( $s, 0, self::LONGEST ) ), " \t,.;:!?-" );
		}
		return (string) preg_replace( '/\s*[,;]\s*/u', ' - ', $s );   // one thing, whatever stands between its words
	}
}
