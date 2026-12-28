<?php
/**
 * ZDZ_Plain_Words: what may be told to an outside Ai service that keeps what it is asked, or passes it on.
 *
 * THE RULE. Nothing personal about anyone goes to such a service; what was bought, how many, and how large may. "Anyone" is
 * everybody: customers, their tenants and neighbors, and the people who work here.
 *
 * It does not look for people; it says which words are known to be harmless, and holds every other one. So a name nobody
 * here has heard of, or one with a slip of the finger in it, is held like any other. Harmless are
 *   - everyday words, units, and the words of things, materials, colors, sizes, and work (data/plain-words.php);
 *   - the business's own: its catalog, its product words, the towns it works in, and what it adds itself (ZDZ_Outside_Ai);
 *   - sizes, counts, models, and dates.
 * E-mails, links, phones, streets, sums, long numbers, and access codes are known by their shape and are held.
 *
 * An everyday word can be a name too ("Long", "Price", "Will"). In the words of an invoice it says nothing of what was
 * bought, so it is held wherever it stands. A word for a thing that is a surname as well ("White", "Wood", "Glass") is held
 * only where it stands as one ("for Wood", "Mr. Glass", "White residence"). Running text is read by ZDZ_Plain_Letter, where
 * the words around an everyday word decide.
 *
 *   clean( $text, $who )     a customer's words with every person taken out. One way: a question that needs no name.
 *                            clean_all() reads many at once and lets the words of the search they are read for stand in them.
 *   asked( $text )           what somebody typed to search for: names go, a product nobody told us of stays. '' when only
 *                            names are in it: then there is nothing to ask.
 *   town( $city )            the town alone, when it is one the business works in.
 *   name_kind(), domain(), work()  what a customer's record says of a home or a business, never the words themselves.
 *   where_or_who( $line )    an invoice's line that tells where or who, and not what.
 *   look( $text, $put )      the last look at words the business wrote or that were cleaned already: only what is known as
 *                            somebody's, and what has the shape of a private detail.
 *   drop_marks( $answer )    "[private]" taken out of words that are kept or shown.
 *
 * CLOSED WHEN IT CANNOT LOOK. Without the site's coder and its list of names ready() is false; then nothing may be sent.
 *
 * WHAT IT CANNOT SEE: a word for a thing that is somebody's name where nothing around it says so ("2 lamps - White"), unless
 * it is the name on the record itself; a number written out in words; and what a picture shows.
 *
 * ANOTHER COUNTRY OR LANGUAGE. Phones and streets are read by the business's country (ZDZ_Contact_Text). The word lists are
 * English, with everyday Spanish. In another language most words are in no list, so more is held and an answer says less;
 * nothing breaks, and the words of that language can be added (ZDZ_Outside_Ai).
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ZDZ_Private' ) ) {
	require_once __DIR__ . '/class-zdz-private.php';
}
require_once __DIR__ . '/class-zdz-contact-text.php';
require_once __DIR__ . '/class-zdz-outside-ai.php';

class ZDZ_Plain_Words {

	/** What a private detail becomes where nothing has to come back. */
	const GONE = '[private]';

	const CONTRACTIONS = 'aint arent cant couldnt didnt doesnt dont hadnt hasnt havent heres hes id ill im isnt its ive lets mustnt neednt oclock shes shouldnt thats theres theyd theyll theyre theyve wasnt wed werent weve whats wheres whos wont wouldnt yall youd youll youre youve';

	/** Words that are nobody's when they stand together. */
	const TOGETHER = array( 'whom it may concern', 'left hand', 'right hand', 'self closing', 'forest green', 'french door', 'french doors', 'wood frame', 'wood frames', 'glass door', 'glass doors', 'love seat', 'love seats', 'king size', 'queen size', 'king bed', 'queen bed', 'dog bed', 'gas line', 'oil change', 'brake pads', 'spark plugs', 'french drain', 'french drains', 'hair cut', 'blood test', 'apple pie', 'bell peppers', 'olive oil', 'merry christmas', 'happy new year' );

	/** Endings of a regular form, and what the word may have had there: "reopened", "tidiest", "stopping" (stop + p + ing). */
	const ENDINGS = array(
		'ies' => array( 'y' ), 'es' => array( '', 'e' ), 's' => array( '' ), 'ied' => array( 'y' ), 'ed' => array( '', 'e' ),
		'ing' => array( '', 'e' ), 'ings' => array( '', 'e' ), 'ily' => array( 'y' ), 'ly' => array( '', 'le' ),
		'iest' => array( 'y' ), 'est' => array( '', 'e' ), 'iness' => array( 'y' ), 'ness' => array( '' ),
		'ments' => array( '', 'e' ), 'ment' => array( '', 'e' ), 'fully' => array( '' ), 'ful' => array( '' ), 'less' => array( '' ),
		'ably' => array( '', 'e' ), 'able' => array( '', 'e' ), 'ations' => array( 'e', '' ), 'ation' => array( 'e', '' ),
	);

	/** Little words, and the ones around a name: never a name themselves, though somebody is called Best. */
	const NEVER = 'a all am an and app are as at bcc be best but by cc cell company customer daily date day dear email everyone family for from good great happy he hello her here hey hi his home homeowner household i in is it its job mail mobile more my name not of office on or our owner phone please re regards she sincerely so team thank thanks that the their there these they this to total us very was we were what when who with yes you your yours warmly cheers love fwd fw subject sent el la los las de del gracias iphone ipad android gmail yahoo outlook mailto mrs mr ms dr again much lot';

	/** Of those, the ones that are common surnames all the same: "Mr. Best", "the Day residence". */
	const SURNAMES_TOO = 'best day good love';

	/** Before a name, and after one. */
	const TITLES      = 'mr mrs ms miss mx dr prof rev sgt capt pastor rabbi aunt auntie uncle grandma grandpa senor senora signor signora frau madame monsieur';
	const PERSON_NEXT = 'job jobs house home residence res property family place condo estate household project rental';
	const HOUSEHOLD   = 'residence res family household';
	/** In an invoice's words these lead to a name: "for Long", "per King"; and after these stands nobody but a person: "tenant: Long". */
	const LEADS_TO    = 'for per by w o with attn attention see call called ask tell told from to at contact tenant tenants owner owners customer client homeowner installer installers tech techs technician salesperson salesman rep name spouse wife husband son daughter neighbor neighbors neighbour neighbours realtor manager pm friend referred referral';
	const PERSON_IS   = 'attn attention call called text texted email emailed ask tell told contact tenant tenants owner owners homeowner homeowners installer technician salesperson salesman rep spouse wife husband son daughter neighbor neighbors neighbour neighbours realtor manager pm';
	/** Which residence, not whose: "main residence", "single family". */
	const WHICH       = 'main guest second first other same new old single multi whole entire primary private rental vacation beach the this that their our your my his her a each both two former senior large small';
	/** A firm that has a person's name before these: "Long Construction". */
	const FIRM_NEXT   = 'construction builders building contracting contractors contractor plumbing electric electrical roofing painting landscaping landscape remodeling restoration maintenance realty realtors properties management homes rentals investments enterprises group company co corp inc llc ltd gmbh brothers bros sons associates design designs interiors church school academy dental law ranch farms winery apartments hoa trust bakery';
	/** ...and a job has, at the head of a line: "Brown remeasure". The words the business's own visits go by come on top. */
	const WORK_NEXT   = 'job estimate quote order measure remeasure install installation repair repairs service appointment appt visit project warranty invoice';
	/** Words for things that are surnames as well, though in no list, because they mean the thing nearly always. */
	const THINGS_TOO  = 'back block bolt bush cam court cover eaves frame gates glass guest high hook hooks house key keys kit kitchen large light lock main moss mount plant pool post reed roll root seal seals shade sides sills small spring storm sun wall walls';

	/** What a number beside it counts or measures. The business's own things, in the plural, come on top. */
	const COUNTED  = 'degree degrees deg men man guys people techs installers hours hour hrs days mile miles trips visits inch inches in ft feet foot mm cm sq sqft sf lf lineal linear square percent pc pcs piece pieces set sets ea each lb lbs lbf gauge series grade appliances bag bags basins beds box boxes brackets breakers bulbs carpets cartridges chair chairs clips coats corners door doors drains faucets filters fixtures frame frames handles heaters holes hooks hoses hydrants knobs lamp lamps latches mowers openings outlets panel panels pipes planks planters plants pots rolls rooms rugs shade shades sheets shelf shelves shrubs shutter shutters sinks springs sprinklers switches table tables tabs tiles toilets trees valves window windows wires';
	/** Of these the ones that are things: a line with one of them says what was bought. */
	const THINGS   = 'carpets chair chairs door doors faucets filters fixtures frame frames heaters lamp lamps mowers outlets panel panels pipes rugs shade shades shelf shelves shutter shutters sinks switches table tables tiles toilets valves window windows';
	/** Words whose numbers are models or grades. The business's own (catalog.yml vocabulary.model_words) come on top. */
	const MODELS   = 'series model style grade type size';
	/** Beside these a number is a sum or an account's, however small: "Deposit 45", "unit 12". */
	const MONEY    = 'paid pay pays deposit deposits balance due owes owed owe quoted price priced total subtotal refund refunded cash credit credited discount tip cost costs charge charges charged fee fees labor labour parts gas less minus check ck chk invoice inv acct account card pin ssn license lic code codes po apt unit ste suite space spc lot bldg phone tel cell fax ext zip';
	const WHERE_IN = 'apt unit ste suite space spc lot bldg box pin code';
	/** What letters and figures in one word are after these: "lockbox AB12", "code is zz99", "acct ABC123". */
	const CODE_AFTER  = 'code codes pin lockbox lb combo combination keypad alarm entry gate garage password pw pwd pass passcode passcodes wifi login permit policy claim license lic key confirmation conf acct account invoice inv check ck chk po order card visa ending';
	/** ...and in a line with one of these letters and figures in one word are a code wherever they stand: "use AB44 at the gate". */
	const CODE_NEAR   = 'gate lockbox lock box alarm keypad code combo combination password passcode wifi';
	/** After these even a plain word is a code: "password: mustard". */
	const SECRET_IS   = 'password pw pwd passcode passwort contrasena combo combination pin wifi login';
	/** What is done with one of these, or belongs to it: "password reset". */
	const OF_A_LOGIN  = 'reset resets change changed changes protected protection recovery recovered setup help needed required manager page screen form box issue issues problem error work works working';
	/** A size, a count with its unit, an hour, "2nd", "x4": what may stand in one word with a number. */
	const SIZED = '/^(?:\d{1,3}(?:x\d{1,3})+|x\d{1,3}|\d{1,2}(?:st|nd|rd|th)|\d{1,4}(?:in|inch|inches|ft|feet|mm|cm|m|kg|g|sf|lf|sq|sqft|lb|lbs|oz|ga|pcs?|pks?|pr|ea|hrs?|mins?|am|pm|w|h|d|wide|tall|high|deep|yrs?)|m\d{4}|\p{L}\d|\d[a-jl-z]|\d{0,3}[¼½¾⅛⅜⅝⅞⅓⅔])$/iu';

	/** A line of an invoice that begins as one about where or who, not what ("Tenant: …", "Address - …"). */
	const ABOUT = '/^(?:(?:property|job|service|install(?:ation)?|project|customer|billing|delivery)\s+)?(?:location|address|site)\b|^(?:appt|appointment|reference\s+info|tenants?|owners?|homeowners?|contact|notes?|attn|c\/o|phone|cell|gate|lock ?box)\b/iu';

	/**
	 * A street without its house number says little; with it, it is somebody's. No capitals needed, since invoices are typed
	 * in all sorts of ways, so what is counted may not stand between the two ("3 table lamps one way"). Before a word that
	 * is a street's and nothing else's ("rd", "blvd", "St" with a capital) more may.
	 */
	const NOT_A_STREET  = '(?!(?:x|by|inch(?:es)?|in|ft|feet|sq|mm|cm|panels?|doors?|windows?|sliding|frames?|lamps|tables|shelves|pipes|tiles|rugs|faucets|toilets|filters|hoses|mowers|tires|mattresses|pcs?|sets?|new|old|way|half|single|double|two|one|multi|point|square|white|black|bronze|series|percent|hrs?|hours?|miles?|down|back|front|days?|weeks?|years?|months?|minutes?|times?|or|and|of|the|a|to|were|was|is|for|with|from|more|people|men|guys)\b)';
	const NOT_BEFORE_RD = '(?!(?:x|by|inch(?:es)?|in|ft|feet|sq|mm|cm|panels?|doors?|windows|sliding|frames?|lamps|tables|shelves|pipes|tiles|rugs|faucets|toilets|filters|hoses|mowers|tires|mattresses|pcs?|sets?|percent|hrs?|hours?|miles?|days?|weeks?|years?|months?|minutes?|times?|or|and|at|on|for|with|from|to|were|was|is|more|people|men|guys)\b)';
	/** After "address" a number and what follows it are the house and its street, whatever the words mean. */
	const HOUSE         = '/(\baddress\b[ \t:#.\-–—]*)\d{1,6}[a-h]?[ \t]+\p{L}[^\n,;(]{0,60}/iu';
	const STREET_NO     = '(?<![\d.$_])(?<!\d[:\-\/])(?<!' . ZDZ_Contact_Text::LETTER . ')\d{1,6}(?:\s?-\s?[a-h]\b|[a-h]\b)?(?:[ \t]+1\/2)?,?[ \t]+(?:(?:[nsew]|north|south|east|west)\.?[ \t]+)?';
	const STREET_UNIT   = '\.?(?:,?[ \t]*(?:#|\b(?:apt|unit|ste|suite|spc|bldg|lot)\b\.?)[ \t]*[\w\-]+)?';
	/** Words for things that streets are called after as well. */
	const IN_STREETS    = 'atlantic|bay|beech|birch|birchwood|bluff|brook|cedar|center|cherry|church|copper|creek|desert|eagle|elm|fern|forest|garden|grove|harbor|hickory|hill|hollow|ivy|lake|laurel|leaf|magnolia|main|maple|market|meadow|mesa|mill|oak|orchard|pacific|palm|park|pine|prairie|redwood|ridge|river|rose|sand|sierra|silver|spring|springs|spruce|stone|summit|sycamore|terrace|view|vista|walnut|willow';

	/** Words in the names of places and firms, for "is this a home or a business?". */
	const FIRMS = 'academy accounting accounts admin aerospace agency alarm animal antiques apartment apartments apparel aquatics architects architecture assembly assisted assn associates association attorneys authority auto aviation bakery bank baptist bar barber bike bikes billing bistro blinds board boat boats books bookstore boutique brewery brewing builder builders building bureau cafe camp camps capital care carwash catering catholic cemetery chapel charities charter childcare chiropractic church city cleaners cleaning clinic club co coffee college committee commons communities community company condominiums condos construction consultants consulting contracting contractor contractors corp corporation council counseling county cycles dance daycare dealership dental dentistry department dept dermatology design designs desk developers development district doors electric electrical electronics elementary engineering enterprises episcopal equestrian estates eyecare fabrication facilities farm farms federal fellowship financial fire fitness flooring florist foods foundation funeral furniture gallery games glass gmbh golf greens grill grooming group guild gym handyman harbor hardware health healthcare hearing high hoa holdings homes hospice hospital hostel hotel humane hvac imaging inc industries inn insurance investments janitorial jewelry kennel kindergarten kitchen lab labs landing landscaping laundry law league leasing legal library living llc local locksmith lodge lofts logistics lounge ltd lumber lutheran machine maintenance management manufacturing marina marine market marketing massage media medical memorial metals methodist ministries ministry mission montessori mortuary motel motors movers moving museum nails nonprofit nursery office operations optometry orthodontics orthopedic outreach painting parish park partners payable pediatrics pest pets pharmacy pizza plaza plumbing police pool pools presbyterian preschool printing properties property psychiatry psychology pub ranch realtors realty receivable reception records recovery rehab remodel rental rentals rescue residences resort resorts restaurant restoration retreat ridge roofing rv sailing salon school security senior seniors service services shelter sheriff shop shores shutters soccer society software solutions spa sports stables state station steel storage store studio studios suites supplies supply surgery surgical swim synagogue systems tailor tax tech technologies technology temple tennis terrace theater theatre therapy tires tours tower towers towing town townhomes township toys trades transport travel trust union university urgent vacation ventures vet veterinary villa village villas vineyard vineyards vision warehouse wellness windows winery yacht yoga';
	/** Mailboxes that are an office's, and nobody's. */
	const MAILBOXES = 'info office frontdesk front desk reception accounting accounts accountspayable ap ar billing payables invoices admin administration administrator manager management gm pm sales support contact service services help hello leasing rentals maintenance facilities operations ops hr team staff orders purchasing mail email webmaster board president secretary treasurer hoa owner owners parish church school principal pastor events booking bookings reservations concierge';
	/** Mail services everybody uses: such an address says nothing of a business. */
	const MAIL = 'gmail.com googlemail.com yahoo.com ymail.com rocketmail.com hotmail.com outlook.com live.com msn.com aol.com icloud.com me.com mac.com comcast.net cox.net att.net sbcglobal.net verizon.net earthlink.net charter.net bellsouth.net protonmail.com proton.me pm.me gmx.com gmx.de gmx.net web.de t-online.de orange.fr wanadoo.fr free.fr laposte.net libero.it btinternet.com sky.com bigpond.com shaw.ca rogers.com mail.com juno.com hey.com fastmail.com fastmail.fm zoho.com tutanota.com qq.com 163.com naver.com';

	/** @var array this request's words, names, and answers (shared with ZDZ_Plain_Letter) */
	protected static $memo = array();

	/* ================================================================== may anything be asked? */

	/** Is everything here to look with: the site's coder, its reader of access codes, and a list of names that could be read? */
	public static function ready(): bool {
		if ( ! class_exists( 'ZDZ_Private' ) || ! class_exists( 'ZDZ_Sealed' ) ) {
			return false;
		}
		try {
			return empty( self::index()['unread'] );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/**
	 * Does the site know its customers by name? A question about customers themselves waits until it does: a list that was
	 * never filled cannot tell a name on somebody else's invoice.
	 */
	public static function knows_people(): bool {
		return self::ready() && ( ! empty( self::index()['ledger'] ) || ! empty( self::index()['other'] ) );
	}

	/* ================================================================== the words of an invoice or a record */

	/**
	 * @param string $text Words from an invoice or a customer's record.
	 * @param array  $who  The person they belong to, when there is one: first_name, last_name, organization.
	 * @return string The same words with no person in them.
	 */
	public static function clean( $text, array $who = array() ): string {
		return self::clean_all( array( $text ), $who )[0];
	}

	/**
	 * Many texts of one person at once, keys kept.
	 *
	 * @param string $asked The search they are read for, as asked() gave it: its words may stand in them too, or a product
	 *                      nobody told us of would be asked for and hidden in the same question.
	 */
	public static function clean_all( array $texts, array $who = array(), string $asked = '' ): array {
		$ready = self::ready();
		$may   = $ready ? self::mentioned( $asked ) : array();
		foreach ( $texts as $k => $t ) {
			$t           = trim( self::plain_text( $t ) );
			$texts[ $k ] = '' === $t ? '' : ( $ready ? self::one( $t, $who, $may ) : self::GONE ); // never the words themselves
		}
		return $texts;
	}

	/**
	 * Words somebody here typed to search for ("oak tables, lamps"): only what is known as a name goes. '' when nothing else
	 * is in them: then there is nothing to ask.
	 */
	public static function asked( $text ): string {
		$t = trim( self::plain_text( $text ) );
		if ( '' === $t || ! self::ready() ) {
			return '';
		}
		$t    = self::one( $t, array(), array(), true );
		$left = array_filter( self::tokens( str_replace( self::GONE, ' ', $t ) )['key'], static function ( $k ) {
			return ! isset( self::set( 'NEVER' )[ $k ] ) && ! isset( self::set( 'TITLES' )[ $k ] ); // "Mr. [private]" asks for nothing; a number may
		} );
		return $left ? $t : '';
	}

	/** Is somebody of $who called like a word of this search ("lamps", and Casey Lamp)? On their own invoice that word is held, and says nothing. */
	public static function is_called( string $asked, array $who ): bool {
		return (bool) array_intersect_key( self::own_keys( $who ) + self::own_keys( array( 'last_name' => $who['organization'] ?? '' ) ), self::mentioned( $asked ) );
	}

	/** The town of a record ("Springfield, IL 62701" is "Springfield"); '' for one the business does not work in, or for anything else typed there. */
	public static function town( $city ): string {
		$city = trim( self::plain_text( $city ) );
		$city = (string) preg_replace( array( '/^\d{4,6}[ \t]+/u', '/[\s,]+(?:\p{Lu}{2,3}\b\.?[\s,]*)?(?:\d{4,6}(?:-\d{3,4})?)?[\s,]*(?:USA)?\s*$/u' ), '', $city . ' ' );
		$k    = self::ready() ? ZDZ_Private::norm( $city ) : '';
		return '' === $k ? '' : (string) ( ZDZ_Outside_Ai::towns()[ $k ] ?? '' ); // the list's spelling, never what was typed
	}

	/** A line of an invoice that begins as one about where or who, and names no thing either: no part of a question about what was bought. */
	public static function where_or_who( $line ): bool {
		$line = trim( (string) $line );
		return 1 === preg_match( self::ABOUT, $line ) && ! self::names_a_thing( $line );
	}

	/** Does this line name something the business sells, or a thing anybody would count? */
	private static function names_a_thing( string $line ): bool {
		$own = ZDZ_Outside_Ai::trade();
		foreach ( self::tokens( self::plain_text( $line ) )['key'] as $k ) {
			if ( '' !== $k && ( isset( self::set( 'THINGS' )[ $k ] ) || ( isset( $own[ $k ] ) && strlen( $k ) > 2 && ! isset( self::set( 'NEVER' )[ $k ] ) && ! isset( self::listed( 'words' )[ $k ] ) && ! self::nameish( $k ) && ! preg_match( '/^(?:' . self::IN_STREETS . ')s?$/', $k ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The marks out of an answer that is kept or shown ("Two garden lamps for [private]" -> "Two garden lamps").
	 */
	public static function drop_marks( $answer ): string {
		$mark   = '\[(?:private|[a-z][a-z ]* code sealed)\](?:[\'’]s)?';
		$answer = trim( self::utf8( $answer ) );
		if ( ! preg_match( '/' . $mark . '/iu', $answer ) ) {
			return $answer;
		}
		$s = (string) preg_replace( '/(?:\b(?:for|at|with|by|from|to|of|and|per)\s+(?:the\s+)?)*(?:' . $mark . ')(?:\s+(?:residence|house|home|job)\b)?/iu', ' ', $answer );
		$s = (string) preg_replace( array( '/["\'“‘]\s*["\'”’]/u', '/\(\s*\)/u', '/[ \t]{2,}/u', '/\(\s+/u', '/[ \t]+([,.;:)])/u', '/(?:[,;]\s*)+([,;.])/u' ), array( ' ', ' ', ' ', '(', '$1', '$1' ), $s );
		return trim( (string) preg_replace( array( '/(?:\s*[,;:\-–])+\s*$/u', '/^(?:\s*[,;:.\-–])+\s*/u' ), '', trim( $s ) ) );
	}

	/* ================================================================== the last look */

	/**
	 * Words that are about to leave, looked at once more: a word the site knows as somebody's, a whole name made of everyday
	 * words, and what has the shape of a private detail, each given to $put( kind, words ). Words nobody knows stay: what a
	 * customer or a colleague wrote was read by clean() or ZDZ_Plain_Letter before.
	 *
	 * @param string   $text What is about to be sent; codes and marks in it stay as they are.
	 * @param callable $put  Gets NAME, EMAIL, LINK, PHONE, ADDRESS (with $sums also AMOUNT and NUMBER) and the words, and gives what stands there instead.
	 * @param bool     $sums Hold sums of money and long numbers too.
	 * @return string|null null when there is nothing to look with: then nothing may be sent.
	 */
	public static function look( $text, callable $put, bool $sums = false ): ?string {
		$text = self::plain_text( $text );
		if ( ! self::ready() ) {
			return null;
		}
		$text  = self::marks( self::cut_codes( $text ), $put, false, $sums );
		$t     = self::tokens( $text );
		$known = self::known_names();
		$place = self::placed( $t );
		foreach ( $t['key'] as $i => $k ) {
			if ( ! isset( $place[ $i ] ) && ( ( 'word' === $t['kind'][ $i ] && ! $t['is'][ $i ] && isset( $known[ $k ] ) && ( $t['cap'][ $i ] || ! isset( self::dictionary()[ $k ] ) ) ) || self::whole_name( $t, $i, true ) ) ) {
				$t['hold'][ $i ] = 'NAME';
			}
		}
		if ( array_filter( $t['hold'] ) ) {
			self::beside( $t, $place ); // the rest of a name that was found
		}
		return self::joined( $t, $put );
	}

	/** The last look with "[private]" for what it finds, and how many details that were ($caught): somebody forgot them. */
	public static function last_look( $text, &$caught = 0 ): ?string {
		$caught = 0;
		$had    = substr_count( (string) $text, ' code sealed]' );
		$out    = self::look( $text, static function () use ( &$caught ) {
			$caught++;
			return self::GONE;
		} );
		$caught += null === $out ? 0 : max( 0, substr_count( $out, ' code sealed]' ) - $had );
		return $out;
	}

	/** Access codes out of a text, whose own codes and handles stay whole. */
	protected static function cut_codes( string $text ): string {
		$parts = preg_split( '/(⟦[ce]:[A-Za-z0-9_\-]*⟧)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( false === $parts ? array( self::GONE ) : $parts as $i => $p ) {
			$parts[ $i ] = 0 === $i % 2 && '' !== $p ? ZDZ_Sealed::cut( $p, null ) : $p;
		}
		return implode( '', $parts );
	}

	/* ================================================================== one text */

	/**
	 * An invoice's words. What was bought is said in the words for things ($may: and in those of the search it is read for);
	 * an everyday word that is a name too says nothing of it, so it is held wherever it stands ("Will", "Price", "Long").
	 *
	 * @param bool $search These are the words of a search: one that is nobody's name stays, though no list knows it.
	 */
	private static function one( string $text, array $who, array $may = array(), bool $search = false ): string {
		$put   = static function () { return self::GONE; };
		$text  = (string) preg_replace( self::HOUSE, '$1' . self::GONE, $text ); // "Address - 47 Grand"
		$text  = self::marks( self::cut_short( ZDZ_Sealed::cut( ZDZ_Private::defuse( $text ), null ) ), $put );
		$t     = self::tokens( $text );
		$own   = self::own_keys( $who );
		$firm  = self::own_keys( array( 'last_name' => (string) preg_replace( '/[\s,.]+(?:llc|inc|corp|co|ltd|gmbh|company|corporation)\b\.?\s*$/iu', '', self::plain_text( $who['organization'] ?? '' ) ) ), false );
		$place = self::placed( $t );
		$ware  = self::goods() + $may;
		if ( ! $search ) {
			self::figures( $t, $may );
		}
		foreach ( $t['key'] as $i => $k ) {
			if ( 'word' !== $t['kind'][ $i ] || isset( $place[ $i ] ) ) {
				continue;
			}
			if ( $search ? self::searched_person( $t, $i ) : ( self::person( $t, $i, $own, $ware, $may ) || self::a_secret( $t, $i ) ) ) {
				$t['hold'][ $i ] = 'NAME';
			}
		}
		foreach ( $t['key'] as $i => $k ) {
			if ( self::whole_name( $t, $i, false ) || ( count( $firm ) > 1 && self::together( $t, $i, $firm, count( $firm ) ) ) ) {
				$t['hold'][ $i ] = 'NAME';
			}
		}
		self::beside( $t, $place, true );
		self::house_numbers( $t );
		// one mark for several side by side
		return (string) preg_replace( '/\[private\](?:(?:[\'’]s)?(?:[ \t]*(?:[,&\/+.\-]|\band\b|\bor\b)[ \t]*|[ \t]+)\[private\])+/u', self::GONE, self::joined( $t, $put ) );
	}

	/** Is this word of a search somebody's name: after a title, or in a list of names and in no list of words? "Alma lamps" is a make, where the business says so. */
	private static function searched_person( array $t, int $i ): bool {
		$k = $t['key'][ $i ];
		if ( in_array( $t['key'][ $i - 1 ] ?? '', array( 'mr', 'mrs', 'ms', 'miss', 'mx' ), true ) && preg_match( '/^\.?[ \t]+$/', $t['gap'][ $i ] ) ) {
			return true;
		}
		return ! $t['is'][ $i ] && ! self::a_make( $t, $i ) && ( isset( self::known_names()[ $k ] ) || self::census( $k ) );
	}

	/** One of the business's makes that are people's names as well, right before a word for a thing. */
	private static function a_make( array $t, int $i ): bool {
		$makes = ZDZ_Outside_Ai::makes();
		if ( ! isset( $makes[ $t['key'][ $i ] ] ) ) {
			return false;
		}
		$j = $i + 1;
		while ( isset( $makes[ $t['key'][ $j ] ?? '' ] ) ) { // to the end of the make's name
			$j++;
		}
		return isset( self::goods()[ $t['key'][ $j ] ?? '' ] ) && 1 === preg_match( '/^[ \t]+$/', $t['gap'][ $j ] );
	}

	/** The words of a search, with and without an s, for the lines that are read for it. */
	protected static function mentioned( string $asked ): array {
		$t   = self::tokens( str_replace( self::GONE, ' ', self::plain_text( $asked ) ) );
		$out = array();
		foreach ( $t['key'] as $i => $k ) {
			$word = 'word' === $t['kind'][ $i ];
			$k    = $word ? $k : strtolower( $t['text'][ $i ] );
			if ( '' === $k || isset( self::set( 'NEVER' )[ $k ] ) || ( $word && strlen( $k ) < 2 ) ) {
				continue;
			}
			$out[ $k ] = true;
			if ( $word && strlen( $k ) > 3 ) {
				$out[ $k . 's' ] = true;
				$out[ (string) preg_replace( '/(?<=[xsh])es$|(?<!s)s$/', '', $k ) ] = true;
			}
		}
		return $out;
	}

	/** Is this word of an invoice somebody's? $own: the words of the person the invoice is for; $ware: the words that say what was bought, $may of them from the search. */
	private static function person( array $t, int $i, array $own, array $ware, array $may ): bool {
		$k    = $t['key'][ $i ];
		$prev = $t['key'][ $i - 1 ] ?? '';
		if ( isset( self::set( 'NEVER' )[ $k ] ) && ! isset( self::set( 'SURNAMES_TOO' )[ $k ] ) ) {
			return $t['cap'][ $i ] && $t['caps'] && in_array( $prev, array( 'mr', 'mrs', 'ms', 'miss' ), true ) && preg_match( '/^\.?[ \t]+$/', $t['gap'][ $i ] ) && ! in_array( $k, array( 'and', 'or' ), true ); // "Mr. So"
		}
		$mine = isset( $own[ $k ] ) || ( strlen( $k ) > 3 && ( isset( $own[ (string) preg_replace( '/s$/', '', $k ) ] ) || isset( $own[ (string) preg_replace( '/es$/', '', $k ) ] ) ) );
		if ( self::called_so( $t, $i, $ware, $mine ) || ( preg_match( '/^\p{Lu}{2}$/u', $t['text'][ $i ] ) && $t['caps'] && in_array( $prev, array( 'per', 'by' ), true ) && ! isset( self::counted()[ $k ] ) ) ) {
			return true; // "per JR", never "per SF"
		}
		if ( self::measured( $t, $i ) ) {
			return false;
		}
		if ( ! $t['is'][ $i ] && ! isset( $ware[ $k ] ) ) { // no word of the lists: somebody's, unless its small letters or a slip of the finger say otherwise
			return $mine || self::census( $k ) || isset( self::known_names()[ $k ] ) || ! ( self::small_word( $t, $i ) || self::slip( $k, $ware ) );
		}
		if ( ! isset( $ware[ $k ] ) ) {
			if ( ! $mine && in_array( $k, array( 'long', 'short' ), true ) && in_array( $prev, array( 'inch', 'inches', 'in', 'ft', 'feet', 'foot', 'cm', 'mm' ), true ) ) {
				return false; // "96 inch long"
			}
			return $mine || self::nameish( $k ) || self::also( $k ) || isset( self::set( 'SURNAMES_TOO' )[ $k ] );
		}
		return ( $mine || self::name( $k ) || isset( self::set( 'THINGS_TOO' )[ $k ] ) ) && self::stands( $t, $i, $mine, $ware );
	}

	/** "20 miles": what a number right before it counts, in small letters. */
	protected static function measured( array $t, int $i ): bool {
		return 'number' === ( $t['kind'][ $i - 1 ] ?? '' ) && ! $t['cap'][ $i ] && isset( self::counted()[ $t['key'][ $i ] ] ) && 1 === preg_match( '/^[ \t]+$/', $t['gap'][ $i ] );
	}

	/** A word only the dictionary knows, in small letters in a text that uses capitals, where nothing leads to a person: "mulch", never "for thistle". */
	protected static function small_word( array $t, int $i ): bool {
		$prev = $t['key'][ $i - 1 ] ?? '';
		$next = $t['key'][ $i + 1 ] ?? '';
		return isset( self::dictionary()[ $t['key'][ $i ] ] ) && ! $t['cap'][ $i ] && $t['caps']
			&& ! isset( self::set( 'LEADS_TO' )[ $prev ] ) && ! isset( self::set( 'TITLES' )[ $prev ] ) && ! isset( self::set( 'PERSON_NEXT' )[ $next ] )
			&& ! preg_match( '/^[\'’]s$/iu', $t['tail'][ $i ] );
	}

	/** Where only a person can stand: "Mrs. Gates", "the Small residence", "tenant Glass", "Long Construction". */
	private static function called_so( array $t, int $i, array $ware, bool $mine ): bool {
		$k      = $t['key'][ $i ];
		$prev   = $t['key'][ $i - 1 ] ?? '';
		$next   = $t['key'][ $i + 1 ] ?? '';
		$before = $t['gap'][ $i ];
		$after  = $t['gap'][ $i + 1 ];
		$known  = $mine || self::nameish( $k ) || self::also( $k ) || isset( self::set( 'THINGS_TOO' )[ $k ] ) || ! ( $t['is'][ $i ] || isset( $ware[ $k ] ) ); // a name in some list, or no word at all
		$typed  = $t['cap'][ $i ] || ! $t['caps'];
		if ( isset( self::set( 'TITLES' )[ $k ] ) ) {
			return false;
		}
		if ( isset( self::set( 'TITLES' )[ $prev ] ) && preg_match( '/^\.?[ \t]+$/', $before ) && ( in_array( $prev, array( 'mr', 'mrs', 'miss', 'mx', 'prof' ), true ) || ( $known && ! isset( $ware[ $k ] ) ) || ( $known && '.' === $before[0] ) ) ) {
			return true;
		}
		if ( isset( self::set( 'HOUSEHOLD' )[ $next ] ) && preg_match( '/^[ \t_]+$/', $after ) && ! isset( self::set( 'WHICH' )[ $k ] ) ) {
			return true;
		}
		if ( isset( self::set( 'WHICH' )[ $k ] ) && isset( self::set( 'HOUSEHOLD' )[ $next ] ) && $t['cap'][ $i ] && $known && isset( self::set( 'THINGS_TOO' )[ $k ] ) ) {
			return true; // "the Small residence", never "a small residence"
		}
		$firm = isset( self::set( 'FIRM_NEXT' )[ $next ] ) && preg_match( '/^[ \t]+$/', $after );
		if ( $known && $typed && ( $firm || ( in_array( $next, array( 'son', 'sons', 'brothers', 'associates' ), true ) && preg_match( '/^[ \t]*&[ \t]*$/', $after ) ) ) ) {
			return true;
		}
		if ( $known && $typed && 1 === strlen( $prev ) && ! $t['hold'][ $i - 1 ] && preg_match( '/^\.[ \t]*$|^[ \t]$/', $before ) && ( '.' === $before[0] || ! in_array( $prev, array( 'x', 'o', 'w', 'a', 'h', 'd' ), true ) ) && self::name( $k ) ) {
			return true; // "D. Brown"
		}
		$to = 'the' === $prev && preg_match( '/^[ \t]+$/', $before ) ? $t['key'][ $i - 2 ] ?? '' : $prev;
		return ( $known || ( $t['cap'][ $i ] && $t['caps'] && ! isset( $ware[ $k ] ) ) ) && isset( self::set( 'PERSON_IS' )[ $to ] ) && preg_match( '/^[ \t:,.#(\/\-–—]*$/u', $before ) && ( $typed || ! $t['is'][ $i ] );
	}

	/** A word for a thing that is a name as well ("White", "Wood", "Gates"), where the words around it say that it is one here. */
	private static function stands( array $t, int $i, bool $mine, array $ware ): bool {
		$k      = $t['key'][ $i ];
		$before = $t['gap'][ $i ];
		$after  = $t['gap'][ $i + 1 ];
		$prev   = $t['key'][ $i - 1 ] ?? '';
		$next   = $t['key'][ $i + 1 ] ?? '';
		$first  = 0 === $i || false !== strpos( $before, "\n" );
		$end    = ! isset( $t['key'][ $i + 1 ] ) || false !== strpos( $after, "\n" );
		$name   = self::name( $k );
		$of_him = 1 === preg_match( '/^[\'’]s$/iu', $t['tail'][ $i ] );
		// "White frames", "White 24x36", "Oak 400 series"
		$thing  = ! $end && preg_match( '/^(?:[ \t\-]{1,2}|\/)$/', $after ) && ( isset( $ware[ $next ] ) || 'unit' === $t['kind'][ $i + 1 ]
			|| ( 'number' === $t['kind'][ $i + 1 ] && in_array( $t['key'][ $i + 2 ] ?? '', array( 'series', 'x', 'by' ), true ) ) );
		if ( $mine && ( $of_him || preg_match( '/^(?:-|[\'’])[ \t]/u', $after ) ) ) {
			return true; // "White's lamp", "Gates' lamp", "White- lamp"
		}
		if ( $mine ) { // on White's own invoice only "white lamps" is a color
			return ! $thing || ! isset( $ware[ $next ] ) || isset( self::set( 'PERSON_NEXT' )[ $next ] ) || ( $first && self::work_next( $next ) ) || isset( self::set( 'LEADS_TO' )[ $prev ] ) || 'NAME' === ( $t['hold'][ $i - 1 ] ?? '' );
		}
		if ( ! $t['cap'][ $i ] && $t['caps'] ) {
			return false; // "2 lamps in white", beside words with capitals
		}
		if ( $name && $of_him ) {
			return true;
		}
		if ( $name && isset( self::set( 'PERSON_NEXT' )[ $next ] ) && preg_match( '/^[ \t_]+$/', $after ) ) {
			return true; // "the White house"
		}
		if ( $first && $name && self::work_next( $next ) ) {
			return true; // "Brown remeasure"
		}
		if ( in_array( $k, array( 'kit', 'cam' ), true ) ) { // "Cam installed 9/29", "Kit will be home", "per Kit"; never "cam lock", "Kit (x2)", "Kit for door"
			return ( preg_match( '/^(?:installed|measured|remeasured|repaired|replaced|scheduled)$/', $next ) && ( $first || $t['cap'][ $i ] ) )
				|| ( $first && preg_match( '/^[ \t]+$/', $after ) && preg_match( '/^(?:will|wants?|wanted|has|had|is|was|says?|said|called|needs?|asked|approved|picked|brought|paid|did)$/', $next ) )
				|| ( ( $t['cap'][ $i ] || 'by' === $prev || 'cam' === $k ) && in_array( $prev, array( 'per', 'by' ), true ) && preg_match( '/^[ \t]+$/', $before ) );
		}
		if ( $thing ) {
			return false;
		}
		$to = 'the' === $prev && preg_match( '/^[ \t]+$/', $before ) ? $t['key'][ $i - 2 ] ?? '' : $prev;
		if ( $name && isset( self::set( 'LEADS_TO' )[ $to ] ) && preg_match( '/^[ \t:,.#(\/\-–—]*$/u', $before ) && ( 'the' !== $prev || 's' === substr( $k, -1 ) ) ) {
			return true; // "2 lamps for White", "the Browns"
		}
		// "White - 4 lamps", "Brown 4 lamps"
		return $first && ( $name || in_array( $k, array( 'glass', 'gates', 'small' ), true ) ) && ( $end || ( preg_match( '/^[ \t]*[:,;(\/\-–—]|^[ \t]+$/u', $after ) && ! ( isset( $ware[ $next ] ) && preg_match( '/^[ \t]+$/', $after ) ) ) );
	}

	/** What a job is called after a customer's name, the business's own visits included. */
	private static function work_next( string $k ): bool {
		return isset( self::set( 'WORK_NEXT' )[ $k ] ) || isset( ZDZ_Outside_Ai::visits()[ $k ] );
	}

	/** A label that was cut to fit ("Delivery to 1450 Oak Ri..."): what is left of an e-mail address, a phone, or a street has its shape no more. */
	private static function cut_short( string $text ): string {
		$text = (string) preg_replace( array( '/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}.\-]*?(?=\.{3}|…)/u', '/(?<![\d.$])\(?\d{3}\)?[ .\-]+\d{1,3}(?:[ .\-]+\d{0,3})?(?=\.{3}|…)/u' ), self::GONE, $text );
		return (string) preg_replace_callback( '/' . self::STREET_NO . '((?:(?:\p{L}[\p{L}\'’.\-]*|\d+(?:st|nd|rd|th))[ \t]+){0,3}\p{L}[\p{L}\'’\-]*)[ \t]*(?=\.{3}|…)/iu', static function ( $m ) {
			$goods = array_filter( (array) preg_split( '/[^\p{L}\'’]+/u', $m[1] ), static function ( $w ) {
				return isset( self::goods()[ self::key( $w ) ] ) && ! preg_match( '/^(?:' . self::IN_STREETS . ')$/iu', $w );
			} );
			return $goods ? $m[0] : self::GONE; // "4 garden lam..." is no street
		}, $text );
	}

	/* ------------------------------------------------------------------ numbers and codes */

	/** Letters and figures in one word that are a code or an account: "lockbox AB12", "code is zz99", "use AB44 at the gate"; not "key 24x36". */
	protected static function a_code( array $t, int $i ): bool {
		if ( 'unit' !== $t['kind'][ $i ] || preg_match( self::SIZED, $t['text'][ $i ] ) ) {
			return false;
		}
		$said = $i - 1;
		while ( $said > $i - 4 && in_array( $t['key'][ $said ] ?? '', array( 'is', 'was', 'now', 'no', 'number', 'plate' ), true ) ) { // "license plate is ABC123"
			$said--;
		}
		if ( isset( self::set( 'CODE_AFTER' )[ $t['key'][ $said ] ?? '' ] ) && preg_match( '/^[ \t:=#.\-–(]*$/u', $t['gap'][ $i ] ) ) {
			return true;
		}
		foreach ( array( -1, 1 ) as $way ) { // the same line, eight words to each side
			for ( $n = 1; $n < 9 && isset( $t['key'][ $i + $way * $n ] ); $n++ ) {
				$j = $i + $way * $n;
				if ( false !== strpos( $t['gap'][ $way > 0 ? $j : $j + 1 ], "\n" ) ) {
					break;
				}
				if ( isset( self::set( 'CODE_NEAR' )[ $t['key'][ $j ] ] ) ) {
					return 1 === preg_match( '/\d.*\d/', $t['text'][ $i ] );
				}
			}
		}
		return false;
	}

	/** A plain word that is told as a password: "password: mustard", "combo is HOME". Never the thing itself ("combo door"). */
	protected static function a_secret( array $t, int $i ): bool {
		$k    = $t['key'][ $i ];
		$is   = in_array( $t['key'][ $i - 1 ] ?? '', array( 'is', 'was' ), true );
		$prev = $t['key'][ $is ? $i - 2 : $i - 1 ] ?? '';
		if ( ! isset( self::set( 'SECRET_IS' )[ $prev ] ) || in_array( $k, array( 'is', 'was' ), true ) ) {
			return false;
		}
		if ( $is || preg_match( '/^[ \t]*[:=][ \t"\'“]*$/u', $t['gap'][ $i ] ) ) {
			return ! isset( self::set( 'NEVER' )[ $k ] ) || ( $t['caps'] && preg_match( '/^\p{Lu}{3,}$/u', $t['text'][ $i ] ) );
		}
		// "combo HOME", "login sunflower" at the end of what is said; not "combo door", "password reset"
		return preg_match( '/^[ \t"\'“]+$/u', $t['gap'][ $i ] ) && ( ! isset( $t['key'][ $i + 1 ] ) || preg_match( '/^[ \t"\'”]*[,.;:)\n]/u', $t['gap'][ $i + 1 ] ) )
			&& ( ( $t['caps'] && preg_match( '/^\p{Lu}{3,}$/u', $t['text'][ $i ] ) ) || ( ! in_array( $prev, array( 'combo', 'combination', 'pin', 'wifi' ), true ) && ! isset( self::set( 'NEVER' )[ $k ] ) && ! isset( self::set( 'OF_A_LOGIN' )[ $k ] ) ) );
	}

	/**
	 * Numbers. A size, a count, a model, and a year stay; one of three figures or more that is none of these is somebody's: a
	 * house, a phone, a code, a sum. A smaller one is held where the words beside it say what it is ("deposit 45", "unit 12").
	 */
	private static function figures( array &$t, array $may ): void {
		$no    = static function ( $i ) use ( &$t ) { return 'number' === ( $t['kind'][ $i ] ?? '' ); };
		$by    = static function ( $i ) use ( &$t ) { return in_array( $t['key'][ $i ] ?? '', array( 'x', 'by' ), true ); };
		$each  = static function ( $j ) use ( &$t ) { return in_array( $t['key'][ $j ] ?? '', array( 'ea', 'each' ), true ); };
		$size  = array_filter( $t['kind'], static function ( $k ) { return 'word' !== $k; } );
		$some  = self::counted();
		$model = self::set( 'MODELS' ) + ZDZ_Outside_Ai::models();
		$money = self::set( 'MONEY' );
		$rest  = array();
		foreach ( $size as $i => $kind ) {
			$x      = $t['text'][ $i ];
			$before = $t['gap'][ $i ];
			$after  = $t['gap'][ $i + 1 ];
			$prev   = $t['key'][ $i - 1 ] ?? '';
			$next   = $t['key'][ $i + 1 ] ?? '';
			if ( 'mark' === $kind || $t['hold'][ $i ] || isset( $may[ strtolower( $x ) ] ) ) {
				continue;
			}
			$right = 1 === preg_match( '/^[ \t:=#.\-–(]*$/u', $before );
			$soft  = in_array( $prev, array( 'parts', 'labor', 'labour', 'charge', 'charges', 'fee', 'fees', 'less', 'minus', 'gas' ), true ) && ( strlen( $x ) < 2 || ( (int) $x < 20 && '(' === substr( $before, -1 ) ) ); // "Parts - 4 wheels", "Labor (2)"
			$told  = isset( $money[ $prev ] ) && ! $soft && $right && ! ( '/' === $after && $no( $i + 1 ) && strlen( $x ) < 3 && strlen( $t['text'][ $i + 1 ] ) < 3 ); // "by check 10/2" is a day
			if ( 'unit' === $kind ) {
				$name = preg_match( '/^(\p{L}{2,4})\d{2,4}\p{L}?$/u', $x, $m ) ? self::key( $m[1] ) : ''; // a model ("XLD600"), not "pat93"
				$in   = isset( self::set( 'WHERE_IN' )[ $prev ] ) && $right && ! preg_match( '/^\d{1,3}x\d{1,3}/i', $x );
				$t['hold'][ $i ] = $in || self::a_code( $t, $i ) || ( ! preg_match( self::SIZED, $x ) && ( '' === $name || self::nameish( $name ) ) ) ? 'NUMBER' : '';
				continue;
			}
			$inch  = preg_match( strlen( $x ) < 3 || ( 3 === strlen( $x ) && ! preg_match( '/[\'’‘]$/u', $before ) ) ? '/^[ \t]?(?:["”″%°]|[\'’′]{1,2}(?!\p{L}))/u' : '/^(?:["”″%]|[\'’′]{2})/u', $after );
			$times = 3 === strlen( $x ) && $by( $i + 1 ) && $no( $i + 2 ) && 1 === strlen( $t['text'][ $i + 2 ] ) && ( (int) $t['text'][ $i + 2 ] < 6 || (int) $x % 12 )
				&& ! preg_match( '/^[ \t]?(?:["”″\'’′½¼¾]|-?\d|(?:ft|feet|foot|in|inch|inches)\b)/iu', $t['gap'][ $i + 3 ] . ( $t['text'][ $i + 3 ] ?? '' ) ); // "425 x 2" is a price
			$sized = $inch || ( ! $times && $by( $i + 1 ) && preg_match( '/^[ \t]*$/', $after ) && isset( $size[ $i + 2 ] ) ) || ( $by( $i - 1 ) && preg_match( '/^[ \t]*$/', $before ) && isset( $size[ $i - 2 ] ) ) || preg_match( '/^[ \t]*×/u', $after ) || preg_match( '/×[ \t]*$/u', $before );
			$count = $sized || ( isset( $some[ $next ] ) && preg_match( '/^[ \t\-]{0,2}$/', $after ) && ( strlen( $x ) < 3 || ! $each( $i + 1 ) ) ); // "4 ea", not "185 ea"
			if ( '.' === $after && $no( $i + 1 ) && 2 === strlen( $t['text'][ $i + 1 ] ) && ! preg_match( '/^[ \t]*(?:["”″x×]|[\'’′])/iu', $t['gap'][ $i + 2 ] . ( $t['text'][ $i + 2 ] ?? '' ) )
				&& ! ( $by( $i - 1 ) && in_array( $t['text'][ $i + 1 ], array( '12', '25', '37', '50', '62', '75', '87' ), true ) ) && ( ! isset( $some[ $t['key'][ $i + 2 ] ?? '' ] ) || $each( $i + 2 ) ) ) {
				$t['hold'][ $i ] = $t['hold'][ $i + 1 ] = 'NUMBER'; // "185.00"
				continue;
			}
			if ( ',' === $after && $no( $i + 1 ) && 3 === strlen( $t['text'][ $i + 1 ] ) && strlen( $x ) < 4 ) {
				$t['hold'][ $i ] = $t['hold'][ $i + 1 ] = isset( $some[ $t['key'][ $i + 2 ] ?? '' ] ) && ! $told && false === strpos( $before, '@' ) ? '' : 'NUMBER'; // "1,250", not "1,200 sq ft"
				$rest[ $i + 1 ]  = true;
				continue;
			}
			if ( isset( $rest[ $i ] ) || ( '.' === substr( $before, -1 ) && ( '.' !== $before || ! $no( $i - 1 ) || '0' === $t['text'][ $i - 1 ] ) && ! preg_match( '/[\p{L}]\.$/u', $before ) ) ) {
				continue; // the second half of "1,200 sq ft"; a cord of ".160"
			}
			if ( false !== strpos( $before, '@' ) || ( strlen( $x ) > 1 && '#' === substr( $after, 0, 1 ) )
				|| ( $told && ( ! $count || ( isset( self::set( 'WHERE_IN' )[ $prev ] ) && ! preg_match( '/[\-–—]/u', $before ) ) ) )
				|| ( 'at' === $prev && ( in_array( $next, array( 'ea', 'each', 'per' ), true ) || ( ! $count && 2 === strlen( $x ) && preg_match( '/^(?!:)[^\/x]*$/u', $after ) ) ) )
				|| ( preg_match( '/^[ \t]?\/[ \t]?$/', $after ) && in_array( $next, array( 'ea', 'each', 'hr', 'hour', 'sf', 'lf', 'sqft' ), true ) ) ) {
				$t['hold'][ $i ] = 'NUMBER';
				if ( '.' === $after && $no( $i + 1 ) ) {
					$t['hold'][ $i + 1 ] = 'NUMBER';
				}
				continue;
			}
			if ( strlen( $x ) < 3 ) { // the rest of a longer one: "664 123 45 67"
				$t['hold'][ $i ] = ! $count && 'NUMBER' === ( $t['hold'][ $i - 1 ] ?? '' ) && preg_match( '/^[ \t.\-–()\/]+$/u', $before ) && ( ! isset( $t['key'][ $i + 1 ] ) || $no( $i + 1 ) || $no( $i - 2 ) ) ? 'NUMBER' : '';
				continue;
			}
			$year = preg_match( '/^(?:19[6-9]\d|20[0-4]\d)$/', $x ) && ( self::is_calendar( $prev ) || in_array( $prev, array( 'in', 'since', 'from', 'of', 'year', 'spring', 'summer', 'fall', 'winter', 'before', 'after', 'until', 'jan', 'feb', 'mar', 'apr', 'jun', 'jul', 'aug', 'sep', 'sept', 'oct', 'nov', 'dec' ), true ) || ( $no( $i - 1 ) && preg_match( '/^[\/\-, ]{1,2}$/', $before ) && $no( $i - 2 ) ) );
			$t['hold'][ $i ] = $count || $year || ( isset( $model[ $prev ] ) && preg_match( '/^[ \t\-#]{1,2}$/', $before ) ) ? '' : 'NUMBER';
		}
	}

	/** "Address - 47 Example": the street is held already, and with it the number of the house, where the line says that it is an address. */
	private static function house_numbers( array &$t ): void {
		foreach ( $t['kind'] as $i => $kind ) {
			if ( 'number' === $kind && ! $t['hold'][ $i ] && 'NAME' === ( $t['hold'][ $i + 1 ] ?? '' ) && preg_match( '/^[ \t]+$/', $t['gap'][ $i + 1 ] )
				&& in_array( $t['key'][ $i - 1 ] ?? '', array( 'address', 'location', 'at', 'site', 'jobsite', 'property' ), true ) && preg_match( '/^[ \t:.\-–—#]*$/u', $t['gap'][ $i ] ) ) {
				$t['hold'][ $i ] = 'NUMBER';
			}
		}
	}

	/** The person's own words side by side, in any order: "Rose Long", "Long, Rose", "Rose & Grant Long". */
	private static function together( array $t, int $i, array $own, int $need = 2 ): bool {
		if ( ! isset( $own[ $t['key'][ $i ] ] ) || count( $own ) < 2 || ( ! $t['cap'][ $i ] && $t['caps'] ) ) {
			return false;
		}
		$n = 1;
		foreach ( array( 1, -1 ) as $way ) {
			for ( $j = $i + $way; isset( $t['key'][ $j ] ); $j += $way ) {
				if ( ! preg_match( '/^[ \t]*[,&+\/.\-]?[ \t]*$/', $t['gap'][ $way > 0 ? $j : $j + 1 ] ) ) {
					break;
				}
				if ( isset( $own[ $t['key'][ $j ] ] ) ) {
					$n++;
				} elseif ( 'and' !== $t['key'][ $j ] && 1 !== strlen( $t['key'][ $j ] ) ) {
					break;
				}
			}
		}
		return $n >= $need;
	}

	/** A person's or ($person false) a firm's own words, as keys. */
	protected static function own_keys( array $who, bool $person = true ): array {
		$out = array();
		foreach ( (array) preg_split( '/[^\p{L}\p{M}\'’]+/u', self::plain_text( ( $who['first_name'] ?? '' ) . ' ' . ( $who['last_name'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			$k = self::key( $w );
			if ( strlen( $k ) >= 2 && ( ! $person || ( ! isset( self::set( 'NEVER' )[ $k ] ) && ! isset( self::set( 'TITLES' )[ $k ] ) ) ) ) {
				$out[ $k ] = true;
			}
		}
		return $out;
	}

	/* ================================================================== what every kind of text shares */

	/**
	 * E-mail addresses, links, phones, streets, sums, and long numbers: found by their shape, each given to $put( kind, words ).
	 *
	 * @param bool $letter Somebody's letter, not an invoice.
	 * @param bool $sums   Sums of money and numbers of five figures and more too.
	 */
	protected static function marks( string $text, callable $put, bool $letter = false, bool $sums = true ): string {
		$first = implode( '|', array_map( static function ( $w ) { return str_replace( ' ', '[ \t]+', preg_quote( $w, '/' ) ); }, ZDZ_Sealed::street_first_words() ) );
		$last  = implode( '|', array_map( static function ( $w ) { return preg_quote( $w, '/' ); }, ZDZ_Sealed::street_end_words() ) );
		$last  = '' !== $last ? '|' . $last : '';
		// a mailbox is read from its first letter on, once: a page of Chinese or Thai has no blank, and reading it from every letter gave up
		$box   = '[^\s@<>(),;:"\[\]⟦⟧]';
		$from  = '/(?<!' . $box . ')' . $box;
		$kinds = array(
			'EMAIL'   => array( $from . '++[@＠](?:[ \t>]*\n[ \t>]*)?[\p{L}\p{N}][\p{L}\p{N}.\-]*\.\p{L}{2,}/u', $from . '++[ \t]?[\[(][ \t]?at[ \t]?[\])][ \t]?[^\s,;:]+(?:[ \t]?[\[(][ \t]?dot[ \t]?[\])][ \t]?\p{L}+)?/iu', '/(?<!' . $box . ')(?=' . $box . '*?\p{L})' . $box . '++[@＠][\p{L}\p{N}][\p{L}\p{N}.,\-]*(?<![.,])/u' ),
			'LINK'    => array( '~\b(?:https?://|www\.)[^\s<>")\]⟦⟧]+(?<![.,;:!?])~iu', '~\b[A-Za-z0-9][A-Za-z0-9\-]*(?:\.[A-Za-z0-9\-]+)*\.(?:com|net|org|edu|gov|biz|info|app|example|test|COM|NET|ORG)\b(?:/[^\s<>")\]]*(?<![.,;:!?]))?~u', '~\b(?:bit\.ly|goo\.gl|youtu\.be|t\.co|wa\.me|fb\.me|ig\.me|m\.me|g\.page|g\.co|a\.co|ow\.ly|is\.gd|we\.tl|1drv\.ms)/[^\s<>")\]]+(?<![.,;:!?])~iu', '/(?<![\p{L}\p{N}])@[\p{L}\p{N}_.]*[\p{L}\p{N}_]/u' ),
			'PHONE'   => array( '/(?<![\d.])(?:\+?1[ \t.\-–—‑]*)?\(?\d{3}\)?[ \t.\-–—‑\/_]*\d{3}[ \t.\-–—‑\/_]*\d{4}(?:[ \t]*(?:x|ext\.?)[ \t]*\d{1,5}|\/\d{4})?(?!\d)/iu', '/\+\d[\d \t().\-–]{7,}\d/u', $letter ? '/(?<![\d:\-.$x])\d{3}[ .\-–‑]\d{4}(?![\d\-])/u' : '/(?<![\d:\-.$])\d{3}[.\-–‑]\d{4}(?![\d\-])/u' ),
			'ADDRESS' => array(
				'/' . self::STREET_NO . '(?:' . $first . '|avenue|corte|entrada|el)\b(?:[ \t]+(?:(?:de|del|di|da|do|la|las|los|el)\b|' . self::NOT_A_STREET . '[\p{L}\'’\-]{3,}\.?)){1,4}' . self::STREET_UNIT . '/iu',
				'/' . self::STREET_NO . '(?:' . self::NOT_A_STREET . '(?:[\p{L}\'’.\-]+|\d+(?:st|nd|rd|th))[ \t]+){1,4}?(?:st|street|ave?|avenue|rd|road|dr|drive|ln|lane|ct|court|blvd|boulevard|cir|circle|ter|terrace|pl|place|way|pkwy|parkway|hwy|highway|trl|trail|run|path|pass|ridge|view|cv|cove|loop|row|glen|sq|pointe?|plaza|walk|terr|crest|bluffs?|heights|hts|canyon|cyn|mesa|grove|knolls?|landing|shores|cliffs?' . $last . ')\b(?:[ \t]+(?:st|street|ave|avenue|rd|road|dr|drive|ln|lane|ct|court|pl|place|way)\b)?' . self::STREET_UNIT . '/iu',
				'/' . self::STREET_NO . '(?:(?:' . self::NOT_BEFORE_RD . '(?:[\p{L}\'’.\-]+|\d+(?:st|nd|rd|th))[ \t]+){1,4}?(?:street|ave?|avenue|rd|road|blvd|boulevard|ln|lane|pkwy|parkway|terrace|(?:hwy|highway)[ \t]+\d+|(?<=\p{Ll} )(?-i:St|Dr|Ct|Pl|Way|Ter|Cir))|(?:hwy|highway|(?:state[ \t]+)?route)[ \t]+\d+|(?:vista|loma|mira|bella|mesa|monte|cerro|rio)[ \t]+(?:(?:del?|la|el|las|los)[ \t]+)?(?!doors?|windows?)\p{L}{3,}(?:[ \t]+(?:mar|sol|rio|norte|sur|oro))?)\b' . self::STREET_UNIT . '/iu',
				'/\bp\.?[ \t]?o\.?[ \t]*box[ \t]*#?[ \t]*\d+/iu',
				'/(?<![\d.$\/x\-])(?<![xX×][ \t])\b\d\d[ \t]+(?:' . self::NOT_BEFORE_RD . '[\p{L}\'’\-]+[ \t]+){1,3}?(?:st|ct|cir|dr|way|pl|ter|trl|ST|CT|CIR|DR|WAY|PL|TER|TRL)\b(?!\.?[ \t]*steel\b)/u', // "42 front st": see no_address()
				'/(?<![\d.$\/x\-])(?<![xX×][ \t])\b\d{3,6}[ \t]+(?:[\p{L}\'’\-]+[ \t]+){0,2}?(?:' . self::IN_STREETS . ')[ \t]+(?:st|ct|cir|dr|way|pl|ter|trl)\b' . self::STREET_UNIT . '/iu', // "142 WHITE OAK DR"
			),
		);
		if ( $sums ) {
			$kinds['AMOUNT'] = array( '/[$€£][ \t]?\d[\d,]*(?:\.\d+)?(?:[ \t]?k\b)?/iu', '/(?<![\d.])\d[\d,]*(?:\.\d+)?[ \t]?(?:dollars?|bucks|usd|euros?|eur|pounds|gbp|€|£)(?![\p{L}\p{N}])/iu' );
			$kinds['NUMBER'] = array( '/(?<![\d.])\d{5,}(?:-\d{4})?(?!\d)/u' );
		}
		foreach ( $kinds as $kind => $patterns ) {
			foreach ( $patterns as $re ) {
				$read = static function ( $p ) use ( $re, $put, $kind ) {
					return preg_replace_callback( $re, static function ( $m ) use ( $put, $kind ) {
						$rest = 'ADDRESS' === $kind ? self::no_address( $m[0] ) : '';
						$cut  = strlen( $m[0] ) - strlen( $rest );
						return 0 === $cut ? $rest : $put( $kind, substr( $m[0], 0, $cut ) ) . $rest;
					}, $p );
				};
				// the pattern gave up on this text: then it is read in pieces, and a piece that cannot be read is held whole
				$text = $read( $text ) ?? ZDZ_Contact_Text::in_pieces( $text, $read, static function ( $s ) use ( $put, $kind ) { return $put( $kind, $s ); } );
			}
			if ( 'PHONE' === $kind || 'ADDRESS' === $kind ) { // as the business's own country writes them
				$text = 'PHONE' === $kind
					? ZDZ_Contact_Text::phones( $text, static function ( $s ) use ( $put ) { return $put( 'PHONE', $s ); } )
					: ZDZ_Contact_Text::addresses( $text, static function ( $s ) use ( $put ) { return $put( 'ADDRESS', $s ); } );
			}
		}
		return $text;
	}

	/** The end of a street that is none: all of "3 of them went the wrong way", and " last week" of "1234 calle example last week". */
	private static function no_address( string $words ): string {
		$plain = static function ( $w ) { return ! preg_match( '/\p{Lu}/u', $w ) && self::is_word( self::key( $w ) ); };
		if ( preg_match( '/^\d\d?[ \t].*?([\p{L}\'’]+)[ \t]+way$/us', $words, $x ) && ! preg_match( '/^(?:' . self::IN_STREETS . ')$/iu', $x[1] ) && ! preg_match( '/^' . self::NOT_A_STREET . '/iu', $x[1] ) ) {
			return $words; // "12 doors one way"
		}
		preg_match_all( '/\p{L}[\p{L}\'’]*/u', $words, $m );
		if ( preg_match( '/^\D*\d{1,2}[ \t]/u', $words ) && ! preg_match( '/\b(?:st|street|ave?|avenue|rd|road|blvd|boulevard|ln|lane|hwy|highway)\W*$/iu', $words )
			&& array_filter( array_slice( $m[0], 0, -1 ), static function ( $w ) { return isset( self::things()[ self::key( $w ) ] ); } ) ) {
			return $words; // "2 table lamps bay view"
		}
		if ( ! preg_match( '/^\D*\d{2,}[ \t].*?\b(?:' . self::IN_STREETS . ')[ \t]+way$/us', $words ) && preg_match( '/\b(?:way|place|view|run|path|pass|drive|court|point|loop|row|circle|ridge|trail|square|lane)\W*$/u', $words ) && ! array_filter( $m[0], static function ( $w ) use ( $plain ) { return ! $plain( $w ); } ) ) {
			return $words;
		}
		$rest = '';
		while ( count( $m[0] ) > 2 && preg_match( '/^(.*\S)([ \t]+(\p{L}[\p{L}\'’]*))$/us', $words, $x ) && $plain( $x[3] ) && ! preg_match( '/^(?:st|street|ave?|avenue|rd|road|dr|drive|ln|lane|ct|court|blvd|boulevard|cir|circle|ter|terrace|pl|place|way|pkwy|parkway|hwy|highway|trl|trail|run|path|pass|ridge|view|cv|cove|loop|row|glen|sq|de|del|la|las|los|el)$/u', $x[3] ) ) {
			$words = $x[1];
			$rest  = $x[2] . $rest;
			array_pop( $m[0] );
		}
		return $rest;
	}

	/** The things the business sells and the ones anybody counts, less what is a name or a street's as well. */
	private static function things(): array {
		if ( ! isset( self::$memo['things'] ) ) {
			$out = self::set( 'THINGS' );
			foreach ( ZDZ_Outside_Ai::trade() as $k => $x ) {
				$k = (string) $k;
				if ( strlen( $k ) > 2 && ! isset( self::listed( 'words' )[ $k ] ) && ! isset( self::set( 'NEVER' )[ $k ] ) && ! self::nameish( $k ) && ! preg_match( '/^(?:' . self::IN_STREETS . ')s?$/', $k ) ) {
					$out[ $k ] = true;
				}
			}
			self::$memo['things'] = $out;
		}
		return self::$memo['things'];
	}

	/** What a number may count: units, and things in the plural. */
	protected static function counted(): array {
		if ( ! isset( self::$memo['counted'] ) ) {
			self::$memo['counted'] = self::set( 'COUNTED' ) + array_filter( self::things(), static function ( $k ) { return 's' === substr( (string) $k, -1 ); }, ARRAY_FILTER_USE_KEY );
		}
		return self::$memo['counted'];
	}

	/** A text's words, with what stands between them. What a model is told of the two signs around a code is one word (U+27E6). */
	const TOKENS = '/(⟦[ce]:[^⟧\s]*⟧|\[(?:private(?: \d+)?|[a-z][a-z ]* code sealed|[A-Z]+-\d+)\]|\bU\+27E[67]\b|(?<![\p{L}\p{N}])[\p{L}\p{N}][\p{L}\p{M}\p{N}]*(?:(?:(?<=[\p{L}\p{M}])[\'’][\p{L}\p{M}]+)|(?<=\d)[\'’]s\b)*)/u';

	/**
	 * @return array gap (one more than there are words), and for each word: text, tail ("'s"), key, kind (word, number, unit "24x36",
	 *               mark), is (it may be said), cap (it has a capital), who (a mark that stands for a private detail), hold (what
	 *               to hold it as); caps: some word has a small and some a capital letter.
	 */
	protected static function tokens( string $text ): array {
		$bits = preg_split( self::TOKENS, $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$t    = array( 'gap' => array(), 'text' => array(), 'tail' => array(), 'key' => array(), 'kind' => array(), 'is' => array(), 'cap' => array(), 'who' => array(), 'hold' => array(), 'caps' => preg_match( '/\p{Lu}/u', $text ) && preg_match( '/(?<!\p{L})\p{Ll}\p{L}{2}/u', $text ) );
		$bits = false === $bits ? array( '', self::GONE, '' ) : $bits; // the pattern gave up: then none of it goes
		foreach ( $bits as $n => $x ) {
			if ( 0 === $n % 2 ) {
				$t['gap'][] = $x;
				continue;
			}
			$tail = '';
			$kind = '[' === $x[0] || 0 === strpos( $x, '⟦' ) || 0 === strpos( $x, 'U+' ) ? 'mark' : ( ctype_digit( $x ) ? 'number' : ( preg_match( '/\p{N}/u', $x ) ? 'unit' : 'word' ) );
			$key  = 'word' === $kind ? self::key( $x ) : '';
			if ( 'word' === $kind && preg_match( '/^(.+)([\'’](?:s|d|m|t|ll|re|ve))$/iu', $x, $m ) && ! isset( self::set( 'CONTRACTIONS' )[ $key ] ) ) {
				list( , $x, $tail ) = $m;
				$key = self::key( $x );
			}
			if ( 'word' === $kind && '' !== $key && preg_match( '/[^\x00-\x7F’]/', $x ) && ( strlen( $key ) < 4 && preg_match( '/^\p{Lu}/u', $x ) || strlen( $key ) < preg_match_all( '/\p{L}/u', $x ) ) && self::is_word( $key ) ) {
				$key = ''; // without its accents it only looks like a little word ("Mỹ" is no "my"), or it lost a letter that has none from a to z ("Ṣun" is no "un")
			}
			$t['text'][] = $x;
			$t['tail'][] = $tail;
			$t['key'][]  = $key;
			$t['kind'][] = $kind;
			$t['is'][]   = 'word' !== $kind || self::is_word( $key );
			$t['cap'][]  = 1 === preg_match( '/^\p{Lu}/u', $x );
			$t['who'][]  = 'mark' === $kind && 1 === preg_match( '/^(?:⟦|\[private \d|\[[A-Z])/', $x );
			$t['hold'][] = 'unit' === $kind && preg_match_all( '/[\p{L}\p{M}]{4,}/u', $x, $m ) && array_filter( $m[0], static function ( $w ) { return ! self::is_word( self::key( $w ) ); } ) ? 'NAME' : ''; // "osric93"
		}
		return $t;
	}

	/** The text again, each held word given to $put. */
	protected static function joined( array $t, callable $put ): string {
		$out = $t['gap'][0];
		foreach ( $t['text'] as $i => $x ) {
			$out .= ( $t['hold'][ $i ] ? $put( $t['hold'][ $i ], $x ) : $x ) . $t['tail'][ $i ] . $t['gap'][ $i + 1 ];
		}
		return $out;
	}

	/** Words that are nobody's where they stand together: a town of several words, a thing of the catalog ("white oak table"). */
	protected static function placed( array $t ): array {
		$all = self::phrases();
		$out = array();
		foreach ( $t['key'] as $i => $k ) {
			$phrase = $k;
			for ( $j = $i + 1; $j < $i + 5 && isset( $t['key'][ $j ] ) && preg_match( '/^[ \t\-]+$/', $t['gap'][ $j ] ); $j++ ) {
				$phrase .= ' ' . $t['key'][ $j ];
				if ( isset( $all[ $phrase ] ) ) {
					for ( $x = $i; $x <= $j; $x++ ) {
						$out[ $x ] = true;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Beside a held name an everyday word that is also a name is the rest of it ("Rose Fenwillow", "Osric Long"), and a letter is an initial.
	 *
	 * @param bool $lines An invoice's words, where small letters say nothing.
	 */
	protected static function beside( array &$t, array $keep = array(), bool $lines = false ): void {
		$held = static function ( $j ) use ( &$t ) { return isset( $t['hold'][ $j ] ) && ( 'NAME' === $t['hold'][ $j ] || $t['who'][ $j ] ); };
		for ( $round = 0; $round < 3; $round++ ) {
			$more = false;
			foreach ( $t['key'] as $i => $k ) {
				if ( 'word' !== $t['kind'][ $i ] || $t['hold'][ $i ] || isset( $keep[ $i ] ) || ( ! $lines && ! $t['cap'][ $i ] && $t['caps'] && empty( $t['low'][ $i ] ) ) || ( isset( self::set( 'NEVER' )[ $k ] ) && strlen( $k ) > 1 ) ) {
					continue;
				}
				foreach ( array( $i - 1 => $t['gap'][ $i ], $i + 1 => $t['gap'][ $i + 1 ] ) as $j => $gap ) {
					if ( ! $held( $j ) ) {
						continue;
					}
					$near = preg_match( '/^(?:\.?[ \t]+|[\-_]|[ \t]*&[ \t]*)$/', $gap );
					if ( $near && $j < $i && 1 === strlen( $k ) && '.' === $gap[0] && strlen( $t['key'][ $j ] ) > 1 ) {
						continue; // "Fenwillow. I was": a new sentence
					}
					if ( $near && '.' === $gap[0] && strlen( $t['key'][ min( $i, $j ) ] ) > 2 && ! in_array( $t['key'][ min( $i, $j ) ], array( 'geo', 'jos', 'mrs', 'rev' ), true ) ) {
						continue; // "We moved in March. May was": another sentence; not "D. Long", "Geo. Long"
					}
					$ware   = isset( $t['key'][ $i + 1 ] ) && preg_match( '/^[ \t]+$/', $t['gap'][ $i + 1 ] ) && isset( self::goods()[ $t['key'][ $i + 1 ] ] );
					$last   = $near && $j < $i && '' !== $t['key'][ $j ] && ! self::nameish( $t['key'][ $j ] ) && $ware; // "Zephyrline White frame": a make nobody told us of
					$both   = $lines && in_array( $k, array( 'kit', 'cam' ), true ) && ( '&' === trim( $gap ) || ( $j > $i && preg_match( '/^[ \t]+$/', $gap ) ) ); // "Kit & Osric", "Cam Fenwillow"
					$rest   = $both || ( $lines && $near && $j < $i && ! $ware && isset( self::set( 'THINGS_TOO' )[ $k ] ) && self::first( $t['key'][ $j ] ) ); // "Guy Glass", never "Guy Glass Door"
					$letter = 1 === strlen( $k ) && '/' !== $t['gap'][ $i ] && ! ( ! $lines && 'a' === $k && ! $t['cap'][ $i ] && preg_match( '/^[ \t]/', $t['gap'][ $i + 1 ] ) ); // an initial, not the o of "c/o"
					if ( $near && ( $letter || ( self::nameish( $k ) && ! $last ) || $rest ) || $both ) {
						$t['hold'][ $i ] = 'NAME';
						$more            = true;
						break;
					}
				}
			}
			if ( ! $more ) {
				return;
			}
		}
	}

	/** Word $i stands in a whole name the site knows that is made of everyday words only ("Rose Hill"); the others are held word by word. */
	protected static function whole_name( array $t, int $i, bool $caps ): bool {
		$all = self::everyday_names();
		if ( ! $all || 'word' !== $t['kind'][ $i ] || ( $caps && ! $t['cap'][ $i ] ) ) {
			return false;
		}
		for ( $from = max( 0, $i - 3 ); $from <= $i; $from++ ) {
			$phrase = $t['key'][ $from ];
			for ( $j = $from + 1; $j < $from + 4 && isset( $t['key'][ $j ] ) && preg_match( '/^(?:[ \t]+|,[ \t]+|[ \t]*&[ \t]*)$/', $t['gap'][ $j ] ); $j++ ) {
				$phrase .= ' ' . $t['key'][ $j ];
				if ( $j >= $i && isset( $all[ $phrase ] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/* ================================================================== words and names */

	/** May this word be said? $k as key() gives it. A regular form that is a surname itself ("Manning") is no everyday word. */
	protected static function is_word( string $k ): bool {
		if ( '' === $k ) {
			return false; // another alphabet
		}
		if ( isset( self::$memo['is'][ $k ] ) ) {
			return self::$memo['is'][ $k ];
		}
		$all = self::words();
		$yes = isset( $all[ $k ] );
		if ( ! $yes && strlen( $k ) > 3 && ! self::name( $k ) && 'mads' !== $k ) { // Mads is no form of "mad"
			foreach ( self::ENDINGS as $end => $had ) {
				$stem = strlen( $k ) - strlen( $end ) >= 3 && substr( $k, -strlen( $end ) ) === $end ? substr( $k, 0, -strlen( $end ) ) : '';
				foreach ( '' === $stem ? array() : $had as $x ) {
					$yes = $yes || ( isset( $all[ $stem . $x ] ) && ( 'es' !== $end || '' !== $x || preg_match( '/(?:s|x|z|o|ch|sh)$/', $stem ) ) ); // "boxes", never "Staines"
				}
				$yes = $yes || ( '' !== $stem && substr( $stem, -1 ) === substr( $stem, -2, 1 ) && in_array( $end, array( 'ed', 'ing', 'ings', 'est' ), true ) && isset( $all[ substr( $stem, 0, -1 ) ] ) );
			}
		}
		return self::$memo['is'][ $k ] = $yes;
	}

	/**
	 * A slip of the finger in one of $words: one letter doubled or not doubled ("tabble", "alumminum"), or two that changed places
	 * ("tabel"). No more than that: a surname is often one letter away from a word, and no list has them all.
	 */
	protected static function slip( string $k, array $words ): bool {
		$n = strlen( $k );
		if ( $n < 5 || $n > 40 || preg_match( '/[^a-z]/', $k ) ) { // (no word is longer, and the tries grow with its square)
			return false;
		}
		for ( $i = 0; $i < $n; $i++ ) {
			$try = array( substr( $k, 0, $i ) . $k[ $i ] . substr( $k, $i ) );
			if ( $i > 0 && $k[ $i ] === $k[ $i - 1 ] ) {
				$try[] = substr( $k, 0, $i ) . substr( $k, $i + 1 );
			}
			if ( $i > 1 && $k[ $i ] !== $k[ $i - 1 ] ) {
				$try[] = substr( $k, 0, $i - 1 ) . $k[ $i ] . $k[ $i - 1 ] . substr( $k, $i + 1 );
			}
			foreach ( $try as $w ) {
				if ( isset( $words[ $w ] ) && ! self::census( $w ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Somebody's name, whatever else the word means: in one of the public lists of names, or a customer's or a colleague's here. */
	protected static function nameish( string $k ): bool {
		return self::name( $k ) || isset( self::known_names()[ $k ] ) || ( strlen( $k ) > 4 && 's' === substr( $k, -1 ) && self::name( substr( $k, 0, -1 ) ) );
	}

	/** Every single word the site knows as part of a person's name: the customers', the contacts', and the people's who work here. */
	protected static function known_names(): array {
		if ( ! isset( self::$memo['known'] ) ) {
			$idx = self::index();
			$out = array();
			foreach ( array( 'surname', 'first', 'team' ) as $part ) {
				foreach ( (array) ( $idx[ $part ] ?? array() ) as $name => $x ) {
					foreach ( explode( ' ', (string) $name ) as $w ) {
						if ( strlen( $w ) > 1 && ! ctype_digit( $w ) ) {
							$out[ $w ] = true;
						}
					}
				}
			}
			foreach ( array( 'ledger', 'other' ) as $part ) { // "Rose and Osric Fenwillow", "Fenwillow Family Trust": the coder has no surname for these
				foreach ( (array) ( $idx[ $part ] ?? array() ) as $name => $x ) {
					foreach ( explode( ' ', (string) $name ) as $w ) {
						if ( ! isset( $out[ $w ] ) && strlen( $w ) > 2 && ! ctype_digit( $w ) && ! self::is_word( $w ) ) {
							$out[ $w ] = true;
						}
					}
				}
			}
			self::$memo['known'] = array_diff_key( $out, self::own_words() );
		}
		return self::$memo['known'];
	}

	/** The words of the business's own names: a question may say who asks. */
	private static function own_words(): array {
		if ( ! isset( self::$memo['own'] ) ) {
			$out = array( 'ai' => true, 'zorderz' => true );
			foreach ( ZDZ_Private::own_names() as $name ) {
				$out += array_fill_keys( explode( ' ', (string) $name ), true );
			}
			self::$memo['own'] = $out;
		}
		return self::$memo['own'];
	}

	/** The site's whole names that hold nothing but everyday words, one of them a name: "rose hill", and "hill rose" for "Hill, Rose". */
	private static function everyday_names(): array {
		if ( ! isset( self::$memo['whole'] ) ) {
			$idx = self::index();
			$own = array_fill_keys( ZDZ_Private::own_names(), true );
			$out = array();
			foreach ( array( 'ledger', 'other', 'team' ) as $part ) {
				foreach ( (array) ( $idx[ $part ] ?? array() ) as $name => $x ) {
					$w = explode( ' ', (string) $name );
					if ( isset( $own[ $name ] ) || count( $w ) < 2 || count( $w ) > 4 || ! self::is_word( end( $w ) ) || ! self::is_word( $w[0] ) ) {
						continue;
					}
					$plain = array_filter( $w, static function ( $x ) { return self::is_word( $x ); } );
					$named = array_filter( $w, static function ( $x ) { return self::name( $x ) && ! isset( self::set( 'NEVER' )[ $x ] ); } );
					if ( count( $plain ) < count( $w ) || ! $named ) {
						continue; // the rest of it is held anyway; "Garden Lamps" is nobody
					}
					$out[ $name ] = true;
					$out[ end( $w ) . ' ' . $w[0] ] = $out[ $w[0] . ' ' . end( $w ) ] = true;
				}
			}
			self::$memo['whole'] = $out;
		}
		return self::$memo['whole'];
	}

	/** The site's list of names (ZDZ_Private::index()): ledger, other, surname, first, team. */
	protected static function index(): array {
		if ( ! isset( self::$memo['index'] ) ) {
			self::$memo['index'] = (array) ZDZ_Private::for( 'llm' )->index();
		}
		return self::$memo['index'];
	}

	/** Is $k in one of these lists of names (data/people-names.php; clast, cfirst: data/privacy-view-words.php)? They hold hashes. */
	private static function in_lists( string $k, array $lists ): bool {
		if ( '' === $k ) {
			return false;
		}
		$h = self::$memo['hash'][ $k ] ?? ( self::$memo['hash'][ $k ] = substr( md5( 'zdz-pv|' . $k ), 0, 12 ) );
		foreach ( $lists as $list ) {
			if ( ! isset( self::$memo[ 'n:' . $list ] ) ) {
				$d = (array) include __DIR__ . '/data/' . ( 'c' === $list[0] ? 'privacy-view-words' : 'people-names' ) . '.php';
				self::$memo[ 'n:' . $list ] = array_fill_keys( explode( ' ', (string) $d[ $list ] ), true );
			}
			if ( isset( self::$memo[ 'n:' . $list ][ $h ] ) ) {
				return true;
			}
		}
		return false;
	}

	/** A common first name or surname. */
	protected static function name( string $k ): bool {
		return self::$memo['name'][ $k ] ?? ( self::$memo['name'][ $k ] = self::in_lists( $k, array( 'first', 'surname' ) ) );
	}

	/** A common first name. */
	protected static function first( string $k ): bool {
		return self::in_lists( $k, array( 'first' ) );
	}

	/** An everyday word that some people are called, though it means the thing nearly always ("Root", "Sweet"). */
	protected static function also( string $k ): bool {
		return self::in_lists( $k, array( 'also' ) );
	}

	/** A name in any of the public lists, however rare. */
	protected static function census( string $k ): bool {
		return self::$memo['census'][ $k ] ?? ( self::$memo['census'][ $k ] = self::in_lists( $k, array( 'first', 'surname', 'also', 'rare', 'cfirst', 'clast' ) ) );
	}

	/** One of the lists of data/plain-words.php as keys. */
	protected static function listed( string $list ): array {
		if ( ! isset( self::$memo[ 'w:' . $list ] ) ) {
			$d = (array) include __DIR__ . '/data/plain-words.php';
			foreach ( $d as $name => $words ) {
				self::$memo[ 'w:' . $name ] = array_fill_keys( explode( ' ', (string) $words ), true );
			}
		}
		return self::$memo[ 'w:' . $list ];
	}

	/** Is this a word of any of the lists that come with Zorderz, as it stands there? */
	public static function is_listed( string $k ): bool {
		foreach ( array( 'words', 'goods', 'dictionary', 'short', 'spanish' ) as $list ) {
			if ( isset( self::listed( $list )[ $k ] ) ) {
				return true;
			}
		}
		return false;
	}

	/** Is this a first name or a surname that many people have ("Brown")? $k as ZDZ_Private::norm() writes it. */
	public static function is_a_name( string $k ): bool {
		return self::name( $k );
	}

	/** A first name nearly everybody has, or a rarer one that is in the lists ("Mina"). $k as ZDZ_Private::norm() writes it. */
	public static function is_a_first_name( string $k ): bool {
		return self::in_lists( $k, array( 'first', 'cfirst' ) );
	}

	/** Can this be nothing but a surname, by the public lists: no everyday word and no first name ("Quigley")? $k as ZDZ_Private::norm() writes it. */
	public static function only_a_surname( string $k ): bool {
		return '' !== $k && ! self::is_listed( $k ) && ! self::is_a_first_name( $k ) && self::census( $k );
	}

	/** Is this an everyday word and, by the public lists, nobody's name, however rare ("concrete"; not "stone")? $k as ZDZ_Private::norm() writes it. */
	public static function only_a_word( string $k ): bool {
		return '' !== $k && self::is_listed( $k ) && ! self::census( $k );
	}

	/** Words that may be said only where their small letters say that they are words. */
	protected static function dictionary(): array {
		return self::listed( 'dictionary' );
	}

	/** Words that say what was bought: things, materials, colors, sizes, work, and the business's own. */
	protected static function goods(): array {
		return self::$memo['goods'] ?? ( self::$memo['goods'] = self::listed( 'goods' ) + ZDZ_Outside_Ai::trade() );
	}

	/** Every word that may be said. */
	protected static function words(): array {
		return self::$memo['words'] ?? ( self::$memo['words'] = self::listed( 'words' ) + self::listed( 'spanish' ) + self::listed( 'short' ) + self::goods() + array_fill_keys( array_map( 'strval', array_keys( ZDZ_Outside_Ai::towns() ) ), true ) + self::set( 'CONTRACTIONS' ) + array_fill_keys( ZDZ_Private::CALENDAR, true ) );
	}

	/** Several words that are nobody together. */
	private static function phrases(): array {
		return self::$memo['phrases'] ?? ( self::$memo['phrases'] = array_fill_keys( self::TOGETHER, true ) + ZDZ_Outside_Ai::phrases() );
	}

	protected static function is_calendar( string $k ): bool {
		return in_array( $k, ZDZ_Private::CALENDAR, true );
	}

	/** One of the class's lists, as keys. */
	protected static function set( string $list ): array {
		return self::$memo[ $list ] ?? ( self::$memo[ $list ] = array_fill_keys( explode( ' ', constant( 'static::' . $list ) ), true ) );
	}

	/** A word for comparing: small letters, no accents, no apostrophe; '' for letters of another alphabet. */
	protected static function key( $w ): string {
		return str_replace( ' ', '', ZDZ_Private::norm( str_replace( array( '’', "'" ), '', (string) $w ) ) );
	}

	/** A text as it is read: whole letters, plain spaces, and none of the signs nobody sees. */
	protected static function plain_text( $s ): string {
		return (string) preg_replace( array( '/[\x{00A0}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]/u', '/[\x{00AD}\x{200B}-\x{200F}\x{2060}-\x{2064}\x{FEFF}]/u' ), array( ' ', '' ), str_replace( "\r", '', self::utf8( $s ) ) );
	}

	/** Letters cut in half stop every pattern from matching, so they are mended first. */
	protected static function utf8( $s ): string {
		$s = is_scalar( $s ) || null === $s ? (string) $s : '';
		if ( '' === $s || preg_match( '//u', $s ) ) {
			return $s;
		}
		return function_exists( 'mb_scrub' ) ? mb_scrub( $s, 'UTF-8' ) : (string) preg_replace( '/[^\x09\x0A\x0D\x20-\x7E]/', '?', $s );
	}

	/** Read the lists again: a long run in which the catalog or the names change, and tests. */
	public static function forget(): void {
		self::$memo = array();
		ZDZ_Outside_Ai::forget();
	}

	/* ================================================================== "is this a home or a business?" */

	/** A word of firms that people are called as well ("Park", "Law", "Glass"); not "dental", "library", "inn". */
	private static function a_name_too( string $k ): bool {
		return ( self::nameish( $k ) || self::also( $k ) || in_array( $k, array( 'glass', 'villa', 'camp', 'camps' ), true ) ) && ! preg_match( '/^(?:corp|plaza|marina|senior|church|chapel|homes|shop|store|office|group)$/', $k );
	}

	/** Words of firms: the list and the ones a business screens by, one word each. */
	private static function firms( array $more ): array {
		$out = self::set( 'FIRMS' );
		foreach ( $more as $w ) {
			$k = self::key( $w );
			if ( '' !== $k && ! preg_match( '/\s/u', trim( (string) $w ) ) ) {
				$out[ $k ] = true;
			}
		}
		return $out;
	}

	/**
	 * What kind of name a customer has, never the name. "A person" is said only where the first word is a first name; the
	 * words that firms and places use are told ("realty"), and so are everyday words that nobody is called ("front", "desk").
	 *
	 * @param array    $who   first_name, last_name, organization.
	 * @param string[] $firms further words of firms, in the business's language.
	 */
	public static function name_kind( array $who, array $firms = array() ): string {
		$name = trim( self::plain_text( ( $who['first_name'] ?? '' ) . ' ' . ( $who['last_name'] ?? '' ) ) );
		$firm = trim( self::plain_text( $who['organization'] ?? '' ) );
		$own  = '' !== $firm && ZDZ_Private::norm( $firm ) !== ZDZ_Private::norm( $name );
		$said = self::one_name_kind( $name, $firms );
		if ( ! $own ) {
			return $said;
		}
		$its = self::one_name_kind( $firm, $firms );
		return ( 'none given' === $said ? 'no person named' : $said ) . '; an organization is named, ' . ( 0 === strpos( $its, 'has ' ) ? 'whose name ' . $its : 'whose name says nothing more' );
	}

	private static function one_name_kind( string $name, array $more ): string {
		$keys = self::ready() ? array_values( array_filter( array_map( static function ( $w ) { return self::key( $w ); }, (array) preg_split( '/[^\p{L}\p{M}\p{N}\'’]+/u', $name, -1, PREG_SPLIT_NO_EMPTY ) ), 'strlen' ) ) : array();
		if ( ! $keys ) {
			return '' === $name ? 'none given' : 'a name';
		}
		if ( array_intersect( $keys, array( 'family', 'trust', 'estate' ) ) ) {
			return 'a family or a trust';
		}
		$list   = self::firms( $more );
		$nobody = static function ( $k ) { return ! self::nameish( $k ) && ! self::census( $k ) && ! isset( self::set( 'SURNAMES_TOO' )[ $k ] ); };
		$quote  = static function ( array $w ) { return '"' . implode( '", "', array_slice( array_unique( $w ), 0, 4 ) ) . '"'; };
		$firm   = array_filter( $keys, static function ( $k ) use ( $list ) { return isset( $list[ $k ] ); } );
		if ( 1 === count( $firm ) && in_array( count( $keys ), array( 2, 3 ), true ) && self::first( $keys[0] ) && end( $keys ) === reset( $firm ) && ! preg_match( '/\d/', $name ) && self::a_name_too( end( $keys ) ) ) {
			return 'a person, whose last name is a word of places too';
		}
		$told = array_filter( $firm, $nobody );
		if ( $told ) {
			return 'has words that firms and places use: ' . $quote( $told );
		}
		if ( $firm || preg_match( '/\d/', $name ) || count( $keys ) > 5 ) {
			return 'has a word that places and businesses use, or a number';
		}
		if ( self::first( $keys[0] ) ) {
			return preg_match( '/&|\+|\/|\band\b/iu', $name ) ? 'two people' : ( 1 === count( $keys ) ? 'a first name' : 'a person' );
		}
		$plain = array_filter( $keys, static function ( $k ) use ( $nobody ) { return strlen( $k ) > 2 && self::is_word( $k ) && $nobody( $k ) && ! isset( self::set( 'NEVER' )[ $k ] ) && ! isset( self::set( 'TITLES' )[ $k ] ); } );
		return $plain ? 'has everyday words: ' . $quote( $plain ) : ( 1 === count( $keys ) ? 'one word, a person\'s or a firm\'s' : 'a name, a person\'s or a firm\'s' );
	}

	/**
	 * What an e-mail address says of a home or a business, never the address itself: a mail service everybody uses is named; of
	 * an address of their own, its ending and the words of firms and families in it; and the mailbox, where it is an office's.
	 *
	 * @param string[] $firms further words of firms, in the business's language.
	 * @param string[] $mail  further mail services everybody uses.
	 */
	public static function domain( array $who, array $firms = array(), array $mail = array() ): string {
		$email  = strtolower( trim( self::plain_text( $who['email'] ?? '' ) ) );
		$at     = strrpos( $email, '@' );
		$domain = false === $at ? '' : (string) preg_replace( '/[^a-z0-9.\-]/', '', substr( $email, $at + 1 ) );
		if ( '' === $domain ) {
			return '';
		}
		$box = (string) preg_replace( '/[^a-z]/', '', substr( $email, 0, $at ) );
		$box = isset( self::set( 'MAILBOXES' )[ $box ] ) ? ', mailbox "' . $box . '"' : '';
		if ( isset( self::set( 'MAIL' )[ $domain ] ) || in_array( $domain, $mail, true ) || preg_match( '/^(?:yahoo|hotmail|outlook|live|msn|icloud|gmx|aol)\.(?:com?\.)?[a-z]{2,3}$/', $domain ) ) {
			return 'a common mail service' . ( isset( self::set( 'MAIL' )[ $domain ] ) ? ' (' . strtok( $domain, '.' ) . ')' : '' ) . $box;
		}
		$labels = explode( '.', $domain );
		$end    = count( $labels ) > 1 ? array_pop( $labels ) : '';
		$words  = array_map( 'strval', array_keys( self::firms( $firms ) + array_fill_keys( array( 'family', 'residence', 'home', 'house' ), true ) ) );
		usort( $words, static function ( $a, $b ) { return strlen( $b ) - strlen( $a ); } ); // the longest first: "homes" before "home"
		$found = array();
		$own   = self::ready() ? array_filter( array_map( 'strval', array_keys( self::own_keys( $who ) ) ), static function ( $x ) { return strlen( $x ) > 2 && ( ! isset( self::set( 'FIRMS' )[ $x ] ) || self::a_name_too( $x ) ); } ) : array(); // "parkfamily" of a Sam Park is a family, no park
		foreach ( (array) preg_split( '/[.\-]/', implode( '.', $labels ), -1, PREG_SPLIT_NO_EMPTY ) as $part ) {
			$part = str_replace( $own, '.', $part );
			foreach ( $words as $w ) {
				$end_of = strlen( $w ) > 2 && strlen( $part ) > strlen( $w ) + 1 && substr( $part, -strlen( $w ) ) === $w && ( strlen( $w ) > 3 || in_array( $w, array( 'law', 'hoa', 'llc', 'inc', 'inn', 'spa', 'vet', 'gym', 'tax', 'bar' ), true ) );
				if ( $part === $w || ( strlen( $w ) > 2 && trim( $part, '.' ) === $w ) || $end_of || ( strlen( $w ) > 4 && false !== strpos( $part, $w ) ) ) {
					$found[] = $w;
					$part    = str_replace( $w, '.', $part ); // the rest of it is nobody's business
				}
			}
		}
		return 'their own' . ( preg_match( '/^[a-z]{2,6}$/', $end ) ? ', .' . $end : '' ) . ( $found ? ', with "' . implode( '", "', array_slice( array_unique( $found ), 0, 3 ) ) . '" in it' : '' ) . $box;
	}

	/**
	 * What was done, from an invoice's line names joined with ";" or line breaks, without the lines about where or who, and nobody
	 * in it. Cut to $max letters after that.
	 */
	public static function work( $lines, array $who, int $max ): string {
		$t = trim( wp_strip_all_tags( self::plain_text( $lines ) ) );
		if ( ! self::ready() ) {
			return '' === $t ? '' : self::GONE;
		}
		$keep = array_filter( (array) preg_split( '/\s*(?:;|\n)\s*/u', $t, -1, PREG_SPLIT_NO_EMPTY ), static function ( $row ) {
			return ! self::where_or_who( (string) preg_replace( '/^\(?\d+(?:\.\d+)?\)?[ \t]*(?:x[ \t]*)?(?![\d.\-–])/u', '', (string) $row ) );
		} );
		$t = trim( (string) preg_replace( '/\s+/u', ' ', self::clean( implode( '; ', $keep ), $who ) ) );
		return mb_strlen( $t ) > $max ? (string) preg_replace( '/\s+\S*$/u', '', mb_substr( $t, 0, $max ) ) : $t;
	}

	/**
	 * May these words of an answer stand where a customer reads them: nobody in them, whether by the lists or by $who? A word
	 * no list has is taken for a name only where the business writes English; in another language it says nothing.
	 */
	public static function names_nobody( string $text, array $who = array() ): bool {
		$t = trim( self::plain_text( $text ) );
		if ( ! self::ready() || preg_match( '/\[[^\]]*\]|⟦/u', $t ) ) {
			return false;
		}
		if ( 0 === strpos( function_exists( 'get_locale' ) ? (string) get_locale() : 'en', 'en' ) ) {
			return self::clean( $t, $who ) === $t;
		}
		$own = self::own_keys( $who );
		foreach ( self::tokens( $t )['key'] as $k ) {
			if ( '' !== $k && ( isset( $own[ $k ] ) || ( isset( self::known_names()[ $k ] ) && ! self::is_word( $k ) ) ) ) {
				return false;
			}
		}
		return true;
	}
}
