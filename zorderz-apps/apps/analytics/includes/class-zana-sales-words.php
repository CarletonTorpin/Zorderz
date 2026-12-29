<?php
/**
 * ZANA_Sales_Words — is every word of this question one that an ordinary question about sales is made of? Pure words.
 *
 * Asked by ZANA_Staff_Pay after it has looked for pay, and before an old copy of the billing system may answer. A list of
 * the ways to ask about pay is never complete: "fifteen a pop", "the envelopes", "her slice", "and the ten". So it is not
 * enough that a question has a word of sales in it and none of pay. Everything in it has to be understood:
 *
 *   times       what ZANA_Ledger_Periods reads, and the names of months, quarters and years
 *   numbers     only one that says what it is for: "top 5", "over $500", "the last 90 days", "invoice 1009", a postal code,
 *               "three best months". Any other may be a rate ("at 15", "x 0.08", "60/40", "the ten")
 *   people      the one who asks only as that ("show me", "my customers", "compare them for me"); who sells only when it is
 *               about what they sold ("rank the reps by sales", "what did Riley sell"); "they" and "them" only when the
 *               question has said who or what they are, or puts them in a list ("sort them by date"); nobody else
 *   the rest    words of sales, of asking and of showing (SALES_WORDS, WORDS), the business's products, towns, lead sources
 *               and customers
 *
 *   slips       a word of sales with one letter wrong, or two that changed places ("novmber", "slaes"): never a word of pay
 *
 * A shape takes along only the words that it names. Several have an open place ("customers ... spent"): a word that nobody
 * knows and that only stood there stays in the question ("customers draws spent"), and is judged like any other (without()).
 * And some wordings ask what somebody gets whatever their words are known for (GETS): "a quarter of that", "how much a lamp".
 *
 * What is left over is returned. With anything left the question waits for the billing system, like a question about pay: a
 * word too few in these lists costs an answer during an outage; a word of pay that nobody listed is caught by not being
 * here. So a word belongs in them only when no question about pay is made with it alone.
 *
 * English and Spanish.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Sales_Words {

	/** A number as it is typed, with its money sign, percent sign or "k". */
	const N = '(?:\p{Sc}\s?)?\d[\d,.]*(?:\s?%|\s?k\b|\s(?:thousand|percent|mil)\b)?';

	/** What a number may count or measure in a question about sales, and what may stand between. */
	const COUNTED = '(?:days?|weeks?|months?|years?|quarters?|hours?|towns?|cit(?:y|ies)|areas?|customers?|clients?|jobs?|invoices?|estimates?|quotes?|orders?|sales|leads?|products?|sources?|categor(?:y|ies)|lines?|rows?|columns?|sentences?|words?|bullets?|numbers|figures|charts?|tables?|d[i\x{ed}]as|semanas|meses|a[n\x{f1}]os|clientes|trabajos|facturas|ciudades|ventas)';
	const KIND    = '(?:best|worst|biggest|largest|smallest|highest|lowest|top|latest|newest|oldest|last|first|next|different|new|open|unpaid|overdue|full|calendar|short|busiest|slowest|mejores|peores|[u\x{fa}]ltim[oa]s)';

	const WEEKDAY = '(?:(?:mon|tues|wednes|thurs|fri|satur|sun)days?|lunes|martes|mi[e\x{e9}]rcoles|jueves|viernes|s[a\x{e1}]bados?|domingos?)';
	const MONTH   = '(?:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sept?|september|oct(?:ober)?|nov|november|dec|december)';

	/** Shapes with a number that says what it is for. */
	const EXPLAINED = array(
		'/\bproducts?\s+\d+(?:\.\d+)?\s*(?:x|by)\s*\d+(?:\.\d+)?\b|\b\d+(?:\.\d+)?\s*(?:x|by)\s*\d+(?:\.\d+)?\s+products?\b/u',   // a size
		'/\b(?:top|best|worst|last|past|previous|next|first|latest|biggest|largest|smallest|[u\x{fa}]ltim[oa]s|primer[oa]s|mejores)\s+(?:the\s+)?\d{1,3}\b(?!\s*(?:%|percent))/u',
		'/\b(?:over|under|above|below|exceeding|(?:more|less|fewer|greater|bigger|larger|smaller|higher|lower)\s+than|at\s+least|at\s+most|up\s+to|between|m[a\x{e1}]s\s+de|menos\s+de)\s+(?!\d{1,2}(?:\s+(?:and|to|or|y)\s+\d{1,2})?\b(?![.,]?\d|\s?(?:%|k\b)|\s+(?:(?:and|to|or|y)\s+|(?:thousand|percent|mil|dollars|bucks|euros)\b|(?:' . self::KIND . '\s+){0,2}' . self::COUNTED . '\b)))' . self::N . '(?:\s+(?:and|to|or|y)\s+' . self::N . ')?(?!\s*(?:people|persons?|heads?|ways?|of\s+us|each|apiece|per\b|an?\s))/u',
		'/\b\d{1,3}(?:\s+' . self::KIND . '){0,2}\s+' . self::COUNTED . '\b/u',
		'/\b(?:invoice|estimate|quote|order|job|number|no|numbers|zip|zip\s*code|post(?:al\s*)?code|factura|presupuesto)s?\s*#?\s*\d[\d-]*\b(?!\s*(?:%|percent))|#\s?\d[\d-]*\b/u',
		'/(?<![\d$.,x*\/])\b\d{5}\b(?![\d%.,]|\s*(?:x|times|percent)\b)/u',                                                                // a postal code
	);

	/** Shapes of asking and showing whose words stand for nothing else. */
	const SHAPES = array(
		'/\b(?:split|divided?|grouped?|broken|separated?)\s+(?:it\s+|that\s+|them\s+|up\s+|down\s+)*(?=by\s)/u',
		'/\b(?:can|could|would|will)\s+(?:i|you)\s+(?:please\s+)?(?:see|get|have|know|tell\s+me|show\s+me|give\s+me|list|compare|explain|chart|put|run|pull|summari[sz]e)\b/u',
		"/\b(?:i|we)(?:\s+(?:would|just)|'d)?\s+(?:want|like|need|wanted)(?:\s+to)?\s+(?:know|see|compare|understand|look\s+at)\b/u",
		'/\b(?:show|tell|give|get)\s+(?:me|us)\b|\blet\s+(?:me|us)\s+(?:see|know)\b|\bi\s+(?:mean|meant|think|wonder|guess)\b|\b(?:should|do|can|must)\s+i\s+(?:know|find|see|look|chase|call|remind|follow\s+up|focus)\b/u',
		'/\bmy\s+(?:own\s+)?(?:(?:best|top|biggest|largest|oldest|newest|open|unpaid|overdue|repeat|new|regular)\s+)?(?:sales|revenue|customers?|clients?|business|company|shop|store|invoices?|jobs?|estimates?|leads?|towns?|products?|question|last\s+question)\b/u',
		'/\bmis?\s+(?:ventas|clientes?|facturas?|negocio|empresa|tienda|trabajos?)\b/u',
		'/\b(?:share|percent|percentage|portion|proportion)\s+of\s+(?=(?:(?:our|the|all|total|these|those)\s+)*(?:sales|revenue|turnover|jobs|customers|invoices|estimates|leads|orders|business|products?|them|that|it)(?:\W|$))/u',
		'/\b(?:clos(?:e|ing)|conversion|win|acceptance|growth)\s+(?:rates?|percentage)\b/u',
		'/\b(?:per|by|each|every|por|cada)\s+(?:calendar\s+)?(?:day|week|month|quarter|year|job|invoice|customer|client|order|sale|estimate|town|city|area|zip(?:\s*code)?|region|source|lead\s+source|categor(?:y|ies)|type|kind|size|status|d[i\x{ed}]a|semana|mes|a[n\x{f1}]o|cliente|ciudad|trabajo|factura)\b|\b(?:by|por)\s+(?:products?|productos?|amount|value|date|size|name|importe|fecha)\b/u',
		'/\bhow\s+many\s+people\b(?=.*\b(?:bought|buy|owe|ordered|repeat|returned)\b)|\bpeople\s+(?:who|that)\s+(?:bought|buy|owe|ordered)\b/u',
		'/\b(?:customers?|clients?|they)\s+(?:\p{L}+\s+)?(?:spend|spent|spending)\b|\bside\s+by\s+side\b|\b(?:customers?|clients?|leads?|jobs?|orders?|estimates?|sales|invoices?)\s+(?:did|do|have)\s+we\s+(?:get|got)\b/u',
		'/\bnet\s+(?=(?:revenue|sales)\b)|\b(?:payments?|deposits?|checks?)\s+received\b|\b(?:estimates?|quotes?|deposits?|invoices?|payments?)\s+(?:\p{L}+\s+)?(?:are|is)\s+(?:still\s+)?pending\b|\bpending\s+(?=(?:estimates?|quotes?|deposits?|invoices?|payments?)\b)|\bcredit\s+cards?\b|\b(?:invoices?|estimates?|quotes?)\s+(?:get|got)\s+(?=(?:paid|accepted|approved|declined)\b)/u',
		'/\bcash\s+(?=collected\b)|\bhow\s+much\s+(?:money\s+|cash\s+)?did\s+we\s+(?:get|collect|take\s+in)\b(?!\s+(?:for|to|from|on)\b)|\b(?:which|what)\s+(?:town|city|area|product|customer|month|year|quarter|source)\s+(?:makes?|made|brings?|brought)\s+(?:in\s+)?(?:us\s+)?(?:in\s+)?the\s+(?:most|least)\s+money\b|\bpay\s+attention\b|\bnos\s+deben?\b(?:\s+(?:m[a\x{e1}]s\s+)?dinero\b)?|\bse\s+vend(?:i[o\x{f3}]|ieron|en?)\b/u',
		'/\b(?:sell|sold|sales|revenue|invoiced?|invoices|estimates|billed)\b[^.?!]*\K\b(?:on|last)\s+(?:last\s+)?' . self::WEEKDAY . '\b/u',
		'/\bturn(?:s|ed|ing)?\s+into\s+(?=(?:jobs?|sales?|customers?|clients?|orders?|invoices?)\b)|\bwait(?:s|ing)?\s+(?:for|on)\s+(?:an?\s+|our\s+)?(?:answers?|repl(?:y|ies)|approval|decisions?)\b|\bdo\s+people\s+(?=(?:buy|order)\b)|\bsince\s+(?:last\s+)?' . self::WEEKDAY . '\b|\b(?:to|for)\s+my\s+(?=(?:accountant|bookkeeper|bank)\b)|\b(?:for|at|in|before)\s+(?:the|our|my)\s+(?:team|staff|sales|weekly|monthly)\s+meeting\b/u',
		'/\bhow\s+many\s+times\b|\bcu[a\x{e1}]ntas\s+veces\b/u',
		"/\b(?:how|what)(?:'s|\s+(?:is|are|was|were|did|does|do|has|have))?\s+(?:(?:we|the|our|business|company|sales|things|it|that|this|everything|all|shop|store|products?|still|been)\s+){0,4}(?:going|go|gone|looking|look|doing|do|done|shaping\s+up|coming\s+along)(?:\s+like)?\b/u",
		'/\bmake\s+(?:it|that|this|them)\s+(?:a\s+|an\s+|into\s+an?\s+)?(?:shorter|longer|simpler|clearer|table|chart|list|graph)\b|\b(?:break|broken|breaking)\s+(?:it\s+|that\s+|them\s+)?down\b/u',
		'/\bdraw\s+(?:me\s+)?(?:a|the)\s+(?=(?:chart|graph|table)\b)|\brepeat\s+work\b|\bcost\s+per\s+lead\b|\ba\s+lead\s+costs?\b/u',
		'/\bput\s+(?=(?:\S+\s+){1,5}in(?:to)?\s+(?:a|one)\s+(?:table|chart|list|graph|product)\b)|\bin\s+other\s+words\b/u',   // "product": a business may sell tables
		'/\b(?:we|been|were|was|are|is|not)\s+(?:\p{L}+\s+)?sen[dt]\b/u',
		'/\b(?:at|by|before|since|from|until)\s+the\s+(?:end|start|beginning|middle)\s+of\b/u',
		'/\bmoney\s+(?:came|comes|come|coming|got)\s+in\b|\b(?:come|came|comes|coming)\s+back\b|\bhow\s+far\s+off\b|\bgross\s+(?:margins?|revenue|sales|profits?)\b|\bdiscounts?\b[^.?!]{0,20}\b(?:give|gave|given)\b|\b(?:give|gave|given)\s+(?:\p{L}+\s+){0,2}discounts?\b/u',
		'/^\W*good\s+(?:morning|afternoon|evening|day)\b/u',
		'/(?:^\W*|[.!?,]\s*|\b(?:please|and|then|you|also|just)\s+)(?:e-?mail|mail|text|message|send)\s+me\s+(?=(?:an?|the|our|my|this|that|these|those|it)\b)/u',
		'/(?:^\W*|[.!?]\s*|\b(?:please|then|you)\s+)make\s+(?:me\s+)?an?\s+(?:table|chart|list|graph|product|summary|report)\s+(?=(?:of|with|from|showing|comparing)\b)/u',
		'/\badd\s+(?=(?:(?:the\s+)?(?:last|this|previous)\s+(?:year|month|week|quarter)|the\s+(?:year|month|week|quarter)\s+before|20\d\d|an?\s+total|totals)\b)/u',
		'/\bhow\s+long\s+(?:does|do|did|will|would|has|have)\s+(?:(?:it|they|we|customers?|clients?|people|an?|the|our|most|average|estimates?|quotes?|jobs?|invoices?|orders?)\s+)*tak(?:e|es|en)\b(?:\s+(?:us|them)\b)?|\btakes?\s+(?:us\s+)?to\s+(?=(?:close|accept|approve|answer|finish|complete|invoice|sell|pay)\b)/u',
		'/\b(?:which|what)\s+(?:(?:lead\s+)?source|town|city|area|product|month|week|quarter|year)\s+(?:makes?|made|brings?|brought|gets?|got)\s+(?:in\s+)?(?:us\s+)?(?:in\s+)?the\s+(?:most|least|fewest)\s+(?=(?:sales|revenue|leads|jobs|customers|business|orders|estimates|invoices)\b)/u',
		'/\bbest[\s-]+sell(?:ers?|ing)\b(?!\s+(?:get|gets|make|makes|made|earn|earns|take|takes)\b)/u',
		'/\b(?:is|are|was|were|it|things|sales|business)\s+(?:it\s+|things\s+|sales\s+|business\s+)?getting\s+(?=(?:better|worse|busier|slower|bigger|smaller|stronger|weaker|quieter)\b)|\bslowing\s+down\b/u',
		'/(?:^\W*|\b(?:what(?:\'s|\s+is|\s+was)|show(?:\s+me)?|list|and)\s+(?:the\s+|our\s+)?)(?:average\s+|median\s+)?(?:selling\s+)?price\s+per\s+product\b/u',
		'/\baccounts\s+receivable\b|\bleft\s+(?:us\s+)?a\s+review\b|\bwho\s+(?:has\s+|have\s+)?(?:spends?|spent)\b(?!\s+(?:on|for)\b)|\b(?:referrals?|reviews?|calls?|requests?)\s+(?:did|do|have)\s+we\s+(?:get|got)\b/u',
		'/\b(?:ads?|campaigns?|websites?|marketing|google|facebook)\s+(?:actually\s+|really\s+|still\s+)?work(?:s|ed|ing)?\b|\bbring(?:s|ing)?\s+(?:us\s+)?(?=(?:customers|leads|jobs|sales|business)\b)/u',
		'/\b(?:\d{1,3}|two|three|four|five|six|ten)\s+or\s+(?:more|fewer|less)\s+(?=' . self::COUNTED . '\b)/u',
		'/\b(?:our|a|the|best)\s+record\b|\brecord\s+(?=(?:day|week|month|quarter|year|sales)\b)|\busually\s+(?=(?:slow|slower|busy|busier|quiet|strong|weak|good|bad|sell|high|low)\b)/u',
		'/\bround(?:ed)?\s+(?:(?:it|that|them|the\s+(?:numbers?|figures?|totals?))\s+)?(?:(?:up|down|off)\s+)?(?:to\s+)?(?:the\s+)?nearest\s+(?:dollar|euro|pound|ten|hundred|thousand|\d+)\b/u',
		'/\bgross\s+and\s+net\s+(?=(?:sales|revenue)\b)|\bnet\s+and\s+gross\s+(?=(?:sales|revenue)\b)|\bnet\s+\d{2}\s+(?=(?:invoices?|terms|customers?)\b)|\b(?:net|payment)\s+terms\b/u',
		'/\bby\s+age\b|\botra\s+vez\b/u',
		'/\bclientes?\s+(?:(?:que|no|ya|todav[i\x{ed}]a|a[u\x{fa}]n|nos|han|ha)\s+)*(?:pag(?:ado|aron|[o\x{f3}]|an?)|deben?)\b/u',
		'/\b(?:sold|sell|did|do)\s+well\b|\b(?:out\s+of|instead\s+of|as\s+well|so\s+far|at\s+all|all\s+in\s+all|of\s+course|for\s+example|big\s+picture|on\s+track|year\s+to\s+date|month\s+to\s+date)\b/u',
	);

	/** What asks what somebody gets, or what goes out, although every word of it is one of sales too: on the question with its products called "product". */
	const GETS = array(
		// a price for a piece, and nobody said whose: "how much a lamp", "by the lamp", "May 5 a lamp"
		'/\bhow\s+much\s+(?:is\s+(?:it|that)\s+|for\s+)?(?:an?|per|each|every|by\s+the)\s+(?:\p{L}+\s+)?(?:products?|units?|pieces?|items?|jobs?|hours?)\b(?!\s+(?:cost|price|sell|run|orders?|sales?|invoices?))/u',
		'/\b(?:by|per)\s+the\s+(?:product|unit|piece|item|hour|job)\b/u',
		'/\b' . self::MONTH . '\s+\d{1,2}(?:st|nd|rd|th)?\s+(?:an?|per|each|every|apiece|off|times|points?|percent|bucks|dollars)\b(?!\s+(?:20\d\d|day|week|month|year)\b)/u',
		// a share: "a quarter of that", "less a third", "a quarter off"
		'/\b(?:an?|one|two|three|1|2|3|un|una|la)\s+(?:half|halves|thirds?|quarters?|fourths?|mitad|tercio|cuarto)\s+(?:of|de|off|on)\b(?!\s+(?:the\s+|our\s+|all\s+)*(?:year|20\d\d|customers?|clients?|towns?)\b)|\bquarter\s+off\b/u',
		'/\b(?:less|minus|take|off|after|and|plus)\s+(?:an?|the)\s+(?:quarter|third|fourth|half)\b(?!\s+(?:quarter|largest|biggest|best|half|of\s+(?:20|last|this|the\s+(?:year|month))))/u',
		// "what does that get me", "how much will you give me", "what will June pay me"
		'/\b(?:what|whatever|how\s+much|cu[a\x{e1}]nto)\b[^.?!;,]{0,60}?\b(?<!and )(?:get|gets|got|getting|give|gives|gave|giving|make|makes|made|making|sends?|sent|nets?|leaves?|left|brings?|brought|means?|worth|pays?|paid|paying)\s+(?:to\s+|for\s+)?me\b/u',
		// money that goes out: "what payments did we make", "payments for the installs", "payments out"
		'/\bpayments?\s+(?:that\s+)?(?:we|i|you|the\s+(?:company|office|boss))\s+(?:\p{L}+\s+)?(?:made|make|sent|send|gave|give)\b|\bpayments?\s+(?:did|do|have|had|will|should)\s+(?:we|i|you)\s+(?:make|made|send|sent|give)\b|\b(?:we|i)\s+(?:made|make|sent|send)\s+(?:an?\s+|the\s+|any\s+)?payments?\b|\bpayments?\s+out\b(?!\s+of)|\bpayments?\s+for\s+(?:\p{L}+\s+)?(?:install\p{L}*|deliver\p{L}*|repairs?|labou?r|work|help)\b/u',
		'/\bwhom?\s+to\b(?=\s*(?:$|[,.?!]|(?:and|for|in|on)\b))|\bto\s+whom?\b|\bma(?:k|d)e\s+(?:\p{L}+\s+){1,3}whole\b/u',   // "October payments, who to and how much", "did we make Alex whole"
		// what we are billed, or are late with
		'/\bwe\s+(?:were|got|are|get|have\s+been|had\s+been)\s+(?:billed|charged|invoiced)\b|\b(?:were|are)\s+we\s+(?:being\s+|getting\s+)?(?:billed|charged|invoiced)\b|\bhave\s+we\s+(?:ever\s+)?been\s+(?:billed|charged|invoiced)\b|\b(?:billed|charged|invoiced)\s+to\s+us\b|\b(?:overdue|due|owed|outstanding|late)\b[^.?!]{0,40}\bfrom\s+us\b/u',
		'/\b(?:are|were)\s+we\s+(?:\p{L}+\s+)?late\b|\bwe(?:\s+are|\s+were|\'re)\s+(?:\p{L}+\s+)?late\s+(?:on|with)\b/u',
		'/\btrue[\s-]*ups?\b|\bpiece\s+counts?\b|\bwho\s+has\s+(?:what|it|them|' . ZANA_Staff_Pay::PERIOD . ')\b|\bwhat\s+(?:we|i|they)\s+(?:said|say|agreed|promised|told)\b/u',
		// "June for both", "what does June pay", "who is the most expensive"
		'/\b(?:for|to|between)\s+both\b(?!\s+(?:of\s+(?:the|these|those|our)\s+)?(?:\p{L}+\s+)?' . self::COUNTED . '\b)(?!\s+' . ZANA_Staff_Pay::PERIOD . '\b)|\b(?:what|how\s+much)\s+(?:does|did|do|will|would)\s+(?:' . ZANA_Staff_Pay::PERIOD . '|it|that|this)\s+pay\b|\bwho\s+(?:is|are|was|were)\s+(?:the\s+|our\s+)?(?:(?:most|least)\s+(?:expensive|costly)|cheapest|priciest|costliest)\b/u',
		'/\bcarr(?:y|ies|ied|ying)[\s-]+over\b|\bwho\s+(?:\p{L}+\s+){0,2}?(?:is|are|was|were|be|been|gets?|got|getting)\s+(?:(?:still|all|not|already)\s+)*(?:paid|owed|due|what|money)\b/u',
	);

	/** One letter off these, a word is read as them. Only words that no word of pay is one letter away from. */
	const NEAR    = 'january february september october november december invoice invoices invoiced estimate estimates customer customers revenue quarter yesterday compare compared outstanding overdue product products category categories average';
	/** ... and with two letters side by side changed places, these. */
	const SWAPPED = 'many much what with this that have from last year month week sales sold sell jobs were when which show give total city town';

	/** "Compare them for me": the one who asks, and nothing that goes to them. */
	const FOR_ME = '/^\W*(?:please\s+|now\s+|ok\s+|and\s+)*(?:compare|show|list|pull|run|chart|graph|plot|sum|summari[sz]e|explain|break|put|find|check|look|sort|count|describe)\b.*\K\bfor\s+me\b/u';

	/** Who sells, in a question about what they sold. */
	const SELLERS = '/\b(?:(?:which|what|best|top|our|by|rank|each|every|all|the|per)\s+){1,3}(?:salespe(?:rson|ople)|sales\s+(?:team|reps?|staff|people)|reps?|vendedor(?:es|a|as)?)\b/u';

	/** A share, or a word for what someone gets: said with one of these, a question is more than not understood. */
	const RATES = '/\b(?:half|halves|thirds?|fourths?|fifths?|sixths?|sevenths?|eighths?|ninths?|tenths?|twelfths?|mitad|tercio|d[e\x{e9}]cim[oa]|rates?|pct|points?|cuts?|slices?|bits?|parts?|shares?|splits?|each|apiece|a\s+(?:piece|pop)|per|comms?|royalt\p{L}+|residuals?|tiers?|quotas?|envelopes?|times|multipl\p{L}+|divid\p{L}+|minus|less|double[d]?|tasa|parte|partes)\b|[*\x{d7}\x{f7}]/u';

	/** Someone, rather than the business or its customers. */
	const SOMEONE = '/\b(?:i|me|my|mine|myself|he|she|him|his|hers?|himself|herself|guys|boys|girls|lads|team|crews?|staff|installers?|techs?|technicians?|helpers?|workers?|employees?|sellers?|reps?|salespe(?:rson|ople)|person|people|everyone|everybody|yo|m[i\x{ed}]|m[i\x{ed}]o|ella|muchachos|chicos|equipo|instalador\p{L}*|vendedor\p{L}*)\b/u';

	/** "They", "them", "their" that stand for what a list holds, not for someone who gets something. */
	const LISTED = '/\b(?:which|how\s+many|all|any|some|most|none|both|two|three|four|five)\s+of\s+them\b|\b(?:list|sort|rank|group|show|chart|graph|compare|count|explain|describe|add\s+up)\s+them\b|\bput\s+them\s+in(?:to)?\s+(?:a|one|order)\b|\b(?:are|were)\s+they\b(?!\s+(?:up|down|at|due|owed|in\s+for)\b)|\bdo\s+they\s+(?:come\s+back|buy|still\s+buy)\b/u';

	/** ... or for what the same question named before. */
	const NAMED = '/\b(?:customers?|clients?|buyers?|invoices?|estimates?|quotes?|jobs?|orders?|towns?|cities|products?|leads?|months?|clientes?|facturas?|trabajos?|productos?)\b[^.?!]*?\b(?:they|them|their)\b/u';

	/** What one of them makes: a rate, although "lamps made" is about sales. */
	const ONE_MAKES = '\b(?:one|another|an)\s+(?:(?:more|extra|single|additional)\s+)?(?:products?|jobs?|sales?)\s+(?:makes?|brings?|earns?)\b|\ba\s+(?:single\s+)?products?\s+(?:makes?|earns?)\b';

	/** "The May run" is a day people are paid; "run the numbers" is not, and "run us" is a cost. */
	const THE_RUN = '\b(?:the|this|next|last|' . self::MONTH . ')\s+(?:(?:next|last|first|second|big|products?|' . self::MONTH . ')\s+)?runs?\b(?!\s+(?:the|a|an|me|it|that|this|those|them)\b)|\b(?:run|runs)\s+us\b';

	/** With an old figure in the chat, words that may stand for what someone gets every time, for the day they get it, or for money that goes out. */
	const AFTER_OLD = '/\busual(?:ly)?\b|\bsame\s+again\b|\b(?:like|as)\s+(?:last\s+time|the\s+last\s+time|always|before|ever)\b|\bsame\s+(?:deal\s+|amount\s+)?(?:as|like)\s+(?:last|the\s+last|before|always|ever|usual)\b(?!\s+(?:year|month|quarter|week|summer|spring|fall|autumn|winter)\b)|\b(?:for|to|between|with|among)\s+(?:all|both|each|the\s+(?:two|three|four|five|rest)|\d+)\s+of\s+us\b|\bfor\s+the\s+(?:shop|bench|floor|house|back)\b|\bout\b|\b' . self::WEEKDAY . '\b|\bsiempre\b|\bpara\s+todos\b/u';

	/** ... and where they stand for nothing of the kind. */
	const AFTER_FINE = '/\b(?:stands?|stood|stick(?:s|ing)?|stuck|turn(?:s|ed)?|works?|worked|find|found|figured?|leave|left|leaving|sort(?:ed)?|fill(?:ed)?|sold|sen[dt]|print)\s+(?:\p{L}+\s+){0,3}out\b|\bout\s+of\b|\b(?:since|on|last)\s+(?:last\s+)?' . self::WEEKDAY . '\b|\bas\s+usual\b|\bby\s+' . self::WEEKDAY . '\b/u';

	/** Someone gets something, said without a word of pay, a number or a name in it. */
	const CLAIMS = '/\b(?:for|to|with|on|from|between|by)\s+(?:them|each\s+one|one|whom|who)\b|\btheirs\b|\b(?:ellos|ellas|cada\s+un[oa])\b|\bones?\s+who\b'
		. '|\b(?:jobs?|invoices?|estimates?|products?|sales|those|these|that|they|it|which|ones)\s+(?:do\s+|does\s+|will\s+|still\s+|also\s+)*counts?\b(?!\s+(?:as|by)\b)'
		. '|\bdoes\s+one\b|\bone\s+(?:comes?|makes?)\b|\b(?:that|this|it)\s+an?\s+(?:day|week|month|hour|year)\b|\bweekly\s+(?:amounts?|totals?)\s+for\b'
		. '|\b(?:are|is|am|were|was)\s+(?:we|they|it)\s+(?:still\s+|all\s+)*(?:even|square|settled|late\s+with|behind\s+with|short)\b|\b(?:late|behind|even|square|settled|open)\s+with\b|\bwho(?:m)?\s+(?:are|were|do|did)\s+we\b|\beach\s+one\b|\bwho\s+(?:did|does|made|makes)\b|\b(?:for|to|with)\s+the\s+others?\b|' . self::ONE_MAKES . '|' . self::THE_RUN . '|\bwhat\s+(?:went|goes|is\s+going)\s+out\b|\bhow\s+much\s+(?:is\s+it\s+|was\s+it\s+)?for\s+(?:the\s+|all\s+(?:the\s+)?)?(?:\p{L}+\s+)?products?\b|\bcu[a\x{e1}]nto\s+(?:es|era|fue)\s+(?:lo\s+)?(?:por|del?)\b|\b(?:are|is)\s+(?:we|it)\s+good\s+for\b/u';

	/** Words of sales beside ZANA_Staff_Pay's own (SALES, TOPIC, MORE). */
	const SALES_WORDS = 'open closed paid unpaid partly late due overdue remaining accepted declined approved unapproved signed win won lost converted became become returning ordered ordering lose loses losing scheduled booked upcoming cancel cancelled canceled ask asks asked expire expires expired expiring answered unanswered respond responded replied refer refers referred returns returned deliveries aging regular twice once cheap expensive cheapest priciest costliest price priced dated issued sent finish finished complete completed done busy quiet deals contracts installed installs install compró compraron compra compran';

	/** Words of asking, of showing, and those that hold a sentence together. None of them alone says who gets anything. */
	const WORDS = 'the a an and or but of in on at to from for with without within into as than then so if not no yes only just also too very still yet never even already again all any some both other others another same such more most fewer least few many much lot lots enough
		is are was were be been being am do does did doing done have has had having will would can could should may might let lets it its this that these those there here one ones what whats which who whose when where why how hows whether we us our ours you your they them their
		by came actual actuals please thanks thank ok okay hey hi hello well now
		show tell list compare compared comparing comparison explain describe chart graph plot table sort sorted order rank ranked count counted counting total totals altogether overall entire whole complete combined together sum
		number numbers figure figures amount amounts value values average median mean biggest largest smallest highest lowest best worst top bottom high low higher lower big bigger small smaller large larger great good bad better worse strong stronger strongest weak weaker weakest busier slow slower fast faster quick quickly quietly busiest slowest fastest new newest old older oldest latest recent recently last first second next previous current currently past early earlier later ago since until till before after between during over under above below about around roughly near versus vs against up down ahead behind far long short shorter longer
		day days week weeks month months quarter quarters year years time today yesterday weekend weekends daily weekly monthly quarterly yearly annual annually period periods season seasons seasonal seasonality date dates calendar holiday holidays
		look looks looking like going went gone come comes coming happen happens happened happening change changed changes changing grow grew growing growth drop dropped fall fell falling shrink shrinks shrinking shrank slowing slowed rise rose rising increase increased decrease decreased trend trends trending stand stands stood out unusual odd strange normal typical special notable noticeable interesting surprising else ever pattern patterns
		detail details detailed line lines row rows column columns page report overview summary summarize summarise picture dashboard breakdown highlights
		word words sentence sentences bullet bullets brief simple simply plain version english spanish german french
		anything something nothing everything thing things focus full draft write email emails mail message messages note notes letter post bank accountant bookkeeper
		most popular kind kinds type types size sizes color colors colour colours category categories name names called list status source sources area areas place places
		reason reasons because cause causes really actually finally maybe perhaps probably exactly basically simply generally wonder curious question think say saying said mean means understand notice healthy fine happy problem problems issue issues wrong right true correct sure difference differ different include includes included including except excluding
		goal goals target targets forecast expected expect run running start started try retry go repeat round rounded
		el la los las un una unos unas de del en y e o u a al con sin que qué cual cuál cuales cuáles cuanto cuánto cuanta cuánta cuantos cuántos cuantas cuántas como cómo cuando cuándo donde dónde quien quién quienes quiénes por es son era fue fueron ser está esta están estuvo estamos va van vamos fue lo le nos nuestro nuestra nuestros nuestras esto eso este estos estas esos esas hay hubo hicimos hizo tuvimos tenemos
		mes meses año ano años anos semana semanas día dia días hoy ayer pasado pasada anterior trimestre fecha total totales más mas menos mejor mejores peor peores mayor mayores menor menores promedio compara comparar comparado muestra muéstrame muestrame dame dime tabla gráfica grafica resumen lista ciudad ciudades vencida vencidas vencido abierta abiertas abierto abiertos nuevo nueva nuevos nuevas pendiente pendientes pagada pagadas favor gracias ahora también solo sólo sobre entre contra tal mucho muchos muchas poco pocos primer primero segundo desde hasta igual';

	/** @var array|null word => true */
	private static $known = null;

	/**
	 * What a question holds beside an ordinary question about sales.
	 *
	 * @param string   $t      the question: lower case, its products called "product", what customers pay and owe taken out
	 * @param callable $names  fn( string $words ): bool: a town or a lead source of the business (one to three words)
	 * @param array    $more   patterns of what else is known of this question (a colleague who sold, a customer by name)
	 * @return array { left: string[] words not understood, points: bool it has a number, a share or someone in it that nothing explains, when: bool it names a time }
	 */
	public static function read( string $t, callable $names, array $more = array() ): array {
		$t = ' ' . str_replace( array( "\u{2019}", "\u{2018}" ), "'", $t ) . ' ';
		$mon = '(?:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sept?|september|oct(?:ober)?|nov|november|dec|december)';
		$t   = (string) preg_replace( array(   // "in May, 15 a lamp" and "x 15 May" are no days of May
			'/\b(' . $mon . ')\s*[,.;:?!]+\s*(?=\d{1,2}\b(?!\d))/u',
			'/\b(\d{1,2})\s*[,;:?!]+\s*(?=' . $mon . '\b)/u',
			'/((?:\bat|\bx|\btimes|\bper|[*\x{d7}])\s*\d{1,2})\s+(?=' . $mon . '\b)/u',
		), '$1 | ', $t );
		$sold = 1 === preg_match( ZANA_Staff_Pay::SOLD, (string) preg_replace( self::SELLERS, ' ', $t ) );
		foreach ( array_merge( $more, self::SHAPES, array( self::FOR_ME ) ) as $re ) {
			$t = self::without( $re, $t );
		}
		if ( $sold ) {
			$t = (string) preg_replace( self::SELLERS, ' ', $t );
		}
		$t    = (string) preg_replace( array( '/[?!;:"()\[\]\x{bf}\x{a1}\x{2026}]+|[.,](?!\d)/u', "/'(?:s|re|ve|ll|d|m)?\b/u", '/(?<=\p{L})[-\/](?=\p{L})/u' ), array( ' ', '', ' ' ), $t );
		$was  = $t;
		$t    = class_exists( 'ZANA_Ledger_Periods' ) ? ZANA_Ledger_Periods::without( trim( (string) preg_replace( '/\s+/', ' ', $t ) ) ) : $t;
		$t    = (string) preg_replace( array( '/\b' . ZANA_Staff_Pay::PERIOD . '\b/u', '/\b(?:enero|febrero|marzo|abril|mayo|junio|julio|agosto|sep?tiembre|octubre|noviembre|diciembre)\b/u' ), ' ', ' ' . $t . ' ' );
		$when = trim( (string) preg_replace( '/\s+/', ' ', $t ) ) !== trim( (string) preg_replace( '/\s+/', ' ', $was ) ) || 1 === preg_match( '/\b(?:mes|a[n\x{f1}]o|semana|trimestre|hoy|ayer)\b/u', $was );
		$t    = self::digits( $t );
		foreach ( array_merge( self::EXPLAINED, self::SHAPES ) as $re ) {   // the shapes again: a time stood in some of them
			$t = self::without( $re, $t );
		}
		$t      = (string) preg_replace( self::LISTED, ' ', $t );
		$claims = 1 === preg_match( self::CLAIMS, $t ) || 1 === preg_match( self::CLAIMS, (string) preg_replace( self::LISTED, ' ', $was ) ) || ( 1 === preg_match( '/\b(?:they|them|their)\b/u', $t ) && 1 !== preg_match( self::NAMED, $t ) );
		$points = $claims || 1 === preg_match( '/\d|%/', $t ) || 1 === preg_match( self::RATES, $t ) || 1 === preg_match( self::SOMEONE, $t );
		$t      = (string) preg_replace( array( ZANA_Staff_Pay::SALES, ZANA_Staff_Pay::TOPIC, ZANA_Staff_Pay::MORE ), ' ', $t );
		preg_match_all( '/[\p{L}\p{N}%\p{Sc}][\p{L}\p{N}%.,\'-]*|[*\/\x{d7}\x{f7}]/u', $t, $m );
		$words = $m[0];
		$left  = array();
		for ( $i = 0, $n = count( $words ); $i < $n; $i++ ) {
			if ( isset( self::known()[ $words[ $i ] ] ) ) {
				continue;
			}
			for ( $len = min( 3, $n - $i ); $len >= 1; $len-- ) {
				if ( call_user_func( $names, implode( ' ', array_slice( $words, $i, $len ) ) ) ) {
					$i += $len - 1;
					continue 2;
				}
			}
			$left[] = $words[ $i ];
		}
		return array( 'left' => $left, 'points' => $points, 'when' => $when );
	}

	/**
	 * A text without what a shape reads. A word that nobody knows and that only stood in one of the shape's open places stays:
	 * told from one that the shape names by trying a word that means nothing in its place.
	 */
	private static function without( string $re, string $t ): string {
		$x = preg_replace_callback( $re, static function ( $m ) use ( $re, $t ) {
			list( $taken, $at ) = $m[0];
			$back = ' ';
			if ( preg_match_all( "/\\p{L}[\\p{L}'-]*/u", $taken, $w, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $w[0] as list( $word, $off ) ) {
					if ( ! self::knows( $word ) && preg_match( $re, substr( $t, 0, $at + $off ) . 'zqzqz' . substr( $t, $at + $off + strlen( $word ) ), $try, 0, 0 ) && false !== strpos( $try[0], 'zqzqz' ) ) {
						$back .= $word . ' ';
					}
				}
			}
			return $back;
		}, $t, -1, $n, PREG_OFFSET_CAPTURE );
		return is_string( $x ) ? $x : $t;
	}

	/** Does a question (lower case, its products called "product") ask what somebody gets, whatever its words are known for? */
	public static function gets( string $t ): bool {
		foreach ( self::GETS as $re ) {
			if ( preg_match( $re, $t ) ) {
				return true;
			}
		}
		return false;
	}

	/** The words with a slip of the finger set right, where only a word of sales can be meant: "novmber", "slaes". */
	public static function typed_right( string $t ): string {
		static $near = null, $swapped = null;
		$near    = $near ?? explode( ' ', self::NEAR );
		$swapped = $swapped ?? explode( ' ', self::SWAPPED );
		$x = preg_replace_callback( "/(?<![\\p{L}\\p{N}'-])[a-z]{4,14}(?![\\p{L}\\p{N}-])/u", static function ( $m ) use ( $near, $swapped ) {
			$w = $m[0];
			if ( self::knows( $w ) || 1 === preg_match( '/^(?:' . self::MONTH . '|' . self::WEEKDAY . ')$/u', $w ) ) {
				return $w;
			}
			foreach ( strlen( $w ) >= 6 ? $near : array() as $n ) {
				if ( $n[0] === $w[0] && abs( strlen( $n ) - strlen( $w ) ) <= 1 && ( 1 === levenshtein( $n, $w ) || self::swapped( $n, $w ) ) ) {
					return $n;
				}
			}
			foreach ( $swapped as $n ) {
				if ( self::swapped( $n, $w ) ) {
					return $n;
				}
			}
			return $w;
		}, $t );
		return is_string( $x ) ? $x : $t;
	}

	/** Two letters side by side changed places ("invocie"). */
	private static function swapped( string $a, string $b ): bool {
		if ( strlen( $a ) !== strlen( $b ) || $a === $b ) {
			return false;
		}
		$i = strspn( $a ^ $b, "\0" );
		return $i + 1 < strlen( $a ) && $a[ $i ] === $b[ $i + 1 ] && $a[ $i + 1 ] === $b[ $i ] && substr( $a, $i + 2 ) === substr( $b, $i + 2 );
	}

	/** Accents off: "están" and "estan" are one word. */
	private static function fold( string $w ): string {
		return strtr( $w, array( 'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n' ) );
	}

	/** Is this a word of an ordinary question about sales? */
	public static function knows( string $w ): bool {
		static $seen = array();
		if ( ! isset( $seen[ $w ] ) ) {
			$seen       = count( $seen ) < 4000 ? $seen : array();
			$seen[ $w ] = isset( self::known()[ $w ] ) || 1 === preg_match( ZANA_Staff_Pay::SALES, $w ) || 1 === preg_match( ZANA_Staff_Pay::TOPIC, $w ) || 1 === preg_match( ZANA_Staff_Pay::MORE, $w );
		}
		return $seen[ $w ];
	}

	private static function known(): array {
		if ( null === self::$known ) {
			$all         = self::SALES_WORDS . ' ' . self::WORDS;
			self::$known = array_fill_keys( preg_split( '/\s+/', $all . ' ' . self::fold( $all ), -1, PREG_SPLIT_NO_EMPTY ), true );
		}
		return self::$known;
	}

	/** The numbers written in words as digits, "one" left out ("which one"): "twenty", "a dozen", "quince". */
	private static function digits( string $t ): string {
		static $n = array( 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'dozen' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16,
			'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19, 'twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fifty' => 50, 'sixty' => 60, 'seventy' => 70, 'eighty' => 80, 'ninety' => 90, 'hundred' => 100, 'thousand' => 1000, 'fiver' => 5, 'tenner' => 10,
			'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9, 'diez' => 10, 'doce' => 12, 'quince' => 15, 'veinte' => 20, 'treinta' => 30, 'cien' => 100, 'ciento' => 100 );
		$x = preg_replace_callback( '/\b(?:' . implode( '|', array_keys( $n ) ) . ')\b/u', static function ( $m ) use ( $n ) { return (string) $n[ $m[0] ]; }, $t );
		return is_string( $x ) ? $x : $t;
	}
}
