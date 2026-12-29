<?php
/**
 * ZANA_Staff_Pay — is this question about what our own people earn or are owed? Pure words, plus the names on this site's
 * accounts.
 *
 * Asked only while the billing system cannot be read: an old copy of it may answer a question about sales, and never one
 * about pay. No list of ways to ask about pay is ever complete, so it works the other way round: only what is plainly
 * about sales is called sales, and that is a question whose every word is understood as part of one (ZANA_Sales_Words).
 * verdict() says 'pay', 'sales' or '' (nobody can tell), and '' waits for the billing system like pay does. A wrong "pay" costs an answer during an outage; a wrong "sales" would put an old figure under someone's
 * pay. In order:
 *
 *   1  words that are only ever about pay (commission, payroll, wages, piece rate, labor, 8% of ...): pay
 *   2  one of our people by name, unless it is about what they sold and no word of money going to someone stands beside
 *      it; or money and our people by kind ("the installers") side by side: pay
 *   3  what customers pay and owe, and what the company makes, is taken out ("who owes us", "did Example Homes pay")
 *   4  money going out, or a kind of our people in anything but a sales question: pay
 *   5  "how much did X make / get / earn", unless X is the company, a product, a customer, a period or a town in the
 *      ledger: pay
 *   6  any word of paying, owing or earning still left, with nothing of sales beside it: pay
 *   7  anything in it that an ordinary question about sales is not made of (a number that may be a rate, a share, someone,
 *      a word not known): ''
 *   8  what is left is plain: sales ("Revenue by town in May", "How was May?")
 *
 * What the company pays for other things (tax, ads, rent) is no one's pay. asks() is a whole turn's answer: a follow-up
 * ("and October?", "try again") is read with the questions before it, and so is a plain one that names nothing but a time.
 *
 * Products are the catalog's own words, towns the ledger's, the company its own name. English and Spanish, like the rest
 * of the chat's readers. A business adds its own words for the people it pays (filter `zana_staff_words`: a list,
 * "stylists", "bakers") and for whoever pays it (`zana_customer_words`: "members", "parishes").
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zana-sales-words.php';
require_once __DIR__ . '/class-zana-pay-offer.php';

class ZANA_Staff_Pay {

	/** 1. Only ever about pay (also as it is often misspelled). */
	const ALWAYS = '/\bcom+is+ion(?:s|ed|able|ing)?\b|\bcom+ish\b|\bpayed\b|\bpayrol\b|\btak(?:e|es|ing)\s+home\b|\bon\s+the\s+hook\b|\bpay\s*-?\s*rolls?\b|\bpay\s*-?\s*(?:checks?|cheques?|stubs?|slips?|day)\b|\bpay\s*-?\s*outs?\b|\bpaid\s+out\b(?!\s+of\b)'
		. '|\bpay\s+(?:periods?|runs?|rates?|plans?|scales?|raises?|dates?)\b|\bpiece\s*-?\s*(?:rates?|work|pay)\b|\bwages?\b|\bsalar(?:y|ies)\b|\bbonus(?:es)?\b(?!\s+(?:revenue|sales|room))|\bspiffs?\b|\bcharge\s*-?\s*backs?\b|\bclaw\s*-?\s*backs?\b'
		. '|\bcompensat(?:ed|ion)\b|\bcomp\s+plans?\b|\bover\s*-?\s*time\b|\b1099s?\b|\bw\s*-?\s*2s?\b|\bdirect\s+deposits?\b|\btake\s*-?\s*home\b|\bsettl(?:e|es|ed|ing)\s+(?:up|with)\b|\b(?:have|has|had|got)\s+coming\b|\blabou?r\b'
		. '|\breimburs\p{L}*|\bwalk(?:s|ed|ing)?\s+away\s+with\b|\bmoney\s+coming\b(?!\s+in\b)|\b(?:deliver\p{L}*|install\p{L}*|repairs?|service)\s+cost(?:s|ing)?\b|\b(?:spen[dt]|spending|gast\p{L}*)\b.{0,15}\b(?:people|gente|personal)\b|\b(?:left|in\s+it|anything)\s+for\s+me\b|\bme\s+queda\p{L}*\b'
		. '|\bhow\s+much\s+(?:money\s+)?(?:went|goes|is\s+going)\s+out\b|\bworth\s+to\s+me\b|\bcuestan?\s+la\s+(?:entrega|instalaci[o\x{f3}]n|mano\s+de\s+obra)\b|\bpayable\s+to\b'
		. '|\b(?:take|at|times|plus|add)\s+\d+(?:\.\d+)?\s*%|\d\s*%\s+(?:to|de|del)\b|\bfor\s+myself\b|\bmine\b|\bcosts?\s+us\s+to\s+\p{L}|\b(?:deliver(?:y|ies)|install(?:ation|s)?|repairs?|service)\s+(?:run|runs|ran)\b|\b\d+\s*(?:bucks|dollars|euros?|pounds|quid)\s+(?:each|apiece|a\s+(?:product|piece|unit|item|job))\b|\btimes\s+\p{Sc}\s*\d|\bpercent\s+on\b'
		. '|(?:\d\s*%|\b(?:\d+|one|two|three|four|five|six|seven|eight|nine|ten|twelve|fifteen|twenty)\s+percent)\s+of\b'
		. '|\bcomisi[o\x{f3}]n(?:es)?\b|\bn[o\x{f3}]minas?\b|\bsueldos?\b|\bsalarios?\b|\bhaberes\b|\bhonorarios\b|\bjornal(?:es)?\b|\bremuneraci[o\x{f3}]n(?:es)?\b|\bquincenas?\b|\bdestajos?\b|\bla\s+raya\b|\blo\s+m[i\x{ed}]o\b|\bcheques?\s+(?:de|para|a)\b/u';

	/** ... and what is paid out besides, by its name: to somebody of the house, or to who brought a job. */
	const PAID_OUT = '/\bper\s+diems?\b|\b(?:allowances?|stipends?|honorari(?:um|a|ums)|severance|gratuit(?:y|ies)|mileage|pto|dividends?|retro\s+pay)\b|\b(?:sick|vacation|personal|holiday|snow)\s+(?:days?|time|leave|hours?)\s+(?:paid|owed|due|pay\p{L}*)\b|\bpaid\s+(?:time\s+off|leave|vacations?|holidays?)\b|\bvacations?\s+(?:paid|owed|due|accrued|pay\p{L}*)\b'
		. "|\b(?:(?:owners?|partners?|shareholders?|members?|profit)'?\s+)distributions?\b|\bdistributions?\s+(?:paid|to|we|i|taken|this|last)\b|\b(?:referral|finder'?s?)\s+(?:fees?|money|bonus(?:es)?)\b|\b(?:owner'?s?|my|his|her|their|\p{L}+'s)\s+draws?\b|\bdraws\s+(?:paid|this|last|for|taken)\b|\b(?:tip\s+jar|tips\s+(?:paid|owed|this|last|for)|(?:the|their|our|his|her|total|card)\s+tips)\b/u";

	/** Our people by kind; a business adds its own words (who()). */
	const WHO    = '(?:delivery|install(?:ation)?|repair|service)\s+(?:teams?|crews?|guys)|crews?|installers?|technicians?|techs?|sales\s*(?:people|persons?|m[ae]n|reps?|team|staff|guys)|reps?|employees?|staff|helpers?|workers?|drivers?|assistants?|apprentices?|guys|subs|sub\s*-?\s*contractors?';
	const WHO_ES = '(?:instalador(?:es|as?)?|vendedor(?:es|as?)?|t[e\x{e9}]cnic[oa]s?|emplead[oa]s?|trabajador(?:es|as?)?|ayudantes?|muchachos)';

	/** Who pays us: customers by what they are (a business adds its own words: customer()), and the words that stand for them. */
	const CUSTOMER = 'customers?|clients?|buyers?|shoppers?|guests?|patients?|dealers?|retailers?|wholesalers?|schools?|hotels?|restaurants?|homeowners?|tenants?|builders?|contractors?';
	const ANYONE   = '(?:who|people|everyone|everybody|anyone|anybody|somebody|someone|nobody|no\s+one)';

	/** What a sales question speaks of. */
	const SALES  = '/\b(?:buy|buys|bought|buying|purchase[sd]?|sell|sells|sold|selling|sales?|revenue|turnover|invoic(?:e|es|ed|ing)|bill(?:ed|ing)|estimates?|quot(?:e|es|ed|ing)|clos(?:e|es|ed|ing)|conver(?:t|ts|ted|sion)|win\s+rate|leads?|jobs?|customers?|book(?:ed|ings?)?|br(?:ing|ings|ought)\s+in|vend(?:e|i[o\x{f3}]|idas?|imos)|ventas?|factur\p{L}*)\b/u';
	const TOPIC  = '/\b\d{5}\b|\b(?:outstanding|unpaid|overdue|past\s+due|balances?|receivables?|collect(?:ed|ions?)?|deposits?|profits?|margins?|averages?|tickets?|orders?|products?|units?|pieces?|items?|categor(?:y|ies)|cit(?:y|ies)|towns?|reviews?|warranty|clientes?|productos?|gananci\p{L}*)\b/u';
	const PERIOD = '(?:today|yesterday|jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sept?|september|oct(?:ober)?|nov|november|dec|december|q[1-4]|20\d\d|(?:this|last|the)\s+(?:week|month|quarter|year)|week|month|quarter|year|summer|spring|fall|autumn|winter)';

	/** ... and words that place a question with sales when no word of paying is in it. */
	const MORE   = '/\b(?:compare[ds]?|comparison|versus|vs|attention|discount(?:s|ed)?|pace|pipeline|backlog|best|worst|busiest|slowest|biggest|largest|top|trends?|forecast|summary|overview|report|ytd|mtd|qtd|year\s+to\s+date|month\s+to\s+date|month\s+(?:by|over)\s+month|business|doing|ahead|behind|collections?|cash\s+(?:in|collected)|came?\s+in|take\s+in|took\s+in|payments?|refund(?:s|ed)?|worth|charge[ds]?|prices?|pricing|address|permits?|territor(?:y|ies)|zips?|postcodes?|regions?|count(?:y|ies)|neighbou?rhoods?|google|facebook|sources?|referrals?|repeat|appointments?|surveys?|installations?|installed|repairs?|comparad[oa]|mejor|peor|trabajos?|estimados?|presupuestos?|instalamos)\b'
		. '|\b(?:did|do|are|have|were|will)\s+we\s+(?:do|doing|done|hit|bill|beat|up|down)\b|\bwe\s+(?:hit|beat|need\s+to\s+beat)\b|\bour\s+(?:gross|net|totals?|numbers?|goals?|targets?|average|year|month|week)\b|\b(?:numbers|total)\s+(?:for|in|from)\s+(?:the\s+)?' . self::PERIOD . '\b|\b(?:good|bad|slow|great|strong|weak)\s+(?:month|week|year|quarter)\b|\bwhat\s+are\s+we\s+at\b'
		. '|\b(?:how|is|was)\s+(?:is\s+|was\s+|are\s+|were\s+)?(?:' . self::PERIOD . '|we|business|the\s+company)\s+(?:looking|going|better|worse|doing|do|up|down|ahead)\b|\bdinero\s+entr\p{L}*/u';

	/** What is left of a question with our people by kind when it is still about sales, whatever they did in it. */
	const SOLD   = '/\b(?:sell|sells|sold|selling|sales?|revenue|estimates?|quot(?:e|es|ed|ing)|clos(?:e|es|ed|ing)|conver(?:t|ts|ted|sion)|win\s+rate|leads?|book(?:ed|ings?)?|br(?:ing|ings|ought)\s+in|how\s+many|which\s+(?:jobs|products?|customers)|cu[a\x{e1}]nt[oa]s|installed|finish(?:ed)?|complet(?:e|ed)|vend(?:e|i[o\x{f3}]|idas?|ieron)|ventas?|factur\p{L}*)\b/u';

	/** Words of money going to someone, beside one of our people's names. */
	const PAYISH = '/%|\bper\s*-?\s*cents?\b|\bpercentage\b|\b(?:pay|pays|paid|paying|payments?|owe|owes|owed|owing|due|balance|checks?|cheques?|cut|cuts|split|draw|earn\p{L}*|gross(?:ed)?|makes?|made|making|net|take|takes|share|rates?|get|gets|getting|got|receives?|give|giving|gave|goes|home|cost|costs|hours|pag\p{L}*|deb(?:e|en|o|emos)|gan\p{L}*|cobr\p{L}*|toca\p{L}*)\b(?!\s+rate)|\p{Sc}\s*\d/u';

	/** What the company pays for that is no one's pay. */
	const OTHER_COSTS = '/\b(?:tax|taxes|vat|ads?|advertising|google|facebook|instagram|yelp|tiktok|linkedin|rent|loans?|insurance|software|subscriptions?)\b/u';

	/** Who or what "makes" money without being paid it. */
	const BUSINESS = '/\b(?:we|us|company|business|store|shop|office|total|people|jobs?|sales|leads?|ads?|campaigns?|google|facebook|websites?|referrals?|products?|installs|installations?|estimates?|invoices?|warranty|repairs?|months?|years?|weeks?|quarters?|q[1-4]|it|that|this|everything|cit(?:y|ies)|areas?|count(?:y|ies)|towns?|jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sept?|september|oct(?:ober)?|nov|november|dec|december|spring|summer|fall|autumn|winter)\b/u';

	/** Never a customer's name, wherever it stands: what somebody gets, by the words for it ("which customers draws paid"). */
	const NO_NAME = 'cuts?|slices?|shares?|splits?|ends?|parts?|portions?|pieces?|percent|percentages?|pct|rates?|points?|halves|half|thirds?|quarters?|fifths?|tenths?|draws?|tips?|bonus(?:es)?|kickers?|spiffs?|overrides?|incentives?|advances?|envelopes?|stipends?|perks?|mileage|per\s+diems?|residuals?|royalt(?:y|ies)|comms?|comps?|commissh?|wages?|salar(?:y|ies)|earnings|hours?|hourly|overtime|payroll|checks?|cheques?|slips?|timesheets?|guarantees?|minimums?|quotas?|tiers?|extras?|each|apiece|times';

	/** "Pay" right behind one of these is what somebody gets ("gross pay", "Friday pay", "the pay"), and no customer pays. */
	const KIND_OF_PAY = 'gross|net|base|basic|total|average|typical|usual|regular|normal|straight|extra|double|half|full|partial|final|first|last|next|current|previous|annual|yearly|(?:semi|bi)?-?(?:monthly|weekly|annual)|daily|hourly|nightly|holidays?|vacation|sick|back|severance|hazard|over\s*-?\s*time|night|weekend|day|shift|call|standby|travel|training|maternity|paternity|parental|leave|crew|shop|staff|team|labou?r|sales|bonus|commission|incentive|merit|take\s*-?\s*home|guaranteed|minimum|equal|better|more|less|good|fair|higher|lower|same|new|old|actual|estimated|expected|combined|employees?|owners?|officers?|management|office|contract(?:ors?)?|performance|starting|top|highest|lowest|the|our|my|his|her|their|your|this|that|any|no|some|what|which|much';

	/** What is paid, and pays nobody: "was the Example invoice paid", "what was the total paid". */
	const PAID_THINGS = 'invoices?|estimates?|quotes?|orders?|jobs?|sales|tickets?|deposits?|balances?|install?ments?|receivables?|products?|totals?|amounts?|sums?|rest|remainder|anything|something|nothing|everything|money|cash|much|more|most|any|some|left|date|\d[\d-]*';

	/** Names that are also words: read as a name only when written with a capital, and not first in the sentence. */
	const WORDS_TOO = array( 'will', 'mark', 'may', 'art', 'grant', 'chase', 'rob', 'bill', 'sue', 'pat', 'gene', 'faith', 'hope', 'april', 'june', 'august', 'summer', 'dawn', 'rich', 'drew', 'jack', 'grace', 'joy', 'miles', 'page', 'price',
		'rose', 'dean', 'guy', 'chip', 'sandy', 'ray', 'don', 'wade', 'skip', 'buck', 'dale', 'glen', 'heath', 'cliff', 'max', 'van', 'victor', 'christian', 'angel', 'jesus', 'mercedes', 'carol', 'holly', 'ivy', 'penny', 'robin', 'crystal', 'amber', 'autumn', 'sky', 'star', 'king', 'young', 'brown', 'green',
		'white', 'black', 'gray', 'long', 'short', 'small', 'field', 'fields', 'hill', 'wood', 'woods', 'stone', 'rivers', 'banks', 'park', 'parks', 'law', 'day', 'west', 'north', 'south', 'east', 'the', 'and', 'for', 'our', 'admin', 'test', 'user', 'office', 'sales', 'info', 'support', 'team', 'total', 'shop', 'front', 'desk' );

	/** "Who is our best salesperson?" asks who sold the most; "the best paid one" is none of these. */
	const WHO_IS_BEST = '/^\W*(?:(?:and|so|ok)\s+)?who(?:\'s|\s+(?:is|was|are|were|has\s+been))\s+(?:(?:our|the|my)\s+)?(?:best|top|strongest|leading|weakest|worst|number\s+one)\s+(?:sales\s*(?:person|people|m[ae]n|reps?)|reps?|sellers?)\b(?!\s+(?:paid|to|by|for)\b)/u';

	/** How a follow-up starts ("and October?", "try again"), after a "hey" or an "ok". */
	const HEY     = '/^\W*(?:(?:hey|hi|hmm+|well|actually|ok(?:ay)?|yes|no|so)\b\W*)*/u';
	const FOLLOWS = '/^(?:and|or|but|also|plus|then|now|same|again|try|retry|go\s+back|what\s+about|how\s+about|just|only|by|per|minus|without|with|make|sort|break|split|show|chart|table|as|are\s+you|why|him|her|them|me|(?:for|in|since|from)\s+(?:the\s+)?' . self::PERIOD . '|y|e|ahora|igual|lo\s+mismo|qu[e\x{e9}]\s+tal|solo|por|de\s+nuevo)\b/u';

	/** What may be counted or averaged of pay as well as of sales: a short question that names no more than this leans on the one before it. */
	const OF_WHAT = '/\b(?:averages?|units?|pieces?|items?|products?|balances?|productos?|(?:by|per|each|every)\s+(?:categor(?:y|ies)|cit(?:y|ies)|towns?))\b/u';

	/** The days people are paid on, and what else "this" may stand before that is no "this". */
	const DAYS    = '(?:mon|tues|wednes|thurs|fri|satur|sun)days?|payday|weekend|morning|afternoon|evening|time|coming|past|next';

	/** How many of the person's earlier questions a follow-up is read with. */
	const LOOK_BACK = 5;

	/** Characters of a long pasted text that are read: the question stands before or after it. */
	const READ_MAX = 8000;

	/** Tests hand in this site's people (names, lower case), its towns (callable( string $words ): bool) and its products' words. */
	public static $people   = null;
	public static $town     = null;
	public static $products = null;

	/** @var string[]|null the names on this site's accounts, read once per request */
	private static $staff = null;

	/** Forget the names read (a test). */
	public static function forget(): void {
		self::$staff = null;
	}

	/* ─────────────────────────── a turn ─────────────────────────── */

	/**
	 * What a whole turn is about: 'sales' (an old copy may answer it), 'pay', or '' (nobody can tell, so it waits like pay
	 * does). A follow-up is read with the person's questions before it, newest first, back to one that stands alone.
	 *
	 * @param string   $text   the person's own words
	 * @param string[] $before the person's earlier questions of this chat, oldest first
	 * @param bool     $old    the chat holds figures from an old copy: a follow-up that names a colleague may ask for a share of them
	 */
	public static function turn( string $text, array $before = array(), bool $old = false ): string {
		return self::look( $text, $before, $old )['about'];
	}

	/**
	 * turn(), and whether something in the question points to pay although nobody can tell: a number that may be a rate, a
	 * share, someone. { about, points }.
	 */
	public static function look( string $text, array $before = array(), bool $old = false ): array {
		$sales = false;
		$say   = static function ( string $about, bool $points = false ): array { return array( 'about' => $about, 'points' => $points || 'pay' === $about ); };
		foreach ( array_slice( array_merge( array( $text ), array_reverse( array_values( $before ) ) ), 0, self::LOOK_BACK + 1 ) as $i => $q ) {
			$q = (string) $q;
			$v = self::judge( $q, $old && 0 === $i );
			if ( 'pay' === $v['about'] ) {
				return $say( 'pay' );
			}
			if ( '' === $v['about'] ) {
				if ( 0 === $i ) {
					// "and for Riley?" after a question about pay is about pay
					$then = self::leans( $q ) && $before ? self::look( (string) end( $before ), array_slice( $before, 0, -1 ) )['about'] : '';
					return $say( 'pay' === $then ? 'pay' : '', $v['points'] );
				}
				return $say( $sales && ! $v['points'] ? 'sales' : '', $v['points'] );   // "How was May?" after "Good morning"
			}
			$sales = $sales || 'lean' !== $v['about'];
			if ( 'sales' === $v['about'] && ! self::follows( $q ) ) {
				return $say( 'sales' );
			}
		}
		return $say( $sales ? 'sales' : '' );
	}

	/**
	 * Does a question that nobody can place speak of pay as far as it is understood? Then the answer says that pay has to wait. A
	 * word of paying or owing left in it does, and so does whatever $points to somebody or to a rate (look()), unless it asks a price.
	 */
	public static function says_pay( string $text, bool $points = false ): bool {
		$t = self::worded( $text );
		if ( $points && ! preg_match( '/\b(?:we|you)\s+charge\b|\bprices?\b/u', $t ) ) {
			return true;
		}
		if ( preg_match( self::ALWAYS, $t ) || ZANA_Sales_Words::gets( $t ) || self::is_paid( $t ) ) {
			return true;
		}
		list( $t ) = self::without_incoming( $t, self::who(), self::capitals( $text ) );
		return 1 === preg_match( '/\b(?:pay|pays|paid|paying|owe|owes|owed|owing|earn(?:s|ed|ing|ings)?|raises?|advances?|pag(?:amos|ar|aron|u[e\x{e9}])|deb(?:o|emos))\b/u', $t );
	}

	/** Must this turn wait for the billing system: is it about pay, or not plainly about sales? */
	public static function asks( string $text, array $before = array() ): bool {
		return 'sales' !== self::turn( $text, $before );
	}

	/** Is this worded as a follow-up: a word or two, one of the openers, or "that", "those", "it"? Not when it asks how much of something it names itself, or about a pay day. */
	private static function leans( string $q ): bool {
		$l = (string) preg_replace( self::HEY, '', self::lower( trim( $q ) ) );
		if ( preg_match_all( "/[\p{L}\p{N}'%$.,-]+/u", $l ) < 3 ) {
			return true;
		}
		if ( preg_match( '/\b(?:that|those|these|them|it|this|again|eso|esos|esas)\b(?!\s+(?:' . self::PERIOD . '|' . self::DAYS . ')\b)/u', $l ) ) {
			return true;
		}
		if ( ! preg_match( self::FOLLOWS, $l ) || preg_match( '/\b(?:' . self::DAYS . ')\b/u', (string) preg_replace( '/\btime\b|\bpast\b|\bnext\b/u', ' ', $l ) ) ) {
			return false;
		}
		// "and how much in October?" is one; "and how much for the big job?" is a question of its own
		return ! preg_match( '/\b(?:how\s+much|cu[a\x{e1}]nto)\b/u', $l )
			|| '' === trim( (string) preg_replace( array( self::FOLLOWS, '/\b' . self::PERIOD . '\b/u', '/\b(?:how\s+much|cu[a\x{e1}]nto|was|is|did|we|do|for|in|by|the|of|a|en|de)\b/u', '/[^\p{L}\p{N}]+/u' ), ' ', $l ) );
	}

	/** Does this question lean on the one before it, or could it? (A short one with no plain word of sales may: "what's the average", "lamps in October".) */
	private static function follows( string $q ): bool {
		$l = (string) preg_replace( self::OF_WHAT, ' ', self::with_products( self::lower( trim( $q ) ) ) );
		return self::leans( $q ) || ( preg_match_all( "/[\p{L}\p{N}'%$.,-]+/u", $l ) <= 6 && ! preg_match( self::SALES, $l ) && ! self::topic( $l ) );
	}

	/* ─────────────────────────── one question ─────────────────────────── */

	/** 'pay', 'sales' or '' (neither can be told) of one question by itself. */
	public static function verdict( string $text ): string {
		$v = self::judge( $text )['about'];
		return 'plain' === $v ? 'sales' : ( 'lean' === $v ? '' : $v );
	}

	/**
	 * One question by itself: { about, points }. about: 'pay'; 'sales' (plainly, with a word of sales in it); 'plain' (nothing
	 * in it but a time, or the business: "How was May?"); 'lean' (understood, and it names nothing itself: "as a table");
	 * '' (something in it is not understood). points: that something is a number, a share or someone. $follow: the chat holds
	 * old figures, so a follow-up that names a colleague waits, whatever they did.
	 */
	private static function judge( string $text, bool $follow = false ): array {
		$say = static function ( string $about, bool $points = false ): array { return array( 'about' => $about, 'points' => $points || 'pay' === $about ); };
		$text = self::own_words( $text );
		$raw = strlen( $text ) > self::READ_MAX ? substr( $text, 0, self::READ_MAX / 2 ) . "\n" . substr( $text, -self::READ_MAX / 2 ) : $text;
		$raw = str_replace( array( "\u{2019}", "\u{2018}" ), "'", $raw );
		$raw = preg_match( '//u', $raw ) ? $raw : (string) preg_replace( '/[^\x09\x0a\x0d\x20-\x7e]/', ' ', $raw );   // not UTF-8, or cut inside a letter: its plain letters are read
		$t   = ' ' . self::lower( $raw ) . ' ';
		$t   = (string) preg_replace( array(
			'/\b(?:the\s+)?commissions?\s+(?:calculator|app|tool|page|screen)\b/u',   // an app's name
			'/\blabou?r\s+day\b/u',
			'/\bcu[a\x{e1}]nto\s+((?:me|nos)\s+)?sale\b/u',                              // Spanish "sale": what it costs
		), array( ' ', ' ', 'cuanto $1cuesta' ), self::our_name( $t ) );
		$t   = self::with_products( $t );
		// 1. only ever about pay
		if ( preg_match( self::ALWAYS, $t ) || preg_match( self::PAID_OUT, $t ) || preg_match( '/\b(?:is|are|was|were|be|been|get|gets|got)\s+(?:everyone|everybody|each\s+(?:person|one))\s+(?:paid|owed|due)\b/u', $t ) ) {
			return $say( 'pay' );
		}
		if ( ZANA_Sales_Words::gets( $t ) ) {
			return $say( '', true );   // "how much a lamp", "a quarter of that", "what payments did we make"
		}
		$t = ZANA_Sales_Words::typed_right( $t );
		$t = (string) preg_replace( self::WHO_IS_BEST, ' best sales ', $t );
		// 2. one of our own people, or our people by kind beside money
		$who_re = self::who();
		$sales  = (bool) preg_match( self::SALES, (string) preg_replace( '/\b' . $who_re . '\b/u', ' ', $t ) );
		$payish = (bool) preg_match( self::PAYISH, (string) preg_replace( '/\b(?:clos(?:e|ing)|conversion|win)\s+rates?\b/u', ' ', $t ) );
		if ( $payish && self::names_staff( $raw ) ) {   // the names are read only when they could matter
			return $say( 'pay' );
		}
		if ( preg_match( '/\b(?:pay|pays|paid|paying|owe|owes|owed|owing)\b[^.?!\n]{0,40}\b(?:' . $who_re . '|him|her(?=\s*(?:$|[?.!,]|for\b)))(?!\w)/u', $t )
			|| preg_match( '/\b(?:paid|owed|owing)\s+to\s+(?!(?:us|me|the\s+company|you|date)\b)\p{L}/u', $t ) ) {
			return $say( 'pay' );
		}
		if ( self::is_paid( $t ) ) {
			return $say( 'pay' );   // "was Alex Example paid", "what were the cleaners paid": whoever it is
		}
		// 3. what comes in is not what goes out
		list( $t, $in ) = self::without_incoming( $t, $who_re, self::capitals( $raw ) );
		$kinds = '\b(?:' . $who_re . '|' . self::WHO_ES . ')\b';
		$who   = (bool) preg_match( '/' . $kinds . '/u', $t );
		$costs = ! $who && preg_match( self::OTHER_COSTS, $t );
		$topic = $sales || self::topic( $t );
		$made  = '';
		if ( ! $costs && ( $who || ! self::names_source( $t ) ) ) {
			// 4. money going out, or our people by kind
			foreach ( self::going_out( $who_re ) as $re ) {
				if ( preg_match( $re, $t ) ) {
					return $say( 'pay' );
				}
			}
			if ( $who && ! preg_match( self::SOLD, (string) preg_replace( '/' . $kinds . '/u', ' ', $t ) ) ) {
				return $say( 'pay' );
			}
			// 5. "how much did X make"
			$made = self::someone_makes( $t, $who_re );
			if ( 'pay' === $made ) {
				return $say( 'pay' );
			}
			// 6. what is left over
			if ( ! $topic && preg_match( '/\b(?:pay|pays|paying|paid|owe|owes|owed|owing|earn(?:s|ed|ing|ings)?|due(?!\s+(?:to|dates?|diligence)\b)|pag(?:o|os|a|an|[o\x{f3}]|aron|ar\p{L}*|amos|u[e\x{e9}]|ad[oa]s?)|deb(?:e|en|o|emos|\x{ed}a\p{L}*)|cobr\p{L}*|toca\p{L}*|gan(?:[o\x{f3}]|a|an|[e\x{e9}]|ado|aron))\b/u', $t ) ) {
				return $say( 'pay' );
			}
		}
		if ( $follow && preg_match( ZANA_Sales_Words::AFTER_OLD, (string) preg_replace( ZANA_Sales_Words::AFTER_FINE, ' ', $t ) ) ) {
			return $say( '', true );   // "and out?", "the usual on those?"
		}
		// 7. is every word of it understood?
		$more = array( '/\b' . 'us\s+(?=(?:for|in|this|last)\b)/u' );
		if ( $in ) {
			$more[] = '/\b(?:money|dinero)\b/u';   // "who owes us money"
		}
		if ( $costs ) {
			$more[] = self::OTHER_COSTS;
			$more[] = '/\b(?:spen[dt]|spending|costs?|owe|owed|pay|paid|paying|payments?)\b/u';
		}
		if ( 'sales' === $made && ! preg_match( '/' . ZANA_Sales_Words::ONE_MAKES . '/u', $t ) ) {
			$more[] = '/\b(?:make|makes|made|making|earn|earns|earned)\b/u';
		}
		$words = ZANA_Sales_Words::read( $t, static function ( string $w ): bool { return self::is_town( $w ) || self::names_source( $w ); }, array_merge( $more, self::by_name( $raw, $in, $follow && self::leans( $text ) ) ) );
		if ( $words['left'] || $words['points'] ) {
			return $say( '', $words['points'] || self::names_staff( $raw ) );
		}
		// 8. plainly about sales; or plain, and about whatever stands before it
		if ( $topic || $in || $costs || 'sales' === $made || preg_match( self::MORE, $t ) || self::names_source( $t ) ) {
			return $say( 'sales' );
		}
		return $say( $words['when'] || preg_match( '/\b(?:we|us|our|business|company|open|growing|(?:better|worse|stronger|weaker|busier|bigger|smaller)\s+than|dashboard|big\s+picture|nos|nuestr[oa]s?|negocio|abiert[oa]s?)\b/u', $t ) ? 'plain' : 'lean' );
	}

	/** The message without a data block shared into it: that is data, not what the person asks. */
	private static function own_words( string $text ): string {
		$start = class_exists( 'ZANA_Markers' ) ? ZANA_Markers::data_start() : '';
		if ( '' === $start || false === strpos( $text, $start ) ) {
			return $text;
		}
		$x = preg_replace( '/^[^\n]*' . preg_quote( $start, '/' ) . '[^\n]*\n.*?(?:^' . preg_quote( ZANA_Markers::data_end(), '/' ) . '[ \t]*$|\z)/msu', ' ', $text );
		return is_string( $x ) ? $x : $text;
	}

	/**
	 * Patterns for the names in a question that have a place in one about sales: a colleague who sold something ("did Riley
	 * sell", "Riley's close rate") or who is written to ("tell Casey ..."), and a customer (whoever buys, owes or is billed).
	 */
	private static function by_name( string $raw, bool $in, bool $follow ): array {
		$out = array();
		if ( ! preg_match_all( "/\p{Lu}[\p{L}&'.-]*(?:\s+(?:\p{Lu}[\p{L}&'.-]*|\d{1,4}\b|&))*/u", $raw, $m ) ) {
			$m = array( array() );
		}
		$staff = is_array( self::$people ) ? self::$people : self::staff();
		$sold  = '(?:sell|sold|close|closed|book|booked|quote|quoted)';
		foreach ( $staff as $n ) {
			if ( false === mb_stripos( $raw, $n ) ) {
				continue;
			}
			$n     = preg_quote( $n, '/' );
			$out[] = '/\b(?:tell|message|email|text|write(?:\s+to)?)\s+' . $n . '\b|\b(?:message|email|note|text|letter)\s+(?:to|for)\s+' . $n . '\b|\blet\s+' . $n . '\s+know\b/u';
			if ( ! $follow ) {
				$out[] = '/\b(?:estimates?|quotes?)\s+did\s+' . $n . '\s+(?:send|write|win|make|do)\b|\bdid\s+' . $n . '\s+' . $sold . '\b|\b' . $n . '\s+' . $sold . '\b|\b' . $n . "'?s?\s+(?:sales|clos(?:e|ing)\s+rate|conversion(?:\s+rate)?|win\s+rate|estimates|jobs|leads|revenue)\b|\b(?:sold|sales|jobs|revenue|estimates|leads)\s+by\s+" . $n . '\b/u';
			}
		}
		foreach ( array_slice( $m[0], 0, 12 ) as $name ) {
			$l = preg_split( '/\s+/', self::lower( trim( (string) preg_replace( "/'s?$/u", '', $name ), " .'" ) ) );
			while ( $l && ZANA_Sales_Words::knows( (string) $l[0] ) ) {
				array_shift( $l );   // "Has", "Show": the sentence begins there
			}
			$l = implode( ' ', $l );
			if ( mb_strlen( $l ) < 3 || array_intersect( preg_split( '/\s+/', $l ), $staff ) || preg_match( '/^' . self::PERIOD . '$/u', $l ) ) {
				continue;
			}
			$n = preg_quote( $l, '/' );
			$out[] = $in
				? '/\b' . $n . "(?:'s)?\b|\b" . preg_quote( (string) strtok( $l, ' ' ), '/' ) . '\b/u'   // what they pay or owe is taken out already
				: '/\b(?:charged?|bill(?:ed)?|invoiced?|quoted?|(?:sell|sold)\s+to|invoices?\s+(?:to|for)|last\s+invoice\s+to)\s+' . $n . '\b|\b' . $n . "(?:'s)?\s+(?:buy|bought|spen[dt]|order(?:ed)?|purchased)(?:\s+(?:with|from)\s+us)?\b/u";
		}
		return $out;
	}

	/** Does it speak of something a sales question is about: TOPIC, or a customer by kind? */
	private static function topic( string $t ): bool {
		return preg_match( self::TOPIC, $t ) || preg_match( '/\b' . self::customer() . '\b/u', $t );
	}

	/** Our people by kind, with the business's own words for them. */
	private static function who(): string {
		return self::with_own( self::WHO, 'zana_staff_words' );
	}

	/** Customers by kind, with the business's own words for them. */
	private static function customer(): string {
		return self::with_own( self::CUSTOMER, 'zana_customer_words' );
	}

	/** A list of words with the ones the business adds on a filter. */
	private static function with_own( string $words, string $filter ): string {
		$more = function_exists( 'apply_filters' ) ? apply_filters( $filter, array() ) : array();
		$out  = '';
		foreach ( is_array( $more ) ? array_slice( $more, 0, 60 ) : array() as $w ) {
			$w = is_scalar( $w ) ? self::lower( trim( (string) $w ) ) : '';
			if ( preg_match( "/^\p{L}[\p{L} '-]{1,40}$/u", $w ) ) {
				$out .= '|' . preg_quote( $w, '/' ) . '(?:s|es)?';
			}
		}
		return '(?:' . $words . $out . ')';
	}

	/** 4: the patterns, on the text without the money that comes in. */
	private static function going_out( string $who_re ): array {
		$who = '(?:' . $who_re . '|him|her)';
		$det = '(?:(?:the|our|my|all|each|every|any|both|of|out|to|other|two|three)\s+){0,4}';
		$aux = '(?:(?:still|really|actually|currently|now|not|never|have|has|had|haven\'t|didn\'t|don\'t|to|should|would|will|must|need|needs|going|gonna|are|am|be|been|do|did|supposed)\s+)*';
		$sum = '\p{Sc}\s*\d';
		return array(
			'/\b(?:le|les|se\s+les?)\s+(?:deb(?:o|emos|e|en|\x{ed}a\p{L}*)|pag\p{L}*|toca\p{L}*|corresponde\p{L}*|doy|damos|dimos|di)\b/u',
			'/\b(?:debo|debemos)\b|\bpag(?:o|os|u[e\x{e9}]|amos|ar|ar[e\x{e9}]|aremos)\s+al?\s/u',
			'/\bpagar(?:le|les)\b|\bdar(?:le|les)\b|\bhay\s+que\s+pagar\b|\bme\s+(?:van\s+a\s+|va\s+a\s+)?(?:toca\p{L}*|pagan|pagaron|pagar\p{L}*|corresponde\p{L}*|deben?)\b|\b(?:gan[e\x{e9}]|gano|cobro|cobr[e\x{e9}])\b|\bllevo\s+ganad[oa]\b/u',
			'/\b' . self::WHO_ES . '\b.{0,40}\b(?:pag|deb|gan|cobr|toca)|\b(?:pag|deb|gan|cobr|toca)\p{L}*\b.{0,40}\b' . self::WHO_ES . '\b/u',
			"/\b(?:we|i|you|us|company|shop|store|business|he|she)\s+" . $aux . '(?:owe|owed|owing|pay|paid|paying)\b/u',
			"/\b(?:haven't|didn't|don't|not)\s+(?:we|i)\s+(?:owe|owed|pay|paid)\b/u",
			'/\b(?:pay|pays|paying|paid|payments?|owe|owes|owed|owing|due)\s+' . $det . '(?:' . $who . '|me|myself|everyone|everybody|people)\b/u',
			'/\b(?:give|gave|goes?|going|went|spen[dt]|spending|bills?\s+from|invoices?\s+from)\s+(?:to\s+|on\s+)?' . $det . $who . '\b/u',
			'/\b(?:crews?|installers?|technicians?|helpers?|subs|sub\s*-?\s*contractors?)\s+(?:bills?|invoices?)\b/u',
			'/\b(?:venmo|zelle|paypal|wire|transfer)\s+(?:to\s+)?(?!(?:payments?|deposits?|transfers?|jobs?|invoices?|in|on|from|us|this|last|as|and|or|for|by|via)\b)\p{L}+\s+for\b/u',
			'/\b(?:has|have|had|did|does|will)\s+(?!(?:we|it|that|this|these|those|the|our|all|any|every|an?)\b)\p{L}+\s+(?:been|be|get|gets|got)\s+paid\b/u',
			"/\b(?:his|her)\s+(?:numbers?|money|figures?)\b|\b(?!(?:customer|client|month|week|year|today|yesterday|company|bank|homeowner)'?s?\b)\p{L}[\p{L}-]{0,40}'s?\s+money\b/u",
			'/\bpayments?\s+(?:(?:made|sent|given|going|due)\s+)?to\b(?!\s+(?:us|the\s+company)\b)/u',
			"/\b(?:what|how\s+much)\s+(?:did|do|does|will|should|have)\s+(?:we|i)\s+(?:give|gave|given|send|sent)\s+(?!(?:away|up|back|a|an|as|in|customers?|clients?)\b)\p{L}/u",
			"/\bhow\s+much\b.{0,30}\b(?:goes|going|coming|went)\s+to\s+(?!(?:us|the\s+company|bed|tax(?:es)?|be)\b)\p{L}/u",
			'/\bbalance\s+(?:we|i)\s+have\s+with\b|\bdraws?\s+for\s+(?!(?:me|us|a|an|the|this|that)\b)\p{L}|\bmultipl\p{L}*\b.{0,30}' . $sum . '/u',
			'/\bcu[a\x{e1}]nto\s+(?:se\s+)?(?:sac|llev)(?:[o\x{f3}]|a|an|aron)\b/u',
			'/\bcut\s+(?:' . $det . $who . '|\p{L}+)\s+an?\s+che(?:ck|que)\b/u',
			'/\b(?:do|does|will|would|should|can)\s+' . $det . $who_re . '\s+(?:see|take|walk|pocket|clear|net|bring\s+home|expect)\b/u',
			'/\b(?:' . $who . '|he|she|i|everyone|everybody|they)\s+(?:get|gets|got|getting|be|been|being|was|were|is|are|am)\s+(?:\p{L}+\s+)?(?:paid|owed|due)\b/u',
			'/\b(?:was|were|is|are|am|be|been|get|gets|got|have|has)\s+' . $det . '(?:' . $who . '|he|she|i|everyone|everybody)\s+(?:still\s+|being\s+|getting\s+|all\s+|not\s+|been\s+)*(?:paid|owed|due|earning|getting)\b/u',
			'/\b' . $who_re . "(?:'s|s'|')?\s+(?:pay|cut|checks?|cheques?|share|earnings|rates?|percentage|totals?|costs?|hours)\b|\b(?:hours|costs?)\b.{0,40}\b" . $who_re . '\b/u',
			'/\b' . $who_re . '\s+(?:get|gets|getting)\s*(?:$|[?.!,]|(?:per|for|on|an?|each|every|this|that|next|last|in)\b|\p{Sc}|\d)/u',
			'/\b' . $who_re . '\b.{0,30}(?:' . $sum . '|\d\s*%|\bpercent\b)|(?:' . $sum . '|\d\s*%|\bpercent\b).{0,30}\b' . $who_re . '\b/u',
			'/\b(?:my|his|her)\s+(?:pay|check|cheque|cut|comp|share|percentage|earnings|take|total|split|draw|end|gross|net|piece|slice|bank|number(?!\s+one))\b/u',
			"/\\b(?:how\\s+much|what|what's|whats)\\b.{0,30}\\b(?:do|will|would|did|can|could|should|am)\\s+i\\s+(?!(?:sell|sold|bill|invoice|quote|charge|close|book|need|have|do|say|tell|ask|call|order|look|check|find|expect|know|see\\s+that|attention)\\b)\\p{L}/u",
			'/\b(?:did|do|will|would|am|have|can)\s+i\s+(?:ever\s+|still\s+)?(?:make|made|get|got|earn|earned|clear|owed|due)\b|\bgo(?:es)?\s+to\s+(?:who|whom)\b/u',
			'/\bvoy\s+a\s+(?:ganar|recibir|cobrar|sacar)\b/u',
			"/\b(?!(?:customer|client|month|week|year|today|yesterday|product|job|sale|invoice)s?'?s?\b)\p{L}[\p{L}-]{0,40}(?:'s?|s)\s+(?:pay|check|cheque|cut|earnings|percentage|split|take|rate)\b/u",
			'/\b(?:pay|cut|check|split|draw)\s+(?:for|of)\s+' . $det . $who . '\b/u',
		);
	}

	/** 3: the text without what customers pay and owe, and without what the company makes; and whether any of that was in it. */
	private static function without_incoming( string $t, string $who_re, ?array $caps = null ): array {
		$free = '(?:(?:still|really|actually|ever|already|have|has|had|haven\'t|hasn\'t|will|would|did|do|does|to|need|needs|yet|not|never|must|should|usually|always|typically|most|often)\s+)*';
		$few  = '(?:(?:still|really|actually|ever|already|have|has|had|haven\'t|hasn\'t|not|never|usually|always|typically|normally)\s+)*';
		$tail = '(?:\s+(?:me|us|the\s+company|back|late|early|in\s+full|their|the|for|on\s+time|yet|up))?';
		$in   = 0;
		// a customer pays or owes: "who owes me", "customers in Riverton paid"; not "who do we owe", "who gets paid", "contractor pay". A word between that nobody knows stays in the question
		$x = preg_replace_callback( '/\b(?!contractors?\b)' . self::customer() . '\s+((?:(?!(?:we|i|get|gets|got|getting|be|been|is|are|was|were|' . self::NO_NAME . ')\b)\p{L}+\s+){0,2}?)' . $free . '(?:pay|pays|paid|paying|owe|owes|owed|owing)\b' . $tail . '/u', static function ( $m ) use ( &$in ) {
			$in++;
			return ' ' . implode( ' ', array_filter( preg_split( '/\s+/', (string) $m[1] ), static function ( $w ) { return '' !== $w && ! ZANA_Sales_Words::knows( $w ) && ! preg_match( '/^(?:takes?|took|fully|partly|promptly|regularly|quickly|slowly|finally|needs?|prefer|tend|want|forg[eo]t|refused?)$/', $w ); } ) ) . ' ';
		}, (string) preg_replace( '/\bpay(?:s|ing)?\s+attention\b/u', ' attention ', $t ) );
		$t = is_string( $x ) ? $x : $t;
		// "did Example Homes pay", "the price they paid", "how much does Example Co owe": whoever pays is a customer, when it can be the name of one
		$x = preg_replace_callback( "/((?:\p{L}[\p{L}\p{N}'.&-]*\s+){1,9})(pay|pays|paid|paying|owe|owes)\b(\s+me\b)?(?=(.{0,14}))/u", static function ( $m ) use ( $who_re, $caps, &$in ) {
			$said = (string) preg_replace( '/\s+/u', ' ', $m[1] );
			$name = self::payer( $said, $m[2], (string) ( $m[4] ?? '' ), $who_re, $caps );
			if ( '' === $name ) {
				return $m[0];
			}
			if ( preg_match( "/^\s*(?:$|[?.!,]|\d|(?:us|yet|for|the|her|his|their|by|on|in|last|this|it|back|already|late|early|still|with|and)\b)/u", (string) ( $m[4] ?? '' ) ) ) {
				$in++;   // "did Example Homes pay yet": money that comes in ("did Casey pay Riley": who knows)
			}
			return substr( $said, 0, (int) strrpos( $said, $name ) ) . ' ';
		}, $t );
		$t = is_string( $x ) ? $x : $t;
		$x = preg_replace( array(
			'/\bpast\s+due\b|\b(?:paid\s+by|by|via|with|in|from|using|con|por)\s+(?:an?\s+|their\s+|customer\s+|personal\s+|credit\s+|debit\s+)?(?:checks?|cheques?|cash|cards?|zelle|venmo|paypal|ach|bank\s+transfer)\b|\btotal\s+paid\b(?!\s+to\b)/u',
			"/\b(?:are|were|is|was)\s+we\s+(?:still\s+)?owed\b|\bwe\s*(?:'re|\s+are|\s+were)\s+(?:still\s+)?owed\b|\b(?:have\s+)?owed\s+(?:back\s+)?to\s+(?:us|the\s+company)\b|\bowed\s+to\s+me\s+(?:by|from)\b|\bdue\s+(?:to\s+us|from)\b/u",
			// we are paid, by whoever: "did we get paid", "how long does it take to get paid"
			'/\bwe\s+(?:\p{L}+\s+)?(?:get|gets|got|getting|been|be|being)\s+paid\b|\b(?:days|long|time|take|takes|average)\b[^.?!]{0,30}\b(?:to|until|before)\s+(?:get|getting|be|being)\s+paid\b/u',
			'/\b(?:nos|qui[e\x{e9}]n(?:es)?\s+me)\s+(?:deb\p{L}*|pag\p{L}*)\b|\bme\s+deb(?:e|en|\x{ed}an)\s+(?:los\s+|las\s+)?client\p{L}*/u',
			'/\bpag(?:[o\x{f3}]|aron|an|a)\s+(?:el|la|los|las|un|una|mi|nuestr[oa]s?|cada|\p{L}+\s+client)\s*/u',
			'/\bse\s+cobr\p{L}*|\bpor\s+cobrar\b|\b(?:cobramos|ganamos|hemos\s+(?:cobrado|ganado))\b/u',
			'/\b(?:are|is|was|were)\s+(?:those|they|these|it|that|this)\s+(?:all\s+|both\s+|even\s+)?paid\b/u',
			'/\b' . self::ANYONE . '\s+' . $few . '(?:pay|pays|paid|paying|owe|owes)\b' . $tail . '/u',
			'/\b' . self::ANYONE . '\s+(?:still\s+|else\s+)?needs?\s+to\s+pay\s+(?:me|us)\b/u',
			'/\b(?:pay|pays|paid|owe|owes|owed)\s+us\b/u',
			// what the company makes
			'/\b(?:we|us|our|company|business|total|gross|net)\s+(?:(?:have|has|had|did|do|will|total|been|are|were|was|average|gross|net)\s+)*(?:earn(?:s|ed|ing|ings)?|make|makes|made|making)\b|\bearned\s+(?:revenue|income)\b/u',
		), ' ', $t, -1, $n );
		return array( is_string( $x ) ? $x : $t, $in + (int) $n > 0 );
	}

	/**
	 * Is somebody being paid or owed: "was Alex Example paid", "what were the cleaners paid", "did my brother get paid", "has the
	 * painter been paid"? Whoever it is: a customer pays, and is not paid. What is paid (an invoice, a deposit) is no one.
	 */
	private static function is_paid( string $t ): bool {
		$so   = '(?:(?:still|ever|already|also|all|both|each|not|never|yet|really|actually|finally|just|only|fully|even|usually|normally|typically|being|getting)\s+)*';
		$end  = '(?:which|that|who|whom|whose|what|how|when|where|why|if|whether|but|or|because|is|are|am|was|were|has|have|had|did|does|do|will|would|should|can|could|be|been|paid|unpaid|we|us|it|they|those|these|to|not|you|by|than)';
		$name = '((?:(?!' . $end . "\b)[\p{L}\p{N}][\p{L}\p{N}'.&-]*\s+){1,7}?)";
		$been = '(?:been|be|get|gets|got|gotten)\s+';
		if ( ! preg_match_all( "/(?:\b(?:is|are|am|was|were|isn't|aren't|wasn't|weren't)|'s)\s+" . $name . $so . "(?:paid|owed)\b|(?:\b(?:has|have|had|did|does|do|will|would|should|can|could|must|may|might|when|if|until|before)(?:n't)?)\s+" . $name . $so . $been . $so . '(?:paid|owed)\b/u', $t, $m, PREG_SET_ORDER ) ) {
			return false;
		}
		foreach ( $m as $x ) {
			$who = trim( '' !== trim( (string) $x[1] ) ? $x[1] : (string) ( $x[2] ?? '' ) );
			if ( preg_match( '/\b(?:amount|total|price|sum|deposit|most|least|average|last)\s+\p{L}/u', $who ) ) {
				continue;   // "what was the amount Example Homes paid": payer() looks at it
			}
			if ( '' !== $who && ! preg_match( '/\b(?:' . self::PAID_THINGS . '|and|the|an?|of|in|for|on|from|this|late|early|open|overdue|outstanding|due)$/u', $who ) ) {
				return true;
			}
		}
		return false;
	}

	/** The words written with a capital that no sentence asks for, lower case => true; null when nothing can be told by capitals: all is small, or all is not. */
	private static function capitals( string $raw ): ?array {
		if ( ! preg_match_all( "/(?<![.!?\n]\s)(?<![.!?\n])(?<=[^\s]\s)(\p{L}[\p{L}\p{N}'.&-]*)/u", $raw, $m ) ) {
			return null;
		}
		$big = array_filter( $m[1], static function ( $w ) { return 1 === preg_match( '/^\p{Lu}/u', $w ) && 'I' !== $w; } );
		return ! $big || count( $big ) >= 0.8 * count( $m[1] ) ? null : array_fill_keys( array_map( static function ( $w ) { return rtrim( self::lower( $w ), ".'" ); }, $big ), true );
	}

	/**
	 * The customer in the words before a "pay", "paid" or "owe", as they stand there: "example homes" of "how much did example
	 * homes "; '' when it is not said that a customer pays. A noun ("gross pay", "Friday pay") has no payer, and neither has what
	 * is paid out ("stipends paid"); "the painter", "my wife" are somebody of the house as far as anyone can tell.
	 */
	private static function payer( string $before, string $verb, string $next, string $who_re, ?array $caps ): string {
		$aux  = '(?:did|does|do|has|have|had|can|could|will|would|should|must|may|might)(?:n\'t)?';
		$so   = '(?:ever|already|still|actually|yet|not|never|usually|always|typically|just|finally|only)';
		$ours = '(?:company|shop|store|business|up|amount|money|am|me|you|we|i|they|he|she|boss|office|us|it|what|how|much|to|and|or|of|the|an?|for|is|are|was|were|be|been|being|get|gets|got|getting|who|need|needs|not|going|else|everyone|everybody|supposed|left|calculate|total|my|his|her|their|our|your|in|on|at|by|please|just|only|worth|then|when|where|why|which|last|next|this|that|these|those|years|months|days|weeks|if|because|than|with|from|' . self::PAID_THINGS . '|' . $aux . ')';
		if ( ! preg_match( "/^(.*?)((?:\b(?:{$so}|has|have|had|will|would|can|could|should|must|may|might|to)\s+)*)$/u", rtrim( $before ) . ' ', $m ) || '' === trim( $m[1] ) || ( 'pay' === $verb && preg_match( '/\bmay\s*$/u', $m[2] ) ) ) {
			return '';   // "show me May pay" is the month's
		}
		$helped = '' !== trim( (string) preg_replace( "/\b{$so}\b/u", '', $m[2] ) );   // "Example Homes has paid"
		if ( preg_match( '/\bto\s*$/u', $m[2] ) ) {   // "wants to pay", "has to pay": who does?
			$m[1] = (string) preg_replace( '/\s*\b(?:want(?:s|ed)?|likes?|take[ns]?|took|offer(?:s|ed)?|promise[sd]?|agree[sd]?|refuse[sd]?|forg[eo]ts?|tends?|plans?|able|tr(?:y|ies|ied)|start(?:s|ed)?|costs?|afford|remember(?:s|ed)?|decided?)$/u', '', trim( $m[1] ) );
		}
		$words  = preg_split( '/\s+/', trim( $m[1] ) );
		$named  = static function ( string $w ) use ( $caps ): bool { return null !== $caps && isset( $caps[ rtrim( $w, ".'" ) ] ); };
		$name   = array();
		while ( $words && count( $name ) < 5 ) {
			$w = (string) end( $words );
			if ( preg_match( "/^{$ours}$/u", $w ) && ! ( $name && $named( $w ) ) || ( $name && ! $named( $w ) && ZANA_Sales_Words::knows( $w ) ) ) {
				break;
			}
			array_unshift( $name, array_pop( $words ) );
		}
		$who = implode( ' ', $name );
		if ( '' === $who || preg_match( '/\b(?:' . $who_re . '|' . self::NO_NAME . ")\b|(?:'(?:s|ve|ll|re|d|m)?|n't)(?:\s|$)/u", $who ) ) {
			return '';
		}
		$first = (string) end( $words );   // what stands before the name
		$known = (bool) array_filter( $name, $named ) || preg_match( '/^(?:mrs?|ms|miss|dr)\b|\b(?:homes|inc|llc|ltd|corp|co|gmbh|family|properties|group|partners|bros|brothers)\.?$/u', $who );
		$asked = $helped || preg_match( "/^{$aux}$/u", $first );
		if ( ! $known && preg_match( '/^(?:the|our|my|an?|his|her|their|your|this|that|each|every|any|one|no)$/u', $first ) ) {
			return '';   // "has the painter paid", "did my wife pay"
		}
		if ( 'pay' === $verb ) {
			$asked = $asked || preg_match( "/(?:^|\s){$aux}\s+(?:the\s+)?$/u", implode( ' ', $words ) . ' ' );
			return $asked && ! preg_match( '/^(?:' . self::KIND_OF_PAY . '|' . self::PERIOD . '|' . self::DAYS . ')$/u', (string) end( $name ) )
				&& ! preg_match( '/^\s+(?:go|goes|went|come|comes|came|add|adds|look|looks|compare|compares|be|is|was|are|were|rise|rises|drop|change|total|run|cost|increase|decrease|grow|stay|differ|end|figures?|stubs?|slips?|per|work|works)\b/u', $next ) ? $who : '';
		}
		if ( 'paid' === $verb && ! $asked && ! $known && ! preg_match( '/^\s+(?:us|me|their|his|her|the\s+(?:invoice|deposit|balance|bill)|late|on\s+time|in\s+full|early|by\s+(?:check|card|cash)|with)\b/u', $next ) ) {
			return '';   // "stipends paid in June"
		}
		return $who;
	}

	/** 5: "how much did X make / get / earn / have due": 'pay' when X is a person as far as anyone can tell, 'sales' when it is the company, a product, a town ..., '' when nothing of the kind is asked. */
	private static function someone_makes( string $t, string $who_re ): string {
		if ( ! preg_match_all( "/\b(how\s+much|what|what's|whats|cu[a\x{e1}]nto)\s+((?:money|revenue|business|sales|cash)\s+)?(?:in\s+sales\s+)?(?:did|does|do|will|would|should|is|am|are|was|has|have|had|can|could)\s+((?:\p{L}[\p{L}'.-]*\s+){1,5}?)(?:(?:to|be|been|still|already|going|have)\s+)*(make|makes|made|making|get|gets|got|getting|earn|earns|earned|earning|gross|grossed|clear|cleared|bring\s+home|take|receive|due|owed|paid)\b(?!\s+(?:invoiced|billed|quoted|charged|up\b|in\s+purchases))/u", $t, $m, PREG_SET_ORDER ) ) {
			return '';
		}
		$sales = '';
		foreach ( $m as $x ) {
			$s     = trim( (string) preg_replace( '/^(?:the|our|a|an|all|each|every|these|those)(?:\s+|$)/u', '', trim( $x[3] ) ) );
			$money = '' !== trim( (string) $x[2] ) && ! preg_match( '/^(?:money|cash)/', trim( $x[2] ) );   // "how much revenue did ..."
			if ( preg_match( '/\b(?:sell|sold|close|closed|book|booked|bill|billed|quote|quoted)\b/u', $s ) ) {
				$sales = 'sales';   // "what did the reps sell and make"
				continue;
			}
			if ( preg_match( '/\b' . $who_re . '\b/u', $s ) ) {
				if ( ! $money ) {
					return 'pay';
				}
				$sales = 'sales';
				continue;
			}
			if ( '' === $s || preg_match( self::BUSINESS, $s ) || preg_match( '/\b' . self::customer() . '\b/u', $s ) || preg_match( '/^(?:mrs?|ms|miss|dr)\b/u', $s ) ) {
				$sales = '' === $s ? $sales : 'sales';
				continue;
			}
			if ( ! $money && ! self::is_town( $s ) ) {
				return 'pay';
			}
			$sales = 'sales';
		}
		return $sales;
	}

	/* ─────────────────────────── the business's own words ─────────────────────────── */

	/** A text as this reader takes it: lower case, the business's own name as "the company", its products called "product". */
	public static function worded( string $text ): string {
		return self::with_products( self::our_name( self::lower( str_replace( array( "\u{2019}", "\u{2018}" ), "'", $text ) ) ) );
	}

	private static function lower( string $t ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $t, 'UTF-8' ) : strtolower( $t );
	}

	/** The business's own name is the company, whatever its words mean. */
	private static function our_name( string $t ): string {
		$name = class_exists( 'ZDZ_Business_Profile' ) ? trim( self::lower( (string) ZDZ_Business_Profile::get( 'identity.trading_name', '' ) ) ) : '';
		if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name ) ) < 3 ) {
			return $t;
		}
		$x = preg_replace( '/(?<![\p{L}\p{N}])' . str_replace( ' ', '\s+', preg_quote( $name, '/' ) ) . '(?![\p{L}\p{N}])/u', 'the company', $t );
		return is_string( $x ) ? $x : $t;
	}

	/** What a number before it counts, as a pattern: pieces, units, and what the business sells ("June 12 lamps" is no day of June). */
	public static function goods(): string {
		static $made = array( '', '' );
		$names = array_slice( array_map( 'strval', array_keys( self::product_phrases() ) ), 0, 400 );
		usort( $names, static function ( $a, $b ) { return strlen( $b ) <=> strlen( $a ); } );
		$key = implode( '|', $names );
		if ( $key !== $made[0] || '' === $made[1] ) {
			$made = array( $key, '(?:products?|units?|pieces?|items?' . implode( '', array_map( static function ( $n ) { return '|' . str_replace( ' ', '\s+', preg_quote( $n, '/' ) ) . '(?:e?s)?'; }, $names ) ) . ')' );
		}
		return $made[1];
	}

	/** What the catalog and the rules call a product, by its words: phrase (each word without its plural s) => true. A name with a word of pay in it is left out. */
	private static function product_phrases(): array {
		if ( is_array( self::$products ) ) {
			$names = self::$products;
		} else {
			$names = array();
			try {
				$names = class_exists( 'ZANA_Count_Words' ) ? array_keys( ZANA_Count_Words::vocabulary() ) : array();
				$names = array_merge( $names, array_keys( ZANA_Ledger_Answers::categories() ) );
				foreach ( (array) ( ZANA_Ledger_Rules::get()['brands'] ?? array() ) as $words ) {
					$names = array_merge( $names, (array) $words );
				}
			} catch ( \Throwable $e ) {
				unset( $e );   // no catalog to read: only the general words are known
			}
		}
		$out = array();
		$pay = '/\b(?:pay\w*|paid|ow(?:e|es|ed|ing)|due|earn\w*|commission\w*|labou?r|wages?|salar\w+|bonus\w*|tips?|gross|net|balance|deposit|rate|hours?|check|cheque|share|split|money|cash|' . self::WHO . ')\b/u';
		foreach ( $names as $n ) {
			$p = implode( ' ', array_map( array( __CLASS__, 'one' ), array_filter( preg_split( '/[^\p{L}\p{N}]+/u', self::plain( self::lower( (string) $n ) ) ), 'strlen' ) ) );
			if ( strlen( $p ) >= 3 && ! preg_match( $pay, $p ) && ! preg_match( '/^(?:' . self::PERIOD . '|[\d ]+)$/u', $p ) ) {
				$out[ $p ] = true;
			}
		}
		return $out;
	}

	private static function one( string $w ): string {
		return strlen( $w ) > 3 && 's' === substr( $w, -1 ) && ! preg_match( '/(?:ss|us|is)$/', $w ) ? substr( $w, 0, -1 ) : $w;
	}

	/** Accents off, as the catalog's names are compared elsewhere: "lámpara" is "lampara". */
	private static function plain( string $w ): string {
		return strtr( $w, array( 'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ñ' => 'n', 'ç' => 'c' ) );
	}

	/** The text with each product it names called "product": at each word the longest name that starts there. */
	public static function with_products( string $t ): string {
		$names = self::product_phrases();
		if ( ! $names || ! preg_match_all( '/[\p{L}\p{N}]+/u', $t, $m, PREG_OFFSET_CAPTURE ) ) {
			return $t;
		}
		$max = 1;
		foreach ( array_keys( $names ) as $p ) {
			$max = max( $max, substr_count( (string) $p, ' ' ) + 1 );
		}
		$words = $m[0];
		$one   = array_map( function ( $w ) { return self::one( self::plain( $w[0] ) ); }, $words );
		$out   = '';
		$at    = 0;
		for ( $i = 0, $n = count( $words ); $i < $n; $i++ ) {
			for ( $len = min( $max, $n - $i ); $len >= 1; $len-- ) {
				if ( isset( $names[ implode( ' ', array_slice( $one, $i, $len ) ) ] ) ) {
					$last = $words[ $i + $len - 1 ];
					$out .= substr( $t, $at, $words[ $i ][1] - $at ) . 'product';
					$at   = $last[1] + strlen( $last[0] );
					$i   += $len - 1;
					break;
				}
			}
		}
		return $out . substr( $t, $at );
	}

	/** Does it name one of the business's lead sources? */
	private static function names_source( string $t ): bool {
		try {
			return class_exists( 'ZANA_Lead_Sources' ) && array() !== ZANA_Lead_Sources::groups_in( $t );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** Is this a town the ledger holds (its whole name, or its first whole words)? */
	public static function is_town( string $words ): bool {
		if ( is_callable( self::$town ) ) {
			return (bool) call_user_func( self::$town, $words );
		}
		if ( strlen( $words ) < 3 ) {
			return false;
		}
		try {
			foreach ( array_keys( ZANA_Ledger_Answers::cities() ) as $c ) {
				if ( (string) $c === $words || 0 === strpos( (string) $c, $words . ' ' ) ) {
					return true;
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return false;
	}

	/** Is one of our people named in the text ("rileys check" too)? */
	private static function names_staff( string $raw ): bool {
		$staff = is_array( self::$people ) ? self::$people : self::staff();
		if ( ! $staff || ! preg_match_all( "/\p{L}[\p{L}'-]*/u", $raw, $m, PREG_OFFSET_CAPTURE ) ) {
			return false;
		}
		$names    = array_flip( $staff );
		$products = null;
		foreach ( $m[0] as $w ) {
			$word = (string) preg_replace( "/'s?$/u", '', $w[0] );
			$low  = self::lower( $word );
			if ( ! isset( $names[ $low ] ) && strlen( $low ) > 3 && 's' === substr( $low, -1 ) && isset( $names[ substr( $low, 0, -1 ) ] ) ) {
				$low = substr( $low, 0, -1 );
			}
			if ( ! isset( $names[ $low ] ) ) {
				continue;
			}
			$products = null === $products ? ' ' . implode( ' ', array_keys( self::product_phrases() ) ) . ' ' : $products;
			if ( ! in_array( $low, self::WORDS_TOO, true ) && false === strpos( $products, ' ' . self::one( $low ) . ' ' ) ) {
				return true;
			}
			$before = rtrim( substr( $raw, 0, (int) $w[1] ) );
			if ( ! preg_match( '/^\p{Ll}/u', $w[0] ) && '' !== $before && ! preg_match( '/[.!?:\n]$/', $before ) ) {
				return true;
			}
		}
		return false;
	}

	/** This site's own people: the first and last names of everyone who may open the app, lower case. A shared device is nobody's name. */
	public static function staff(): array {
		if ( null !== self::$staff ) {
			return self::$staff;
		}
		self::$staff = array();
		if ( ! function_exists( 'get_users' ) ) {
			return self::$staff;
		}
		try {
			$users = (array) get_users( array( 'capability__in' => array( 'manage_options', 'zdz_access_app' ), 'fields' => array( 'ID', 'display_name' ), 'number' => 500 ) );
			if ( function_exists( 'update_meta_cache' ) && $users ) {
				update_meta_cache( 'user', array_map( static function ( $u ) { return (int) ( $u->ID ?? 0 ); }, $users ) );   // one read for all their first names
			}
			$out = array();
			foreach ( $users as $u ) {
				$uid = (int) ( $u->ID ?? 0 );
				if ( class_exists( 'ZANA_LLM_Client' ) && ZANA_LLM_Client::is_shared_device( $uid ) ) {
					continue;
				}
				$first = function_exists( 'get_user_meta' ) ? get_user_meta( $uid, 'first_name', true ) : '';
				$name  = self::lower( preg_replace( '/@.*$/', '', (string) ( $u->display_name ?? '' ) ) . ' ' . ( is_string( $first ) ? $first : '' ) );
				if ( preg_match_all( "/\p{L}[\p{L}'-]{2,}/u", $name, $m ) ) {
					foreach ( $m[0] as $w ) {
						$out[ $w ] = true;
					}
				}
			}
			self::$staff = array_map( 'strval', array_keys( $out ) );
		} catch ( \Throwable $e ) {
			self::$staff = array();
		}
		return self::$staff;
	}
}
