<?php
/**
 * ZANA_Pay_Offer: the chat's own offer to work out somebody's pay, and a "yes" to it. Pure words.
 *
 * The chat may end an answer with "Want me to work out the commission on that?". The next message, "yes", "show me", "by
 * job" or "how much would that be", has no word of pay in it, and read with the person's own questions alone it would be the
 * question about sales before it. So ZANA_Copy_Age asks here as well: did the last answer offer something about pay
 * (in(), about_pay()), and could this message be the answer to it (answers())? Then it is a question about pay.
 *
 * After such an offer everything is taken for an answer to it but a whole question about sales of its own ("how much did we
 * sell in October?", "show me the unpaid invoices"). In doubt it is one: that costs a person an answer while the billing
 * system is down, and the other way round costs somebody money.
 *
 * English and Spanish, as the chat's other readers.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Pay_Offer {

	/** Characters of an answer's end that are looked at. */
	const READ_MAX = 3000;

	/** How an offer begins; a question mark makes one of any sentence. */
	const BEGINS = "(?:want|like)\\s+me\\s+to|shall\\s+I|should\\s+I|I\\s+can|I(?:'|\\x{2019})ll|I\\s+could|let\\s+me\\s+know|(?:just\\s+)?say\\s+(?:yes|so|the\\s+word|go)|happy\\s+to|next\\s+steps?|if\\s+you(?:(?:'|\\x{2019})d|\\s+would)?\\s+(?:want|like)|quieres|puedo";

	/** Is this message the answer to an offer about pay that the chat's last answer made? $last: that answer, as it is kept. */
	public static function taken( string $message, string $last ): bool {
		$offer = self::in( $last );
		return '' !== $offer && self::answers( $message ) && self::about_pay( $offer );
	}

	/** What an answer offers to do, from the first offer in it to its end (a list may follow); '' when it offers nothing. */
	public static function in( string $answer ): string {
		$text = class_exists( 'ZANA_Copy_Age' ) ? ZANA_Copy_Age::strip( $answer ) : $answer;
		$end  = strlen( $text ) > self::READ_MAX ? mb_strcut( $text, strlen( $text ) - self::READ_MAX, null, 'UTF-8' ) : $text;
		if ( ! preg_match( '/[^.?!\n]*(?:\?|\b(?:' . self::BEGINS . ')\b)/iu', $end, $m, PREG_OFFSET_CAPTURE ) ) {
			return '';
		}
		$at    = (int) $m[0][1];
		$offer = trim( substr( $end, $at ) );
		// "Riley gets 5%. Want me to apply that?": what "that" is stands in the sentence before. "The commission is not in it. Shall I compare it?" is about sales
		if ( preg_match( '/^[^.?!\n]*?(\b(?:add|include|work|figure|calculate|compute|run|apply|show|do|put|factor|take|multiply|use)\b[^.?!\n]*)?\b(?:that|it|this|those|them|so|eso|la)\b/iu', $offer, $o )
			&& preg_match( '/((?:[^.?!\n]|\.(?=\d))+)[.?!:]*\s*$/u', substr( $end, 0, $at ), $b )
			&& ( ! empty( $o[1] ) || preg_match( '/\d\s*%|\bpercent\b|\p{Sc}\s*\d/iu', $b[1] ) ) && self::about_pay( $b[1], false ) ) {
			$offer = trim( $b[1] ) . '. ' . $offer;
		}
		return $offer;
	}

	/**
	 * Do these words of the chat's own speak of what somebody gets? A word that is not known says nothing here; a rate, a share
	 * or somebody that nothing explains does, in an offer ($offer), and not in the sentence before it, which gives figures.
	 */
	public static function about_pay( string $text, bool $offer = true ): bool {
		$raw = str_replace( array( "\u{2019}", "\u{2018}" ), "'", $text );
		$pct = '\d+(?:\.\d+)?\s?(?:%|percent\b)';
		// what an offer about sales says with the same words: a tax and its rate, customers who owe, "10% of the jobs", "split by town", "how many were paid", "each town's share"
		$raw = (string) preg_replace( array(
			"/\btax(?:es)?\b[^.?!\n]{0,40}?{$pct}|{$pct}\s+(?:sales\s+)?tax\b/iu",
			"/\b(?:" . ZANA_Staff_Pay::CUSTOMER . "|who|people|anyone|everyone|they)\s+(?:(?:still|also|each|all|currently|now|that|who)\s+)*owe[ds]?\b/iu",
			"/(?<!take )(?<!give )(?<!apply )(?<!figure )(?<!pay )(?<!calculate )(?<!get )(?<!use )\b{$pct}\s+of\s+(?:(?:the|our|all|your|those|these)\s+)*(?:customers?|clients?|jobs|estimates?|invoices?|leads?|orders?|quotes?|them|those|these|people|towns|cities)\b/iu",
			"/\b(?:it|that|what|there|here|let|how|where|who|this)'s\b/iu",
			"/\b(?:how\s+many|how\s+much|which)\s+(?:of\s+)?(?:(?:those|them|these|it|that|invoices|jobs)\s+)?(?:were|are|is|was|got|(?:have|has)\s+been)\s+(?:already\s+|still\s+|not\s+)?(?:un)?paid\b(?!\s+(?:to|out|for)\b)/iu",
			"/\b(?:who|which\s+\p{L}+)\s+(?:has|have|hasn't|haven't)\s+(?:not\s+)?paid\b|\bcustomers?\s+tak(?:e|es)\s+to\s+pay\b/iu",
			"/\b(?:each|every|which|the|that|this)\s+(?:town|city|area|region|county|product|category|month|week|quarter|customer|source|size)'?s?\s+(?:share|part|portion|piece|slice)\b/iu",
			"/\bby\s+(?:sales\s*)?(?:reps?|persons?|people|sellers?)\b(?!\s+(?:gets?|makes?|earns?))/iu",
			// whom it goes to as a message is nobody's pay
			"/\b(?:send|email|message|forward|write)\s+(?:(?:it|this|that|them|these|(?:an?|the|this|that)\s+(?:short\s+|quick\s+|whole\s+|full\s+)?(?:note|message|summary|copy|list|numbers|table|chart|report|breakdown|overview|answer|figures))\s+)?to\s+(?:the\s+team|\p{Lu}\p{L}+)\b(?!')/u",
			"/\b(?:up|down)\s+{$pct}|{$pct}\s+(?:up|down|more|less|higher|lower|better|worse|ahead|behind)\b/iu",
			"/\b(?:close|closing|conversion|win|acceptance|growth)\s+rate\s+(?:is|was|of)\s+{$pct}/iu",
		), ' ', $raw );
		$t = ZANA_Staff_Pay::worded( $raw );
		if ( ZANA_Sales_Words::gets( $t ) ) {
			return true;
		}
		// each sentence without the words of offering, as if the person asked it: pay, or a rate, a share or somebody in it that nothing explains
		$bare = (string) preg_replace( array( '/\b(?:' . self::BEGINS . '|(?:do|would|did)\s+you|you|also|either|we|want|like|mean|quieres\s+que|(?:to|for|with)\s+you)\b/iu', "/\\b(?:it|that|this|these|those|them)\\b/iu" ), ' ', $raw );
		foreach ( preg_split( '/(?<=[.?!])\s+|\n+/u', $bare ) as $one ) {
			$look = '' !== trim( $one, " \t.,?!" ) ? ZANA_Staff_Pay::look( $one ) : array( 'about' => '', 'points' => false );
			if ( 'pay' === $look['about'] || ( $offer && $look['points'] ) ) {
				return true;
			}
		}
		foreach ( array(
			// a word for what somebody gets
			"/\b(?:com+is+ions?|comisi(?:o|\x{f3})n(?:es)?|n[o\x{f3}]mina|pay|payroll|pay\s*-?\s*outs?|wages?|salar(?:y|ies)|bonus(?:es)?|tips?|spiffs?|kickers?|overrides?|incentives?|draws?|mileage|reimbursements?|piece\s+(?:rates?|counts?|work)|take[\s-]?home|per[\s-]person|(?:rate|split)\s+(?:on|to)\s+(?:it|that|them|this))\b/u",
			'/\b(?:' . ZANA_Staff_Pay::WHO . ")(?:'s?|s')?\s+(?:\p{L}+\s+)?(?:rates?|shares?|cuts?|counts?|gets?|makes?|earned|earns?|is\s+due|are\s+due|{$pct})\b|\b(?:mean|means|makes?|due)\s+(?:for|to)\s+(?:the\s+)?(?:" . ZANA_Staff_Pay::WHO . '|each)\b|\bfor\s+each\s+(?:' . ZANA_Staff_Pay::WHO . ')\b|\bfor\s+the\s+(?:' . ZANA_Staff_Pay::WHO . ')\b|\bthe\s+hours\b|\b(?:products?|jobs?)\s+pays?\b|\b(?:the|a|what|which)\s+(?:percentage|rate|split)\b(?!\s+(?:of|by)\b)/u',
			"/\b(?:who\s+(?:gets|got|earned|makes)|gets?\s+what|goes?\s+to\s+(?:each|every|\p{L}+)\s+of\s+them|each\s+(?:person|one|of\s+them)'?s?\s+(?:share|cut|part|slice|portion))\b/u",
			// a rate: "the 5% for Jordan", "at 5%", "$22 an hour", "$9 a plate", "the 55/45 split", "at that rate"
			"/\b{$pct}\s+(?:to|on|off|for|rate|each|per|share|cut|split|as|or)\b|(?:\b(?:\p{L}+'s|his|her|their|the|a|an|at|apply|applying|use|using|add|adding|take|taking|figure|figuring|with|times)\s+{$pct}|\brate\s+(?:is|was|of)\s+{$pct})(?!\s+(?:(?:sales\s+)?tax|discount|deposit|down|off|increase|decrease|drop|growth|jump)\b)|\b{$pct}\s+(?:of|on)\s+(?:that|it|this|these|those|the\s+total|her|his|june|sales)\b/u",
			"/\p{Sc}\s?\d+(?:\.\d+)?\s+(?:an?|per|each)\s+(?:product|unit|piece|item|job|hour)\b|\b\d{1,2}\s*[\/-]\s*\d{1,2}\s+split\b|\bsplit\s+(?:it\s+|that\s+|them\s+|this\s+)?between\s+(?:the\s+|our\s+|my\s+)?(?:two\s+|three\s+|\d+\s+)?(?:" . ZANA_Staff_Pay::WHO . "|of\s+them)\b|\b(?:that|the|old|new|same|their|his|her|agreed|usual)\s+(?:old\s+|new\s+|same\s+|usual\s+)?(?:rate|split)\b(?!\s+(?:by|of\s+(?:growth|sale))\b)|\bby\s+the\s+rate\b/u",
			"/\b(?:gets?|got|earns?|makes?|takes?|has|have)\s+(?:(?:an?|the|about|only)\s+)?(?:{$pct}|\p{Sc}\s?\d)/u",
			// checks that go out, and what we owe
			"/\b(?:mon|tues|wednes|thurs|fri|satur)day'?s?\s+checks\b|\b(?:cut|write|print|prepare|sign|run|do|total)\s+(?:up\s+)?(?:the|our|his|her|their)\s+checks\b|\bpaid\s+out\b|\badvance\b|\bsettle\b/u",
			"/\b(?:we|you|i)(?:'d|'ll)?\s+(?:(?:would|will|still|now|currently|might|may|do|did)\s+)*(?:owe[ds]?|pay)\b/u",
		) as $re ) {
			if ( preg_match( $re, $t ) ) {
				return true;
			}
		}
		// "Riley's portion", "his end", "her percentage": of a person, and never of a town, a month or the company
		if ( preg_match_all( "/\b(his|her|their|\p{L}[\p{L}-]*'s?)\s+(?!(?:clos(?:e|ing)|conversion|win(?:ning)?|acceptance|success)\s+rates?\b)(?:\p{L}+\s+)?(?:shares?|cuts?|end|rate|portions?|pieces?|percentages?|splits?|sides?|takes?|slices?|part)\b/u", $t, $m ) ) {
			foreach ( $m[1] as $who ) {
				$who = (string) preg_replace( "/'s?$/u", '', $who );
				if ( ! preg_match( '/^(?:company|business|shop|store|customer|client|job|invoice|estimate|order|city|town|month|week|year|quarter|day|today|yesterday|season|product|website|' . ZANA_Staff_Pay::PERIOD . ')s?$/u', $who ) && ! ZANA_Staff_Pay::is_town( $who ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** "yes", "sure, go ahead", "both please": it asks for whatever was offered. */
	public static function says_yes( string $text ): bool {
		$l   = trim( (string) preg_replace( "/[^\p{L}\p{N}']+/u", ' ', mb_strtolower( str_replace( "\u{2019}", "'", $text ), 'UTF-8' ) ) );
		$yes = "(?:yes|yeah|yep|yup|ya|sure|ok|okay|alright|please\s+do|go\s+(?:ahead|for\s+it)|do\s+(?:it|that|this|so|them|those|both|all|the\s+(?:first|second|third|last)(?:\s+one)?)|sounds\s+good|looks\s+good|that\s+works|of\s+course|absolutely|definitely|exactly|perfect|great|fine|why\s+not|let's(?:\s+do\s+(?:it|that))?|si|s\x{ed}|claro|dale|hazlo)";
		$one = '(?:both|all\s+(?:of\s+(?:them|those)|three)|the\s+(?:first|second|third|last)(?:\s+one)?)';
		return strlen( $l ) <= 60 && 1 === preg_match( "/^(?:{$yes}(?:\s+(?:{$yes}|please|pls|thanks|thank\s+you|now|then|too|also|por\s+favor|gracias|(?:for\s+)?{$one}))*|{$one}(?:\s+please)?|please)$/u", $l );
	}

	/**
	 * Could this message be the answer to an offer just made? Everything could but a whole question about sales of its own:
	 * "yes, by job", "on the june sales", "how much would that be", "use total sales" say what to work it out from.
	 */
	public static function answers( string $text ): bool {
		$l = (string) preg_replace( '/^\W*(?:(?:and|but|so|ok|okay|hey|hi|well|no|nah|actually|wait|hmm+|thanks|thank\s+you|gracias|bueno)\b\W*)*/u', '', trim( ZANA_Staff_Pay::worded( $text ) ) );
		if ( '' === $l || self::says_yes( $l ) || preg_match( "/\b(?:that|those|these|them|they|it|its|same|ones?|both|again|too|instead|would|should|rather|eso|esos|esas|mismo)\b|\bthis\b(?!\s+(?:" . ZANA_Staff_Pay::PERIOD . "|week|month|quarter|year|summer|spring|fall|autumn|winter)\b)|\b(?:talking|looking)\s+(?:about|at)\b/u", $l ) ) {
			return true;
		}
		$when = ZANA_Staff_Pay::PERIOD;
		$we   = '(?:we|our|customers?|clients?|people|anyone|anybody|everyone|sales|revenue|business|leads?|jobs?|invoices?|estimates?|quotes?|orders?)';
		$noun = '(?:sales|revenue|jobs?|invoices?|estimates?|quotes?|leads?|customers?|clients?|orders?|bookings?|products?|cit(?:y|ies)|towns?|months?|ventas|facturas|clientes|trabajos|estimados)';
		foreach ( array(
			// about the company's own time: "how was may", "how are we doing", "what happened in november"
			"/^(?:how(?:'s|\s+(?:is|was|were|are|did|has|have))|what\s+(?:happened|changed)|why\s+(?:is|was|were|did)|(?:is|was|were|are|did|have|has|had)\s+(?:we|our|this|last))\b.*\b(?:{$when}|week|we|business|sales)\b/u",
			"/^who\s+(?:still\s+|all\s+|else\s+)?(?:owes?\s+(?:us|me)|hasn't\s+paid|bought|ordered|called|are\s+our|is\s+our|cancell?ed|booked)\b/u",
			// "how much did we sell in october", "which customers bought last year", "are sales up"
			"/^(?:how(?:\s+(?:much|many|often|long))?|what|which|who|when|where|why)\b[^.?!]*?\b(?:did|do|does|have|has|had|are|is|was|were)\s+(?:(?:the|any|most|all|new|old|repeat)\s+){0,2}{$we}\b/u",
			"/^(?:which|how\s+many)\s+(?:\p{L}+\s+){0,2}{$noun}\b(?=.*\b(?:did|do|does|have|has|had|haven't|hasn't|didn't|are|is|was|were|came|buys?|bought|orders?|ordered|sells?|sold|closed|wrote|paid|owe|went|got|brings?|brought|turned|spent)\b)/u",
			"/^(?:what|when|how\s+(?:much|many|long|often))\b.*?\bdid\s+(?:\p{L}[\p{L}.'-]*\s+){1,4}?(?:buy|order|purchase|spend)\b/u",
			"/^what\s+(?:is|are|was|were)\s+(?:still\s+|all\s+)?(?:outstanding|open|unpaid|overdue|pending)\b|^how\s+much\s+(?:money\s+)?(?:came|has\s+come|is\s+coming)\s+in\b|^what\s+(?:sold|sells)\b|^compare\s+{$when}\s+(?:with|to|and|vs\.?|versus|against)\s+{$when}\b/u",
			'/^(?:(?:the|our)\s+)?(?:(?:best|worst)[\s-]selling|(?:biggest|largest|smallest|average)\s+(?:invoice|job|sale|order|estimate|ticket|customer))\b/u',
			"/^(?:did|are|were|have|had|has|is|was)\s+(?:(?:the|any|our|all)\s+){0,2}{$we}\b|^do\s+(?:(?:any|our|most|all)\s+){0,2}(?:we|customers?|clients?|people)\b/u",
			'/^\W*(?:cu[a\x{e1}]nt[oa]s?|qu[e\x{e9}]|cu[a\x{e1}]l(?:es)?|qui[e\x{e9}]n(?:es)?)\b.*\b(?:vend\p{L}*|factur\p{L}*|hicimos|tuvimos|tenemos|compr\p{L}*)\b/u',
			// what they name is no basis for anybody's pay: "unpaid invoices", "top 10 customers", "sales by town"
			"/^(?:(?:the|all|our|my)\s+){0,2}(?:(?:unpaid|open|overdue|outstanding|past\s+due|pending)\s+(?:invoices?|estimates?|quotes?|balances?)|top\s+(?:\d{1,3}\s+)?(?:customers?|clients?|products?|cit(?:y|ies)|towns?)|(?:sales|revenue|jobs|invoices|estimates|quotes|leads)\s+by\s+(?:lead\s+)?(?:town|city|month|week|day|year|quarter|product|category|source|zip|area|region|county|size))\b/u",
		) as $re ) {
			if ( preg_match( $re, $l ) ) {
				return false;
			}
		}
		// "show me the unpaid invoices", "can you list may's estimates": a request of its own when what it shows is named right there;
		// "show me by job", "list per invoice", "the total per invoice" say how to show what was offered
		$of = "(?:(?:the|all|our|my|any|an?|\\d{1,3}|top|biggest|largest|smallest|best|worst|last|latest|newest|oldest|open|unpaid|paid|overdue|outstanding|past\\s+due|pending|accepted|declined|new|repeat|(?:list|chart|table|graph|breakdown)\\s+of|{$when})(?:'s)?\\s+)";
		return 1 !== preg_match( "/^(?:(?:can|could|will)\s+you\s+|please\s+|let's\s+|let\s+me\s+)?(?:please\s+)?(?:show|list|chart|graph|plot|pull(?:\s+up)?|compare|open|look\s+up|find|see|muestra|mu[e\x{e9}]strame)\b(?:\s+(?:me|us))?\s+(?:{$of}|(?:las|los)\s+){0,5}{$noun}\b/u", $l );
	}
}
