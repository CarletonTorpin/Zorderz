<?php
/**
 * ZDZ_Contact_Reader: the phone numbers and street addresses in running text, however people write them.
 *
 * The customer-detail coder (ZDZ_Private) puts a code in the place of what this class finds, before words leave for a model;
 * the masker of "Ask chat about this" (ZDZ_Ask_Context::redact()) puts "[phone]" and "[address]" there. The same words are
 * what an estimate is made from, and what is hidden a model cannot count. So the class looks for two things at once: every way
 * a detail is written, and everything that only looks like one (a price, a size, a count, an item's number).
 *
 *   phones( $text, $fn )     "(555) 555 - 0142", "+15555550142", "555 5550142", "Phone:555-555-0142", {"phone":5555550142},
 *                            "555-555-0142 x12", "555-0142". Not "$300-1500", "500-1000 ft", "SKU 1001234567", a time stamp,
 *                            or three prices under each other.
 *   streets( $text, $fn )    a street by its own words: "1450 Oak St, Apt 12", "1450 Via Example", "88 Rue de l'Exemple",
 *                            "1450 Highway 78", "1450 Broadway", a P.O. box, a link to a map; and what a label or a word of
 *                            place says is one ("Address: 1450 Example", "she lives at 1450 example"). How other countries write
 *                            theirs ("14 rue Exemple", "Beispielweg 14") is ZDZ_Contact_Text::addresses()'s, which asks is_count().
 *   known( $text, $fn )      the street of a customer on the business's own list, in any spelling: "1450 oak", "1450 OAK ST".
 *                            Nothing is guessed: the number and every word of the name are the list's.
 *   around( $text, $fn )     a street that only the words around it tell: small letters, capitals, an everyday word at its end
 *                            ("1450 Oak Ridge, Springfield"), or none of its kind ("job at 1450 Oak tomorrow"). The loosest
 *                            rule, so a caller that hides names runs it after them: "10010 Sam Example, Springfield, IL 62704"
 *                            is a paper's number and a customer.
 *   contacts( $text, $phone, $street )   all of these for a caller that has signs of its own.
 *
 * $fn gets the text found and gives what stands there instead. $company: words the business wrote itself (a catalog, a
 * prompt). There only what is sure is read, and nothing over the end of a line: the next line is another row.
 *
 * WHAT THE BUSINESS SETS UP decides the rest; nothing here names a town, a product, or an area code:
 *   towns        the places of its territories and Business Profile and what its apps add (ZDZ_Outside_Ai::towns()), and the
 *                towns of its own customers. A town behind a number and a name says "street"; a town is never a street's name.
 *   what it      the words of its catalog, Price Book, and product words (ZDZ_Outside_Ai::trade()), its words for things
 *   sells        (catalog.yml vocabulary.things), and the numbers it writes a size with (vocabulary.size_numbers). A short form
 *                that is a street's word as well ("ct", "sq", "pl", "dr") is a thing only where the business lists it among its things;
 *                a phrase it lists ("plain ct", "street sign") is that thing whatever number stands in front. Empty by default.
 *   streets      the region's own street words (knowledge.yml addresses.street_first_words and .street_end_words).
 *   customers    the client list Estimates keeps for its search box, and the addresses the map already placed (TABLES).
 *   country      the postal code's shape; phones and addresses of other countries are ZDZ_Contact_Text's.
 * The lists of words in this class are ordinary English, of no trade more than of another.
 * Those lists are looked up word by word, never written into a pattern: a pattern holds 64 KB at most, and a business with
 * thousands of items would turn its own rule off.
 *
 * WHEN A PATTERN GIVES UP on a long text, the text is read again in pieces; a piece that cannot be read is given to $fn whole.
 * No word is lost, and nothing goes out unread. DIGITS OF OTHER SCRIPTS are read as 0 to 9 (ZDZ_Contact_Text::in_plain_digits()).
 *
 * NOT FOUND, because nothing says that it is one, and only of somebody who is no customer yet: a street without its kind, a
 * label, a word of place, a town, or a postal code ("1450 Example"), one without a number ("on Oak St"), a house of one or two
 * digits in small letters where its country writes longer ones; a phone number in words; and what is written on a picture.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zdz-contact-text.php';
require_once __DIR__ . '/class-zdz-private.php';   // its lists of days and of a firm's words

class ZDZ_Contact_Reader {

	/* ------------------------------------------------------------------ the words of a street */

	/** What a street's name ends with, written as a name ("Oak St"). The region adds its own (ZDZ_Sealed::street_end_words()). */
	const KINDS = 'st street ave avenue rd road dr drive ln lane ct court pl place way blvd boulevard cir circle ter terrace pkwy parkway hwy highway trl trail loop row glen pt point cv cove sq square strasse';

	/** ... in any letters ("1450 oak st", "1450 OAK ST"), where is_street() says that it is one. */
	const KINDS_ANY = 'st street str av ave avenue rd road dr drive ln lane ct court pl place way blvd blv boulevard cir circle ter terrace pkwy parkway hwy highway trl trail strasse';

	/** ... that are everyday words, too: a street only with a town behind it, a place in front, or a line of its own. */
	const KINDS_ALSO = 'run crest crescent cres view ridge hill hills grove landing walk path alley bend crossing xing heights hts garden gardens creek trace knoll knolls meadow meadows summit pass manor valley bluff bluffs lake lakes harbor harbour common commons village plaza park loop row glen pt point cv cove sq square ter mews';

	/**
	 * What stands in front of a street's name in French, Italian, Spanish, and Portuguese, on top of ZDZ_Sealed::street_first_words():
	 * the few that everybody there uses. A region's own ones belong in its Identity Pack (addresses.street_first_words).
	 */
	const FRONT = 'chemin impasse vicolo travessa praca alameda carretera';

	/** ... that English has as well: only with a capital ("12 Avenue Example", "1450 Avenue B"). */
	const FRONT_CAPITAL = 'avenue boulevard quai allee';

	/** ... or that mean something else in small letters: there only behind a word of place or in front of a town. */
	const FRONT_SOFT = 'via plaza corso';

	/** ... and what a street's name begins with where no street word is written ("1450 La Example"). */
	const FRONT_ALSO = 'el la las los le les';

	/** Small words in the middle of a street's name. */
	const LITTLE = 'de del la las los el y du des le les da do dos di della van von den der zum zur';

	/** What may come behind "via" that is no street: how something was sent, paid, or reached. */
	const VIA = 'e-mail email text texts phone fax mail post check cheque cash card credit debit ach wire zelle venmo paypal stripe square apple google facebook instagram yelp nextdoor ups fedex usps dhl freight truck ground air zoom web website online app link sms message messenger whatsapp chat quickbooks freshbooks visa mastercard amex discover docusign bank chase transfer bill billpay portal courier certified priority express overnight pdf dropbox airdrop referral youtube tiktok linkedin craigslist amazon ebay signal telegram imessage uber train bus car plane route hwy highway freeway the a an our your my his her their this that these us me him them it';

	/** Words that never stand in a street's name between its number and its kind: "450 dollars either way", "300 feet of road". */
	const NOT_IN_ONE = 'the of a an in on at to for or per each this that these those either any all both by with from is are was were be been has have had do did does will would can could should down up feet foot ft inch inches dollar dollars buck bucks percent mile miles yard yards minute minutes min mins hour hours hr hrs day days week weeks month months year years people person persons guest guests sq sf lf customer customers client clients homes houses job jobs estimate estimates invoice invoices quote quotes lead leads unit units piece pieces pcs dozen lb lbs pound pounds car cars gb mb tb kb mm cm m km am pm we you they he she it i our your my his her their its not so as if than then when where who which but because via into onto off out paid due total sold sales revenue order orders clicks impressions sessions users visitor visitors visits reviews postcard postcards flyer flyers addresses stops households followers subscribers google';

	/** ... nor where a name without a kind is read ("at 1030 tomorrow", "located at 250 x 80"). */
	const NOR_THERE = 'x by plus about approx and tomorrow today tonight yesterday sharp ish before after until till again instead now already sometime morning afternoon evening night noon call called calls please thanks thank sorry just only still there here city zip state county gate code phone cell tel email apt ste suite bring start starts between let lets tax taxes thx ty ok okay yes no hi hey hello fyi btw asap eta zoom teams need needs want wants cash check card deposit balance including incl excluding less minus net gross max min appt appointment meeting lunch dpi hz khz fps msrp pst pdt pt utc gmt';

	/** Everyday words that end like a street, by the word in front: "takes place", "a hard drive", "one way", "small claims court". */
	const NO_STREET = array(
		'drive'   => 'hard test flash thumb usb disk will must lets long blood food whole wheel',
		'place'   => 'take takes took taken taking first second third last same right no one some every another work',
		'way'     => 'one two three four half right wrong same other only no some every went go goes going long best better easy easier cheapest cheaper under either hall',
		'court'   => 'basketball pickle pickleball volleyball tennis sport sports claims supreme superior district food traffic',
		'circle'  => 'half quarter full inner outer traffic',
		'road'    => 'side off long whole open',
		'street'  => 'side whole cross',
		'terrace' => 'roof front back',
	);

	/** Short kinds, and the word each one is. */
	const SHORT = array( 'dr' => 'drive', 'pl' => 'place', 'ct' => 'court', 'cir' => 'circle', 'rd' => 'road', 'st' => 'street', 'ter' => 'terrace', 'ave' => 'avenue', 'sq' => 'square', 'pt' => 'point', 'ln' => 'lane' );

	/** Kinds that mean something else beside a thing: "ct" a count, "sq" a square, "rd" round, "pt" a pint or a part. */
	const TWO_MEANINGS = 'ct court rd ln sq square pt point cir circle loop row';

	/* ------------------------------------------------------------------ the words of what is sold, counted, and measured */

	/** What no street is called for, of any trade: "2 Half Circle", "46 Table Sq". The business's words for things come on top. */
	const SHAPES = 'half quarter full single double triple oval folding wooden plastic metal steel table tables chair chairs shelf shelves lamp lamps sign signs planter planters fence fences cabinet cabinets curtain curtains rug rugs shirt shirts cake cakes door doors window windows';

	/** What there are many of in a box or on a truck: no street has such a name ("100 Black Plates Ct"). */
	const ITEMS = 'tables chairs shelves benches desks beds sofas cabinets drawers lamps bulbs shades signs banners posters stickers labels cards flyers planters pots shrubs seedlings fences posts pickets boards planks studs beams bricks tiles pavers shingles stones shirts hats shoes jackets bags towels rugs curtains blinds cushions napkins cakes cookies loaves rolls trays plates cups bottles boxes crates bins sheets pipes hoses faucets valves filters fans tires screws bolts nuts nails hooks knobs frames panels doors windows parts pieces units sets pairs kits';

	/** ... one of which is a street's name as well: "77 Post Row". */
	const NAMES_TOO = 'post gate stone brick beam shade board bench card pot';

	/** What is said of a thing, or done with it. */
	const LOOKS = 'one two three four five six seven eight nine ten top center round white black brown tan silver gray grey beige ivory cream clear dark light square small medium large extra xl wide tall long short standard custom heavy plain solid printed painted folded new used and x in ft no w with left right front back side rear main kitchen laundry pantry bath bathroom bedroom price labor gauge watt amp volt ply pack count grade each per pn sku item items width height qty replacement install installs installed installation repair repairs repaired service warranty measure measured cash check deposit paid balance';

	/** Of these, what stands at a street's head as well: "job at 1450 Main tomorrow". */
	const LOOKS_AND_STREETS = 'main center front side long short';

	/** Of these, what is counted by the hundred, and what no house has: "1450 pine st windows" is an address, "1200 pine st studs" is an order. */
	const BY_THE_HUNDRED = 'bulbs banners posters stickers labels cards flyers pots shrubs seedlings pickets boards planks studs beams bricks tiles pavers shingles shakes stones shirts hats jackets bags towels cushions napkins cakes cookies loaves rolls trays plates cups glasses flutes bottles boxes crates sheets screws bolts nuts nails hooks';

	/** Colors, and what things are made of. Streets are called for them too, so they say something only in small letters and in front of these: "1200 pine st studs". */
	const COLORS  = 'blue yellow green red orange pink purple gold navy olive teal burgundy bronze';
	const MADE_OF = 'oak pine cedar elm maple birch walnut cherry ash spruce fir teak bamboo brass copper iron steel stone slate marble granite brick clay concrete glass paper canvas cotton linen wool silk leather mulch gravel sand';

	/** What a street word makes with the thing behind it: "1200 blue street signs", "500 Custom Street Signs". */
	const PAIRS = array(
		'street' => 'signs lamps lights maps',
		'road'   => 'signs cones maps barriers',
		'lane'   => 'markers dividers signs',
		'trail'  => 'signs maps markers',
		'court'  => 'shoes markers',
		'drive'  => 'belts units',
		'place'  => 'mats cards settings',
		'way'    => 'signs',
	);

	/** Small words that end like many of a thing: what is done, and what is said of a house ("12 White Cir needs 2 lamps", "12 White Cir photos"). */
	const NO_MANY = 'photos pictures keys tenants owners neighbors renters guests notes estimates quotes invoices bills repairs measurements plans gutters floors units rooms walls needs wants calls says likes gets comes goes lives works starts looks takes asks pays plus does this always sometimes perhaps unless plans hopes thinks knows opens closes ends begins faces sits stands belongs leaves arrives expects prefers requests makes keeps thanks yes across towards upstairs downstairs outdoors indoors afterwards besides apts stairs steps address';

	/** Names that end like many of a thing and are places: "she lives at 1450 twin pines". */
	const PLACES_IN_MANY = 'hills heights gardens meadows springs falls acres woods pines oaks knolls bluffs commons lakes shores estates farms fields villas pointes';

	/** Street words that are a shape as often: behind a color, up to three digits count many of anything ("12 Black Circle vents"). */
	const ROUND = 'square sq circle cir';

	/** What a house has: "14 Forest View windows" is an address, "14 Forest View tiles" is an order. */
	const HOUSE_HAS = 'doors windows fences gates curtains blinds shades cabinets lights lamps';

	/** What a number may count or measure: "500-1000 ft" and "750-1000 lumens" are no phone numbers. */
	const MEASURED = 'ft|feet|foot|in|inch(?:es)?|sq(?:\.?\s?ft)?|sf|lf|mm|cm|m|kg|g|ml|miles?|yards?|lbs?|pounds?|oz|gal(?:lons?)?|btus?|psi|rpm|watts?|amps?|volts?|lumens?|pcs|pieces?|units?|percent|%|dollars?|bucks|usd|hours?|hrs?|minutes?|mins?|days?|weeks?|months?|years?|people|guests?|customers?|clients?|homes|houses|jobs?|leads?|orders?|a\s+(?:day|week|month|year|piece)|per|each|depending';

	/** ... of these, the ones that are no everyday word: "call 555-4142 in the morning" is a phone number. */
	const MEASURED_SURELY = 'ft|feet|sq|sf|lf|mm|cm|kg|ml|lbs?|pounds?|oz|gal|btus?|psi|rpm|watts?|amps?|volts?|lumens?|pcs|pieces|percent|%';

	/* ------------------------------------------------------------------ the words in front of a number */

	/** Whose number it is, an item's or somebody's paper's, whose name is no everyday word. */
	const ITEM_NOS  = 'sku|upc|ean|asin|isbn|part|pn|p\/n|model|serial|s\/n|items?|stock|style|tracking|apn|vin|' . ZDZ_Contact_Text::ITEM;
	const PAPER_NOS = 'r[eé]f(?:[eé]rence|erencia|erentie|erenz)?|conf(?:irmation)?|rma|id|lic';

	/** ... whose name is one ("in case 555-0142 is busy"): only with a "#", a colon, or "number" behind it. */
	const NAMED_NOS = 'account|acct|claim|policy|permit|warranty|licen[cs]e|bond|contract|check|batch|case|ticket|transaction|orders?|po';

	/** ... and the business's own papers: behind their names, what could be dialed is a phone number ("needs estimate 5555550142"). */
	const OUR_NOS   = 'invoices?|inv|estimates?|est|quotes?|customer|client|lead|job|project';

	/** A field that holds an address: "Address:", {"p_street":", "billing_address": ". */
	const LABEL = '/(?<!\p{L})(?:(?:street|mailing|billing|service|site|job|property|home|shipping|customer)[ _]?)?(?:address|addr|street|adresse|anschrift|direcci[oó]n|domicilio|indirizzo|endere[cç]o)(?:[ _]?(?:line|raw)?[ _]?1?)?[\\\\"\'’.]{0,3}[^\S\n]{0,2}[:=][^\S\n]{0,2}[\\\\"\'’]{0,3}$/iuD';

	/** Counts of visits and clicks: a table of them is full of numbers that look like phones. */
	const VISITS = 'clicks?|impr(?:essions)?|users?|sessions?|views?|visit(?:or)?s?|leads?|calls|conv(?:ersions)?';

	/* ------------------------------------------------------------------ patterns */

	/** A number of up to six digits with a word, or a second number, right behind it. */
	const NUMBER = '/(?<!' . ZDZ_Contact_Text::LETTER . ')(?<!\p{N})(?<![\p{L}\p{N}]_)\d{1,6}(?![\p{N}_])(?=(?:-?[A-Za-z]|\s?½|\s1\\\\{0,3}\/2)?,?\s{1,4}(?:[\p{L}]|\d{1,3}(?i:st|nd|rd|th)\b)|\s?(?:\\\\{0,3}\/|[&\-–]|and|y)\s?\d{3,6}(?!\d))/u';

	const WORD = '/\G(\s+)((?:[dlDL][\'’])?\p{L}[\p{L}\p{M}\'’\-]*+|\d{1,3}(?i:st|nd|rd|th)(?![\p{L}\p{N}]))(\.(?!\d))?/u';

	/** "Unit 3" behind a street, also "Bldg 3 Apt B12"; not the "space 36 x 80" of a measurement, nor "Room 1: 24 x 36". */
	const UNIT = '(?:[^\S\n]*#[^\S\n]*(?=\d|[A-Za-z]\b|[A-Za-z]{1,3}-?\d)[\w\-]+|(?:,?\s*(?i:apt|apartment|apartamento|appartement|appt|unit|ste|suite|flat|wohnung|whg|depto|piso)(?!\p{L})\.?\s*#?\s*(?=\d|[A-Za-z]\b|[A-Za-z]{1,3}-?\d|[A-Z]{2}\b|(?i:one|two|three|four|five|six|seven|eight|nine|ten)\b)|,?[^\S\n]*\b(?i:space|bldg|building|lot|trailer|slip)\b\.?\s*#?\s*(?=\d|[A-Z]\b|[A-Z]{1,2}-?\d))[\w\-]++(?!"?[^\S\n]*[x×][^\S\n]*\d)|,?[^\S\n]*\b(?i:room|rm|floor|fl)\b\.?[^\S\n]*#?\d+[A-Za-z]?(?=[^\S\n]*(?:$|\n|\.(?!\d)|[,;|")][^\S\n]*+(?!\d)))|,[^\S\n]*#[^\S\n]*[\w\-]++(?=[^\S\n]*(?:[,;|")\n]|\.(?!\d)|$))){0,3}';

	/** A direction behind a street, not the "West" of "West side" or the "S" of "S bedroom". */
	const NSEW = '(?:[^\S\n]+(?:N[EW]?|S[EW]?|[EW]|North|South|East|West)\b\.?(?![^\S\n]*[:=]?[^\S\n]*(?:\d|(?i:side|wall|facing|window|door|bed|bath|room|rm\b|patio|yard|kitchen|garage|entr|office|living|dining|corner|end\b|wing|unit|balcony|deck|porch|park))))?';

	/** The postal code, by the business's country; five digits where nothing is said. */
	const POSTAL = array(
		'US' => '\d{5}(?:-\d{4})?|[A-Za-z]\d[A-Za-z][ ]?\d[A-Za-z]\d',
		'CA' => '[A-Za-z]\d[A-Za-z][ ]?\d[A-Za-z]\d|\d{5}(?:-\d{4})?',
		'GB' => '[A-Za-z]{1,2}\d[A-Za-z\d]?[ ]?\d[A-Za-z]{2}',
		'IE' => '[AC-FHKNPRTV-Y]\d[\dW][ ]?[\dAC-FHKNPRTV-Y]{4}',
		'NL' => '[1-9]\d{3}[ ]?[A-Z]{2}',
		'PL' => '\d{2}-\d{3}',
		'PT' => '\d{4}-\d{3}',
		'BR' => '\d{5}-?\d{3}',
		'JP' => '\d{3}-\d{4}',
		'SE' => '\d{3}[ ]?\d{2}', 'CZ' => '\d{3}[ ]?\d{2}', 'SK' => '\d{3}[ ]?\d{2}', 'GR' => '\d{3}[ ]?\d{2}',
		'IN' => '\d{3}[ ]?\d{3}', 'CN' => '\d{6}', 'RU' => '\d{6}', 'RO' => '\d{6}', 'SG' => '\d{6}', 'CO' => '\d{6}',
	);

	/** ... and where it has four digits, as a year or a price has: only with a town behind it. */
	const POSTAL_4 = 'AU NZ AT CH BE DK NO HU ZA LU BG SI GE';

	/* ------------------------------------------------------------------ this site's lists */

	/**
	 * Where the business keeps its customers' streets: table (without the prefix) => its columns. street: read for a number and
	 * a name; town, postal, phones: optional; id and changed: how a new or changed row is noticed. A table that is not there
	 * rests. Filter: zdz_private_street_tables.
	 */
	const TABLES = array(
		'zest_client_index' => array( 'street' => array( 'p_street', 'p_street2' ), 'town' => 'p_city', 'postal' => 'p_code', 'phones' => array( 'mob_phone', 'home_phone', 'bus_phone' ), 'id' => 'client_id', 'changed' => 'fb_updated' ),
		'zdz_places'        => array( 'street' => array( 'address_raw' ), 'id' => 'id' ),
	);

	/** What was read of them, kept 12 hours on this server: no name and no id is in it. */
	const KEPT = 'zdz_private_streets_v1';

	/** @var array what was read in this request: word sets, the site's lists, patterns */
	private static $memo = array();

	/** @var array|null the customers' streets, towns, postal codes, and area codes (customers()) */
	private static $customers = null;

	/** @var bool the business's own text (a prompt, a catalog) is read: nothing its customers' list says counts, so that a cached prompt keeps its bytes when a customer is added */
	private static $own_text = false;

	/** What $read() gives, with or without the customers' list. */
	public static function as_own_text( bool $own, callable $read ) {
		$was            = self::$own_text;
		self::$own_text = $own;
		try {
			return $read();
		} finally {
			self::$own_text = $was;
		}
	}

	/** Read the business's word lists again (a setting changed; a new request); $all: its customers' streets too. */
	public static function flush( bool $all = false ): void {
		self::$memo = array();
		if ( $all ) {
			self::$customers = null;
		}
	}

	/** One of the word lists of this class as a set: [ word => true ], accents folded. */
	private static function set( string $list ): array {
		static $sets = array();
		if ( ! isset( $sets[ $list ] ) ) {
			$sets[ $list ] = array();
			foreach ( explode( ' ', (string) constant( __CLASS__ . '::' . $list ) ) as $w ) {
				$sets[ $list ][ self::key( $w ) ] = true;
			}
		}
		return $sets[ $list ];
	}

	/** A word as a key: small letters, accents folded, without apostrophes: "O’Example" and "OEXAMPLE" are one. */
	public static function key( string $w ): string {
		if ( ! preg_match( '/[^\x00-\x7F]/', $w ) ) {
			return strtolower( str_replace( "'", '', $w ) );
		}
		$w = str_replace( array( "'", '’' ), '', $w );
		if ( function_exists( 'remove_accents' ) ) {
			$w = remove_accents( $w );
		}
		return strtr( mb_strtolower( $w, 'UTF-8' ), array( 'ß' => 'ss', 'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'ç' => 'c', 'ü' => 'u', 'ö' => 'o', 'ä' => 'a' ) );
	}

	/** What the business sells, in single words: goods, and of these the things nothing is called for; and what it lists as one phrase ("street sign"). */
	private static function trade(): array {
		if ( isset( self::$memo['trade'] ) ) {
			return self::$memo['trade'];
		}
		self::$memo['trade'] = array( 'goods' => array(), 'things' => array(), 'phrases' => array() );   // (whoever asks while it is read)
		$goods   = array();
		$things  = array();
		$phrases = array();
		if ( class_exists( 'ZDZ_Outside_Ai' ) ) {
			try {
				$goods = ZDZ_Outside_Ai::trade();
			} catch ( Throwable $e ) {
				$goods = array();   // fewer words are known, so more is hidden
			}
		}
		if ( class_exists( 'ZDZ_Private' ) ) {
			$goods += ZDZ_Private::plain_words();
		}
		if ( class_exists( 'ZDZ_Sealed' ) && function_exists( 'get_option' ) ) {
			$list = get_option( ZDZ_Sealed::TRADE_WORDS_OPT, array() );
			$list = function_exists( 'apply_filters' ) ? apply_filters( 'zdz_sealed_trade_words', is_array( $list ) ? $list : array() ) : $list;
			foreach ( ZDZ_Sealed::clean_words( $list ) as $line ) {   // "floor lamp": a lamp is the thing
				$w = explode( ' ', $line );
				$goods += array_fill_keys( $w, true );
				$things[ self::one_of( (string) end( $w ) ) ] = true;
				$w[ count( $w ) - 1 ] = self::one_of( (string) end( $w ) );
				if ( count( $w ) > 1 ) {
					$phrases[ implode( ' ', $w ) ] = true;
				}
			}
		}
		return self::$memo['trade'] = array( 'goods' => $goods, 'things' => $things, 'phrases' => $phrases );
	}

	/** "shelves" and "lamps" as "shelf" and "lamp", near enough to look a word up. */
	private static function one_of( string $w ): string {
		return strlen( $w ) > 3 && 's' === substr( $w, -1 ) && 'ss' !== substr( $w, -2 ) ? substr( $w, 0, -1 ) : $w;
	}

	private static function is_thing( string $k ): bool {
		return isset( self::set( 'SHAPES' )[ $k ] ) || isset( self::set( 'ITEMS' )[ $k ] ) || ( isset( self::set( 'ITEMS' )[ $k . 's' ] ) && ! isset( self::set( 'NAMES_TOO' )[ $k ] ) ) || isset( self::trade()['things'][ self::one_of( $k ) ] );
	}

	/** Many of a thing: "corners", "lamps". */
	private static function is_many_of_it( string $k ): bool {
		return isset( self::set( 'ITEMS' )[ $k ] ) || ( self::one_of( $k ) !== $k && isset( self::trade()['things'][ self::one_of( $k ) ] ) );
	}

	/** One word of what is sold, or said of it. $no_street: but not "main" or "front", which streets are called for. */
	private static function is_sold( string $k, bool $no_street = false ): bool {
		if ( $no_street && isset( self::set( 'LOOKS_AND_STREETS' )[ $k ] ) ) {
			return false;
		}
		if ( isset( self::set( 'LOOKS' )[ $k ] ) || self::is_thing( $k ) ) {
			return true;
		}
		$goods = self::trade()['goods'];
		if ( isset( $goods[ $k ] ) || isset( $goods[ self::one_of( $k ) ] ) || isset( $goods[ $k . 's' ] ) ) {
			return true;
		}
		return false !== strpos( $k, '-' ) && ! array_filter( explode( '-', $k ), static function ( $x ) { return '' !== $x && ! self::is_sold( $x ); } );
	}

	/** ... and a thing itself, not only what is said of one. */
	private static function is_goods( string $k ): bool {
		return self::is_sold( $k ) && ! isset( self::set( 'LOOKS' )[ $k ] );
	}

	/** Does the business list this street word among its own things, as a short form of one ("ct", "sq", "dr")? */
	private static function is_own_short( string $k ): bool {
		return isset( self::trade()['things'][ self::one_of( $k ) ] );
	}

	/** Do these words end with a phrase the business lists as one thing ("plain ct", "street signs")? */
	private static function is_own_phrase( array $keys ): bool {
		$own = self::trade()['phrases'];
		$k   = count( $keys ) - 1;
		if ( ! $own || $k < 1 ) {
			return false;
		}
		$said = self::one_of( (string) $keys[ $k ] );
		for ( $i = $k - 1; $i >= 0 && $i > $k - 4; $i-- ) {
			$said = $keys[ $i ] . ' ' . $said;
			if ( isset( $own[ $said ] ) ) {
				return true;
			}
		}
		return false;
	}

	/** Is every one of these words the business's own, or many of a thing? */
	public static function is_ware( string $words ): bool {
		$goods = self::trade()['goods'];
		foreach ( preg_split( '/[^\p{L}\p{N}\'’\-]+/u', $words, -1, PREG_SPLIT_NO_EMPTY ) ?: array( '' ) as $w ) {
			$k = self::key( $w );
			if ( ! isset( $goods[ $k ] ) && ! isset( $goods[ self::one_of( $k ) ] ) && ! isset( self::trade()['things'][ self::one_of( $k ) ] ) && ! isset( self::set( 'ITEMS' )[ $k ] ) ) {
				return false;
			}
		}
		return true;
	}

	/** Is this word (as words() gives it) many of a thing: a known one, or, in small letters, any that ends like one ("studs")? */
	private static function is_many_next( array $w ): bool {
		return self::is_many_of_it( $w[1] ) || ( ! $w[6] && 1 === preg_match( '/^\p{Ll}{2,}[^\P{Ll}usi]s$/u', $w[0] ) && ! isset( self::set( 'NO_MANY' )[ $w[1] ] ) );
	}

	/**
	 * Is what stands behind a street word many of a thing, so that the number $no in front counts it: "1200 pine st studs", "500
	 * custom street signs"? $name: the keys in front of the street word $kind. $next: the word behind it, as words() gives it.
	 * $small: the name is in small letters. $loose: the street word is an everyday word in its country ("2 Garden Walk benches").
	 * An order has a round number (50, 1200), a house seldom.
	 *
	 * Streets are called Oak, Main, and White more than anything else, so a name of a color or a material is not enough: written as
	 * a name it is a street ("1450 Oak St windows"), and so it is in front of what a house has or what is said of it ("1450 pine st
	 * windows", "1450 elm st photos"). In doubt the address goes, and the business can list the thing (vocabulary.things).
	 */
	private static function counts( string $no, array $name, string $kind, array $next, bool $small, bool $loose = false ): bool {
		if ( ! $next || $next[0][5] ) {
			return false;
		}
		$many  = $next[0][1];
		$plain = $name && ! array_filter( $name, static function ( $k ) {   // every word of it is said of things, too
			return ! self::is_sold( $k, true ) && ! isset( self::set( 'COLORS' )[ $k ] ) && ! isset( self::set( 'MADE_OF' )[ $k ] );
		} );
		$color = $plain && ! array_filter( $name, static function ( $k ) { return isset( self::set( 'MADE_OF' )[ $k ] ); } );   // ... and of no street as often as of "Oak"
		$round = 0 === (int) $no % 50;
		if ( self::is_own_phrase( array( $kind, $many ) ) || ( $color && isset( self::set( 'ROUND' )[ $kind ] ) && ( strlen( $no ) < 3 ? self::is_many_next( $next[0] ) : strlen( $no ) < 4 && $round && self::is_many_of_it( $many ) ) )
			|| ( $loose && ctype_digit( $no ) && strlen( $no ) < 4 && self::is_many_of_it( $many ) && ( 'green' === $kind || ( ! isset( self::set( 'HOUSE_HAS' )[ $many ] ) && ! isset( self::set( 'ROUND' )[ $kind ] ) ) ) ) ) {
			return true;
		}
		if ( in_array( $many, explode( ' ', self::PAIRS[ $kind ] ?? '' ), true ) ) {
			return $color && ( $small || $next[0][6] );   // "500 Custom Street Signs", not "1450 White Street signs" or "14 oak street signs"
		}
		return $small && $plain && $round && isset( self::set( 'BY_THE_HUNDRED' )[ $many ] ) && in_array( $kind, array( '', 'st', 'pl', 'ct', 'sq', 'pt' ), true );
	}

	/** A size as the trade writes it, a width and a height run together ("1224"): catalog.yml vocabulary.size_numbers. */
	private static function is_size( string $number ): bool {
		if ( ! isset( self::$memo['sizes'] ) ) {
			self::$memo['sizes'] = array();
			if ( class_exists( 'ZDZ_Sealed' ) && function_exists( 'get_option' ) ) {
				$rows = get_option( ZDZ_Sealed::SIZE_NUMBERS_OPT, array() );
				foreach ( ZDZ_Sealed::clean_size_numbers( function_exists( 'apply_filters' ) ? apply_filters( 'zdz_sealed_size_numbers', $rows ) : $rows ) as $r ) {
					if ( '' === $r['after'] ) {
						self::$memo['sizes'][] = '/^(?:' . $r['digits'] . ')$/D';
					}
				}
			}
		}
		foreach ( self::$memo['sizes'] as $re ) {
			if ( 1 === preg_match( $re, $number ) ) {
				return true;
			}
		}
		return false;
	}

	/** The number of a house, not a size ("36", "1224") or a count. */
	private static function is_house( string $number ): bool {
		return strlen( $number ) > 3 && ! self::is_size( $number );
	}

	/** Towns, each word a key: first word => the towns that begin with it, longest first. */
	private static function towns(): array {
		$key = 'towns:' . (int) self::$own_text;
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}
		self::$memo[ $key ] = array();
		$list                = self::customers()['towns'];
		if ( class_exists( 'ZDZ_Outside_Ai' ) ) {
			try {
				$list += ZDZ_Outside_Ai::towns();
			} catch ( Throwable $e ) {
				unset( $e );   // no list: a street is found by its other signs
			}
		}
		$region = self::region();
		$list  += strlen( $region ) > 2 ? array( $region => true ) : array();   // "Illinois" ends a street as a town does; "IL": town_at()
		$out = array();
		foreach ( $list as $town => $x ) {
			$w = self::town_words( (string) $town );
			if ( $w ) {
				$out[ $w[0] ][ implode( ' ', $w ) ] = count( $w );
			}
		}
		foreach ( $out as $first => $same ) {
			arsort( $same );
			$out[ $first ] = $same;
		}
		return self::$memo[ $key ] = $out;
	}

	/** The words of a town's name, or none when it cannot be one ("12 Oak St", "today"). */
	private static function town_words( string $town ): array {
		$w = preg_split( '/[\s\-]+/u', trim( self::key( $town ), " .,\t\n" ), -1, PREG_SPLIT_NO_EMPTY );
		$w = is_array( $w ) ? array_map( static function ( $x ) { return trim( $x, '.,' ); }, $w ) : array();
		if ( ! $w || count( $w ) > 4 || preg_match( '/\d/', implode( '', $w ) ) || strlen( implode( '', $w ) ) < 2 ) {
			return array();
		}
		if ( 1 === count( $w ) && ( isset( self::set( 'NOT_IN_ONE' )[ $w[0] ] ) || isset( self::set( 'NOR_THERE' )[ $w[0] ] ) || in_array( $w[0], ZDZ_Private::CALENDAR, true ) ) ) {
			return array();
		}
		$last = (string) end( $w );
		return count( $w ) > 1 && isset( self::set( 'KINDS_ANY' )[ $last ] ) && 'court' !== $last && 'place' !== $last ? array() : $w;   // "Oak St" typed where the town goes
	}

	/** The business's own region as its address has it ("IL", "Illinois"), or ''. */
	private static function region(): string {
		if ( ! isset( self::$memo['region'] ) ) {
			$r = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::get( 'contact.address.region', '' ) : '';
			self::$memo['region'] = is_scalar( $r ) ? trim( (string) $r ) : '';
		}
		return self::$memo['region'];
	}

	/** How many words from word $i on are a town, or the region (0: none). */
	private static function town_at( array $t, int $i ): int {
		if ( ! isset( $t[ $i ] ) ) {
			return 0;
		}
		$towns = self::towns();
		$k     = $t[ $i ][1];
		if ( 2 === strlen( $k ) && $t[ $i ][0] === self::region() && ctype_upper( $t[ $i ][0] ) ) {
			return 1;   // in capitals only: "OR", "ME", and "LA" are regions, "or", "me", and "La" are words
		}
		if ( ! isset( $towns[ $k ] ) ) {
			return 0;
		}
		foreach ( $towns[ $k ] as $town => $n ) {
			$said = $k;
			for ( $j = 1; $j < $n && isset( $t[ $i + $j ] ); $j++ ) {
				$said .= ' ' . $t[ $i + $j ][1];
			}
			if ( $said === $town ) {
				return $n;
			}
		}
		return 0;
	}

	/** Street words in front of a name: first word => word lists, longest first, from Core and the region. */
	private static function fronts(): array {
		if ( isset( self::$memo['fronts'] ) ) {
			return self::$memo['fronts'];
		}
		$list = explode( ' ', self::FRONT );
		if ( class_exists( 'ZDZ_Sealed' ) ) {
			$list = array_merge( $list, ZDZ_Sealed::street_first_words() );
		}
		$out = array();
		foreach ( $list as $w ) {
			$w = explode( ' ', self::key( (string) $w ) );
			$out[ $w[0] ][ implode( ' ', $w ) ] = count( $w );
		}
		foreach ( $out as $k => $same ) {
			arsort( $same );
			$out[ $k ] = $same;
		}
		return self::$memo['fronts'] = $out;
	}

	/** The region's own endings, as keys. */
	private static function ends(): array {
		if ( ! isset( self::$memo['ends'] ) ) {
			self::$memo['ends'] = class_exists( 'ZDZ_Sealed' ) ? array_fill_keys( array_map( array( __CLASS__, 'key' ), ZDZ_Sealed::street_end_words() ), true ) : array();
		}
		return self::$memo['ends'];
	}

	/** This country's postal code as a piece of a pattern. $town: a town stands beside it, so four digits are enough. */
	private static function postal( bool $town = false ): string {
		if ( ! isset( self::$memo['postal'] ) ) {
			$c = ZDZ_Contact_Text::country();
			$c = '' === $c || in_array( $c, ZDZ_Contact_Text::NORTH_AMERICA, true ) ? ( 'CA' === $c ? 'CA' : 'US' ) : $c;
			self::$memo['postal'] = in_array( $c, explode( ' ', self::POSTAL_4 ), true ) ? array( '\d{4}(?=[ ]+\p{Lu})', '\d{4}' ) : array_fill( 0, 2, self::POSTAL[ $c ] ?? '\d{5}' );
		}
		return self::$memo['postal'][ (int) $town ];
	}

	/**
	 * A postal code that stands there. In Great Britain, Ireland, and the Netherlands it names a few homes, so ZDZ_Contact_Text has
	 * put a code in its place already: then the words end behind the comma or the blank in front of it.
	 */
	private static function postal_there(): string {
		return '(?:(?:' . self::postal( true ) . ')(?![\p{L}\p{N}])' . ( in_array( ZDZ_Contact_Text::country(), array( 'GB', 'IE', 'NL' ), true ) ? '|(?<=[, ])$' : '' ) . ')';
	}

	/* ------------------------------------------------------------------ the customers the business has */

	/**
	 * What the business's own lists of customers say of streets (TABLES), read once and kept 12 hours, made anew as soon as a
	 * row is added or changed:
	 *   at      house number => the names of its streets, one in a line, in small letters and without the kind behind them
	 *   towns   town => true;  postal  the first three signs of their postal codes => true;  areas  their phones' area codes
	 *   lands   the countries their postal codes name by their letters (ZDZ_Contact_Text::land_of())
	 *
	 * @return array{at:array<int,string>,towns:array<string,bool>,postal:array<string,bool>,areas:string[],lands:string[]}
	 */
	public static function customers(): array {
		if ( self::$own_text ) {
			return array( 'at' => array(), 'towns' => array(), 'postal' => array(), 'areas' => array(), 'lands' => array() );
		}
		if ( null !== self::$customers ) {
			return self::$customers;
		}
		self::$customers = array( 'at' => array(), 'towns' => array(), 'postal' => array(), 'areas' => array(), 'lands' => array() );
		$own             = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::get( 'contact.address.postal', '' ) : '';
		if ( is_scalar( $own ) && strlen( trim( (string) $own ) ) >= 4 ) {
			self::$customers['postal'][ strtolower( substr( trim( (string) $own ), 0, 3 ) ) ] = true;
		}
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'get_results' ) || ! function_exists( 'get_transient' ) ) {
			return self::$customers;
		}
		$tables = self::tables( $wpdb );
		if ( ! $tables ) {
			return self::$customers;
		}
		$sig = '1';
		foreach ( $tables as $t => $c ) {
			$newest = "SELECT COUNT(*) AS n, MAX({$c['id']}) AS id" . ( '' !== $c['changed'] ? ", MAX({$c['changed']}) AS changed" : ", '' AS changed" ) . " FROM {$t}";
			$row    = $wpdb->get_results( $newest, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and columns are checked names (tables())
			$row    = is_array( $row ) && isset( $row[0] ) ? (array) $row[0] : array();
			$sig   .= '|' . ( $row['n'] ?? '' ) . ':' . ( $row['id'] ?? '' ) . ':' . ( $row['changed'] ?? '' );
		}
		$kept = get_transient( self::KEPT );
		if ( is_array( $kept ) && $sig === ( $kept['sig'] ?? '' ) && is_array( $kept['at'] ?? null ) && is_array( $kept['towns'] ?? null ) && is_array( $kept['postal'] ?? null ) && is_array( $kept['areas'] ?? null ) && is_array( $kept['lands'] ?? null ) ) {
			return self::$customers = array_intersect_key( $kept, self::$customers );
		}
		$out   = self::$customers;
		$areas = array();
		$lands = array();
		$whole = true;
		foreach ( $tables as $t => $c ) {
			$cols = array_filter( array_merge( $c['street'], array( $c['town'], $c['postal'] ), $c['phones'] ) );
			$rows = $wpdb->get_results( 'SELECT ' . implode( ', ', $cols ) . " FROM {$t} ORDER BY {$c['id']} DESC LIMIT 60000", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and columns are checked names (tables())
			if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				error_log( "Zorderz: the customers' streets could not be read from {$t} (" . ( $wpdb->last_error ?? '' ) . '); streets are found by their words only' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- an administrator has to be able to see why
				$whole = false;
				continue;
			}
			foreach ( $rows as $r ) {
				foreach ( $c['street'] as $col ) {
					list( $houses, $name ) = self::street_name( (string) ( $r[ $col ] ?? '' ) );
					foreach ( $houses as $n ) {
						if ( ! isset( $out['at'][ $n ] ) ) {
							$out['at'][ $n ] = $name;
						} elseif ( false === strpos( "\n" . $out['at'][ $n ] . "\n", "\n{$name}\n" ) ) {
							$out['at'][ $n ] .= "\n" . $name;
						}
					}
				}
				$town = '' !== $c['town'] ? implode( ' ', self::town_words( (string) ( $r[ $c['town'] ] ?? '' ) ) ) : '';
				if ( '' !== $town ) {
					$out['towns'][ $town ] = true;
				}
				$code = '' !== $c['postal'] ? strtolower( trim( (string) ( $r[ $c['postal'] ] ?? '' ) ) ) : '';
				if ( strlen( $code ) >= 4 ) {
					$out['postal'][ substr( $code, 0, 3 ) ] = true;
					$land = ctype_digit( $code ) ? '' : ZDZ_Contact_Text::land_of( $code );
					if ( '' !== $land ) {
						$lands[ $land ] = true;
					}
				}
				foreach ( $c['phones'] as $col ) {
					$d = (string) preg_replace( '/\D/', '', (string) ( $r[ $col ] ?? '' ) );
					$d = 11 === strlen( $d ) && '1' === $d[0] ? substr( $d, 1 ) : $d;
					if ( 10 === strlen( $d ) && $d[0] > '1' ) {
						$a           = substr( $d, 0, 3 );
						$areas[ $a ] = ( $areas[ $a ] ?? 0 ) + 1;
					}
				}
			}
		}
		arsort( $areas );
		$out['areas'] = array_map( 'strval', array_keys( array_slice( array_filter( $areas, static function ( $n ) { return $n > 1; } ), 0, 40, true ) ) );
		$out['lands'] = array_keys( $lands );
		set_transient( self::KEPT, $out + array( 'sig' => $sig ), $whole && $out['at'] ? 12 * HOUR_IN_SECONDS : 300 );
		return self::$customers = $out;
	}

	/** The tables of TABLES that are there, with checked names: full table name => its columns. */
	private static function tables( $wpdb ): array {
		$out  = array();
		$list = function_exists( 'apply_filters' ) ? apply_filters( 'zdz_private_street_tables', self::TABLES ) : self::TABLES;
		$name = static function ( $x ) { return is_string( $x ) && preg_match( '/^[a-z0-9_]{1,64}$/D', $x ) ? $x : ''; };
		foreach ( is_array( $list ) ? $list : array() as $t => $c ) {
			$t   = $name( (string) $t );
			$c   = is_array( $c ) ? $c : array();
			$row = array( 'id' => $name( $c['id'] ?? '' ), 'changed' => $name( $c['changed'] ?? '' ), 'town' => $name( $c['town'] ?? '' ), 'postal' => $name( $c['postal'] ?? '' ) );
			foreach ( array( 'street', 'phones' ) as $k ) {
				$row[ $k ] = array_values( array_filter( array_map( $name, (array) ( $c[ $k ] ?? array() ) ) ) );
			}
			if ( '' === $t || '' === $row['id'] || ! $row['street'] ) {
				continue;
			}
			$t = $wpdb->prefix . $t;
			if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) === $t ) {
				$out[ $t ] = $row;
			}
		}
		return $out;
	}

	/**
	 * "1450 N Oak St, Apt 3" => array( array( 1450 ), 'oak' ), "1452-1454 Oak Hollow St Springfield" => array( array( 1452, 1454 ),
	 * 'oak hollow' ); array( array(), '' ) for what is none, and for a day or an everyday word alone.
	 */
	private static function street_name( string $s ): array {
		$none = array( array(), '' );
		$s    = '' === $s ? '' : self::readable( $s );
		if ( '' === $s || ! preg_match( '/\d/', $s ) || ! preg_match( '/^\s*(?:(?:apt|unit|ste|suite)\.?\s*#?[\w\-]+\s*[,\-]?\s*)?#?(\d{1,6})(?:\s*[\-\/&]\s*(\d{1,6}))?(?:-?[a-z])?(?:\s*(?:1\/2|½))?[\s,.\-]+((?:\p{L}[\p{L}\p{M}\'’]*|\d+(?:st|nd|rd|th))\b(?:[\s.\-]+(?!(?:apt|unit|ste|suite|space|bldg|lot|trailer|gate)\b)(?:\p{L}[\p{L}\p{M}\'’]*|\d+(?:st|nd|rd|th))\b){0,9})/iu', $s, $m ) ) {
			return $none;
		}
		$w     = array_map( array( __CLASS__, 'key' ), (array) preg_split( '/[\s.\-]+/u', trim( $m[3] ), -1, PREG_SPLIT_NO_EMPTY ) );
		$kinds = self::set( 'KINDS_ANY' ) + self::ends();
		if ( count( $w ) > 1 && isset( self::DIRECTIONS[ $w[0] ] ) && ! ( isset( $kinds[ $w[1] ] ) && 2 === count( $w ) ) ) {
			array_shift( $w );   // "1450 N Oak St", but "1450 E St"
		}
		for ( $i = count( $w ) - 1; $i > 0; $i-- ) {
			if ( isset( $kinds[ $w[ $i ] ] ) ) {
				$w = array_slice( $w, 0, $i );   // what stands behind the kind is a direction or a town
				break;
			}
		}
		while ( count( $w ) > 1 && isset( self::DIRECTIONS[ end( $w ) ] ) ) {
			array_pop( $w );
		}
		if ( count( $w ) > 1 && in_array( end( $w ), array( 'loop', 'row', 'glen', 'pt', 'point', 'cv', 'cove', 'sq', 'square' ), true ) ) {
			array_pop( $w );
		}
		$w     = array_values( $w );
		$plain = static function ( $k ) use ( $kinds ) {
			return isset( self::set( 'NOT_IN_ONE' )[ $k ] ) || isset( self::set( 'NOR_THERE' )[ $k ] ) || isset( $kinds[ $k ] ) || in_array( $k, ZDZ_Private::CALENDAR, true );
		};
		if ( strlen( implode( '', $w ) ) < 2 || ( 1 === count( $w ) && $plain( $w[0] ) ) ) {
			return $none;   // "1450 today"
		}
		return array( array_values( array_unique( array_filter( array( (int) $m[1], (int) $m[2] ) ) ) ), implode( ' ', $w ) );
	}

	const DIRECTIONS = array( 'n' => 1, 's' => 1, 'e' => 1, 'w' => 1, 'ne' => 1, 'nw' => 1, 'se' => 1, 'sw' => 1, 'north' => 1, 'south' => 1, 'east' => 1, 'west' => 1 );

	/* ------------------------------------------------------------------ the way in */

	/** Every phone number and street of $text, each given to $phone or $street, and what that says in its place. */
	public static function contacts( string $text, callable $phone, callable $street ): string {
		$text = ZDZ_Contact_Text::addresses( self::phones( self::readable( $text ), $phone ), $street );
		return self::around( self::known( self::streets( $text, $street ), $street ), $street );
	}

	/** Text every pattern can read: a byte that is no letter (an e-mail in another alphabet's code) becomes "?". */
	public static function readable( string $text ): string {
		if ( 1 === preg_match( '//u', $text ) ) {
			return $text;
		}
		return function_exists( 'mb_convert_encoding' ) ? (string) mb_convert_encoding( $text, 'UTF-8', 'UTF-8' ) : (string) preg_replace( '/[\x80-\xFF]+/', '?', $text );
	}

	/* ------------------------------------------------------------------ phone numbers */

	/**
	 * Phone numbers: ten digits in any usual layout, with a 1 or a +1 in front, with a dash of any kind between the parts, also with
	 * blanks around it, or all in one; a local seven ("555-0142"); in any grouping right behind words that say so ("Phone:555-555-0142",
	 * "my number is 555 555 01 42", "mobile_phone":5555550142); and an extension behind it. Other countries' come from ZDZ_Contact_Text.
	 */
	public static function phones( string $text, callable $fn, bool $company = false ): string {
		$other = ZDZ_Contact_Text::in_plain_digits( $text, $fn, static function ( $t, $f ) use ( $company ) { return self::phones( $t, $f, $company ); } );
		if ( null !== $other ) {
			return $other;
		}
		if ( ! preg_match( '/\d(?:\D{0,8}\d){6}/', $text ) ) {
			return $text;   // fewer than seven digits near each other
		}
		$theirs = static function ( $t ) use ( $fn ) {   // as other countries write them
			return ZDZ_Contact_Text::phones( $t, $fn, static function ( $before, $s, $behind ) {   // "Clicks +45 1204 1159 3.9%", "+250 300 350"
				return ! preg_match( '/[1-9](?!\d)/', $s ) || preg_match( '/\b(?:' . self::VISITS . ')\b\W*$/iuD', $before ) || preg_match( '/^\s*[\d.,]+\s?%/u', $behind );
			} );
		};
		$abroad = ZDZ_Contact_Text::abroad();
		$text   = $abroad ? $theirs( $text ) : $text;   // first: "0412 345 678 0412 345 679" has "345 678 0412" in the middle
		$areas  = self::areas();
		$re     = self::phone_pattern( $areas, $company );
		$text   = ZDZ_Contact_Text::in_pieces( $text, static function ( $p ) use ( $re, $fn, $areas ) {
			return preg_replace_callback( $re, static function ( $m ) use ( $fn, $p, $areas ) {
				return self::one_phone( $m, $p, $areas, $fn );
			}, $p, -1, $n, PREG_OFFSET_CAPTURE );
		}, $fn );
		return $abroad ? $text : $theirs( $text );
	}

	/** Area codes of the people the business works for: its own phones' and its customers'. */
	private static function areas(): array {
		$key = 'areas:' . (int) self::$own_text;
		if ( ! isset( self::$memo[ $key ] ) ) {
			$out = array_fill_keys( self::customers()['areas'], true );
			foreach ( class_exists( 'ZDZ_Business_Profile' ) ? array( 'contact.phone', 'contact.phone_alt' ) : array() as $path ) {
				$v = ZDZ_Business_Profile::get( $path, '' );
				$d = (string) preg_replace( '/\D/', '', is_scalar( $v ) ? (string) $v : '' );
				$d = 11 === strlen( $d ) && '1' === $d[0] ? substr( $d, 1 ) : $d;
				if ( 10 === strlen( $d ) && $d[0] > '1' ) {
					$out[ substr( $d, 0, 3 ) ] = true;
				}
			}
			self::$memo[ $key ] = array_map( 'strval', array_keys( $out ) );
		}
		return self::$memo[ $key ];
	}

	private static function phone_pattern( array $areas, bool $company ): string {
		$key = 'phone:' . (int) $company . implode( ',', $areas );
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}
		$near = $areas ? '(?:' . implode( '|', array_map( 'intval', $areas ) ) . ')' : '(?!)';
		$dash = '[\-\x{2010}-\x{2015}\x{2212}]';
		$b    = $company ? '[^\S\n]' : '\s';                     // in company text the next line is another row
		$gap  = $company ? "(?:[.]|$b|$dash)" : "(?:[\\s.]|$dash)";
		$wide = "(?:[\\s.]|[^\\S\\n]?{$dash}\\s?)";              // "(555) 555 - 0142", also broken behind a dash
		$no   = '(?<!\d)(?<!\d:)';
		$said = '(?<!\p{L})(?i:(?:(?:tele)?phone|t[eé]l(?:[eé]fono|efon|efone|[eé]phone)?|(?<!(?i:single|double|triple)[ ])cel(?:l|lphone|ular|lulare)?|mobile?|m[oó]vil|fax|ph|sms|whatsapp)(?:[ _.]{0,2}(?:no|nr|number|num|\d(?!\d)))?(?!\p{L})' . ( $company ? '' : '|(?:my|her|his|their|your|our|the|best|contact|callback|new|other|good|direct|main|work|home|office)\s+number|(?<!\p{L}[ ])number(?=\s+is\b)|n[uú]mero' ) . ')(?:\s+(?:is|es|was))?["\'’.]{0,2}' . $b . '{0,2}[:=#]?' . $b . '{0,2}["\'’]?\K';
		$any  = '(?:\)?[ .\/_*\-\x{2010}-\x{2015}]?\(?)';
		return self::$memo[ $key ] = '/'
			. '(?:' . $said . '(?<said>(?:\+?1' . $any . ')?\(?[2-9]\d\d' . $any . '\d{3}' . $any . '\d\d' . $any . '\d\d(?!\d)|\d(?:[ .\-]\d){9}(?!\d)|(?:\+?\d{8,13}|[2-9]\d{6})(?!\d)|[2-9]\d\d' . $gap . '\d{4}(?!\d|[^\S\n]+\d))'
			. '|\b(?i:(?:call|text|dial|reach)(?:\s+(?:me|us|him|her|them|back))?(?:\s+(?:at|on))?)[:\s]{1,2}\K(?<call>[2-9]\d\d\s\d{4}(?!\d)|1\d{9}(?!\d))'
			. '|' . $no . '(?:\+?1' . $gap . '?)?\(?\d{3}\)?' . $gap . '?\d{3}' . $gap . '\d{4}(?!\d)|' . $no . '\d{3}\\\\{0,3}\/\d{3}' . $dash . '\d{4}(?!\d)'
			. ( $company ? '' : '|' . $no . '(?<wide>(?:\+?1' . $wide . '?)?\(?[2-9]\d\d\)?' . $wide . '?[2-9]\d\d' . $wide . '\d{4}(?!\d))' )
			. '|(?<!\d)\(\d{3}\)\s?\d{7}(?!\d)'
			. '|(?:(?<![\w.,])\+1' . ( $company ? '' : '|(?<![\w.,:+])1' ) . ')[2-9]\d\d[2-9]\d{6}(?!\w)|(?<![\w.,:])\+?1[ \-][2-9]\d{9}(?!\d)|(?<![\d:])[02-9]\d{9}(?!\d)'
			. ( $company ? '|(?<![\d:\-])\d{3}[.\-]\d{4}(?![\d\-])' :
				'|(?<!\d:)(?<![\d\-])\d{3}[.\-]\d{4}(?![\d\-])'
				. '|(?<![\p{L}\d.,])(?:(?<!\d )[2-9]\d\d(?:[ ]|' . $dash . ')[2-9]\d{6}(?!\p{L}|[ .\-]?\d)|' . $near . '[ .\-](?:[2-9]\d{6}(?!\d)|\d{3}[ .\-]\d\d[ .\-]\d\d(?![.\-]?\d|[ ]\d{1,2}(?!\d))))'
				. '|(?<!\d)\d{3}(?:_\d{3}_|\*\d{3}\*)\d{4}(?!\d)|(?<![\p{L}\p{N}"\'_])(?i:[chmotwp]):\K[2-9]\d\d[2-9]\d{6}(?!\d)' )
			. ')(?<ext>[^\S\n]?(?i:x|ext\.?[^\S\n]?|extension[^\S\n])\d{1,5}(?!\d|\.\d|"?[^\S\n]*[x×\/]))?/u';
	}

	/** What stands in the place of one number the pattern found: $fn's answer, or the number itself when it is none. */
	private static function one_phone( array $m, string $p, array $areas, callable $fn ): string {
		$ext    = $m['ext'][0] ?? '';
		$s      = substr( $m[0][0], 0, strlen( $m[0][0] ) - strlen( $ext ) );
		$at     = $m[0][1];
		$before = ZDZ_Contact_Text::before( $p, $at, 40 );
		$behind = ZDZ_Contact_Text::behind( $p, $at + strlen( $s ), 32 );
		$said   = '' !== ( $m['said'][0] ?? '' );
		if ( substr_count( $s, "\n" ) > 1 ) {
			return $m[0][0];   // three prices under each other
		}
		if ( $said && preg_match( '/^(?:\d{3}[ ]?\d{4}|\d{8,9})$/', $s ) && preg_match( '/\bmobile?\b[^\p{L}\d]*$/iuD', $before )
			&& ( preg_match( '/^\d{8,9}$/', $s ) || preg_match( '/\b(?:desktop|tablet|devices?|clicks?|impressions?|ctr|sessions?|users?|visits?|visitors?|views?)\b|\d\s?%/iu', ZDZ_Contact_Text::before( $p, $at, 90 ) . ZDZ_Contact_Text::behind( $p, $at, 110 ) ) ) ) {
			return $m[0][0];   // "Mobile 2250000 impressions", "Desktop 412 5200, Mobile 312 4205"
		}
		if ( ! $said && '' === ( $m['call'][0] ?? '' ) && preg_match( '/^[\d\s.\-\x{2010}-\x{2015}\x{2212}]+$/u', $s ) && self::is_other_number( $s, $before, $behind, $areas, '' !== ( $m['wide'][0] ?? '' ) ) ) {
			return $m[0][0];
		}
		// "555-555-0142 x2 lamps" is a number and what is wanted; "x12" and "ext 5" belong to it
		$more = '';
		if ( '' !== $ext && preg_match( '/^\s?x\d/i', $ext ) ) {
			$next = self::words( $behind, strlen( $ext ), 1 );
			$more = $next && ( strlen( trim( $ext ) ) < 3 || self::is_sold( $next[0][1] ) ) ? $ext : '';
		}
		return $fn( substr( $m[0][0], 0, strlen( $m[0][0] ) - strlen( $more ) ) ) . $more;
	}

	/** Digits with a phone's layout that are a price, a size, a range, an item's number, or nothing anybody can dial. */
	private static function is_other_number( string $s, string $before, string $behind, array $areas, bool $wide ): bool {
		$g    = (array) preg_split( '/\D+/', trim( $s ) );
		$next = static function () use ( $behind ) {   // "500-1200 sheets", and a unit in capitals
			$t = self::words( ' ' . ltrim( $behind ), 0, 1 );
			return $t && ( self::is_sold( $t[0][1] ) || preg_match( '/^[A-Z]{2,3}$/D', $t[0][0] ) );
		};
		if ( preg_match( '/\b(?:phone|cell|mobile|tel|fax|call|text|dial|number(?:\s+is)?|(?:reach|call|text)\s+(?:me|us|him|her|them)(?:\s+(?:at|on))?)[.:]?\s*$/iuD', $before ) && ! preg_match( '/\b(?:' . self::ITEM_NOS . '|' . self::PAPER_NOS . '|' . self::NAMED_NOS . '|' . self::OUR_NOS . ')\s+number(?:\s+is)?[.:]?\s*$/iuD', $before ) ) {
			return false;   // "call 555-0142"
		}
		$g = 1 === (int) $g[0] && count( $g ) > 3 ? array_slice( $g, 1 ) : $g;
		if ( ( count( $g ) < 3 && self::says_item( $before, $s, $behind, $areas ) )                                                      // "SKU 1001234567"
			|| ( preg_match( '/^[01]\d\d\D\d{4}$/', $s ) && ! ZDZ_Contact_Text::abroad() )                                            // "100-2345": in North America nobody can dial it
			|| ( count( $g ) > 1 && ! array_filter( $g, static function ( $n ) { return 0 === (int) $n || 0 !== (int) $n % 50; } ) )   // "200-300-5000 pieces"
			|| ( $wide && ! array_filter( $g, static function ( $n ) { return '0' !== substr( $n, -1 ); } ) )                          // "360 - 480 - 3600"
			|| ( false !== strpos( $s, "\n" ) && ! preg_match( '/[.\-\x{2010}-\x{2015}\x{2212}]/u', $s ) && ! in_array( $g[0], $areas, true ) ) ) {   // "640 720 / 1250 shelves"
			return true;
		}
		return preg_match( '/^\d{3}\D[1-9]\d{3}$/', $s )
			&& ( preg_match( '/[$€£]\s?$/u', $before ) || preg_match( '/^\s?(?:' . self::MEASURED_SURELY . ')(?!\p{L})/iu', $behind )
				|| ( 0 === (int) $g[0] % 25 && 0 === (int) $g[1] % 25 && ( preg_match( '/^\s?(?:' . self::MEASURED . ')(?!\p{L})/iu', $behind ) || $next() ) ) );   // "$300-1500", "750-1200 sheets"
	}

	/** Do the words right before a number say that it is an item's or a paper's: "SKU 1001234567", "permit # 555-6386"? Not so of "customer number is 555-0142". */
	private static function says_item( string $before, string $number, string $behind, array $areas ): bool {
		if ( preg_match( '/^\d{3}\D\d{7}$/', $number ) ) {
			return false;
		}
		$seven = preg_match( '/^[2-9]\d\d\D\d{4}$/', $number );
		$ten   = preg_match( '/^1?[2-9]\d\d[2-9]\d{6}$/', $number );
		$here  = $ten && in_array( substr( $number, -10, 3 ), $areas, true );
		$mark  = '[^\S\n]*(?:[:#]|(?:no|nr|number|num)\b\.?)';
		$words = '\b(?:' . self::ITEM_NOS . ( $here ? '' : '|' . self::PAPER_NOS ) . ( $ten || $seven ? '' : '|' . self::NAMED_NOS . '|' . self::OUR_NOS ) . ')\b(?:' . $mark . ')?' . ( $here ? '' : '|\b(?:' . self::NAMED_NOS . ')\b' . $mark );
		if ( preg_match( '/(?:' . $words . ')[^\S\n]*:?(?:[^\S\n]*(?:is|was)\b)?[\s:#.\-"\'’]{0,3}$/iuD', $before ) ) {
			return true;
		}
		if ( ! preg_match( '/#\s?$/D', $before ) ) {
			return false;
		}
		$t = self::words( ' ' . ltrim( $behind ), 0, 3 );   // "#5551234 black lamps"
		$i = isset( $t[1] ) && isset( self::set( 'LOOKS' )[ $t[0][1] ] ) ? 1 : 0;
		return isset( $t[ $i ] ) && self::is_sold( $t[ $i ][1] ) && ! in_array( $t[ $i + 1 ][1] ?? '', array( 'is', 'are', 'was', 'were', 'ready' ), true );
	}

	/* ------------------------------------------------------------------ streets: a number, and the words behind it */

	/**
	 * The words from $at on, up to $max, as far as only blanks and ends of lines are between them:
	 * [ as written, key, begin, end, end with its dot, ends of lines in front, with a capital? ].
	 */
	private static function words( string $p, int $at, int $max = 8 ): array {
		$w = ZDZ_Contact_Text::behind( $p, $at, 26 * $max );
		if ( ! preg_match_all( self::WORD, $w, $m, PREG_SET_ORDER ) ) {
			return array();
		}
		$ascii = ! preg_match( '/[^\x00-\x7F]/', $w );
		$out   = array();
		foreach ( $m as $n => $x ) {
			$raw  = $x[2];
			$long = strlen( $raw );
			$from = $at + strlen( $x[1] );
			$at   = $from + $long + ( isset( $x[3] ) ? 1 : 0 );
			while ( '' !== $raw && ( '-' === substr( $raw, -1 ) || "'" === substr( $raw, -1 ) || '’' === substr( $raw, -3 ) ) ) {
				$raw = substr( $raw, 0, '’' === substr( $raw, -3 ) ? -3 : -1 );
			}
			if ( '' === $raw ) {
				break;
			}
			$cap   = ctype_upper( $raw[0] ) || ( ( ! $ascii || isset( $raw[1] ) && "'" === $raw[1] ) && 1 === preg_match( '/^(?:[dl][\'’])?\p{Lu}/u', $raw ) );
			$out[] = array( $raw, $ascii ? strtolower( str_replace( "'", '', $raw ) ) : self::key( $raw ), $from, $from + strlen( $raw ), $at, "\n" === $x[1] || strlen( $x[1] ) > 1 ? substr_count( $x[1], "\n" ) : 0, $cap );
			if ( $n + 1 >= $max || strlen( $raw ) !== $long || ( isset( $x[3] ) && $long > 4 ) ) {
				break;   // a quote or the end of a sentence
			}
		}
		return $out;
	}

	/** Every number of $text that a word follows, given to $decide( $p, number, begin ), which says where the street behind it ends, or null. */
	private static function each_number( string $text, callable $decide, callable $fn ): string {
		return ZDZ_Contact_Text::in_pieces( $text, static function ( $p ) use ( $decide, $fn ) {
			if ( ! preg_match_all( self::NUMBER, $p, $all, PREG_OFFSET_CAPTURE ) ) {
				return PREG_NO_ERROR === preg_last_error() ? $p : null;
			}
			$out  = '';
			$done = 0;
			foreach ( $all[0] as list( $n, $at ) ) {
				$end = $at < $done || ( self::is_year( $n ) && preg_match( '/(?<!\d)(?:19|20)\d\d[^\S\n]?(?:-|–)[^\S\n]?$/D', ZDZ_Contact_Text::before( $p, $at, 9 ) ) ) ? null : $decide( $p, $n, $at );   // (not the end of "1998-2003")
				if ( null !== $end && $end > $at ) {
					$s = substr( $p, $at, $end - $at );
					$q = preg_match( '/[\'’]+$/uD', $s, $m ) ? strlen( $m[0] ) : 0;   // the quote that closes a field stays
					$out .= substr( $p, $done, $at - $done ) . $fn( substr( $s, 0, strlen( $s ) - $q ) );
					$done = $end - $q;
				}
			}
			return $done ? $out . substr( $p, $done ) : $p;
		}, $fn );
	}

	/** Where the words behind a house's number begin, and the number that counts: "1450-B", "1450 1/2", "1450/1452" (the second). */
	private static function house( string $p, string $n, int $at ): array {
		$pos  = $at + strlen( $n );
		$rest = ZDZ_Contact_Text::behind( $p, $pos, 24 );
		$bare = true;
		if ( isset( $rest[1] ) && ' ' === $rest[0] && ctype_upper( $rest[1] ) ) {
			return array( $n, $pos, true );
		}
		if ( strlen( $n ) > 2 && preg_match( '/^[^\S\n]?(?:\\\\{0,3}\/|[&\-–]|(?:and|y)(?=\s))[^\S\n]?(\d{3,6})(?!\d)/u', $rest, $m ) ) {
			if ( self::is_year( $n ) && self::is_year( $m[1] ) ) {
				return array( '0', $pos, false );   // "1998-2003 Example Way"
			}
			$pos += strlen( $m[0] );
			$n    = $m[1];
			$rest = ZDZ_Contact_Text::behind( $p, $pos, 24 );
			$bare = false;
		}
		if ( preg_match( '/^(?:-?[A-Za-z](?![\p{L}\p{N}\'’])|\s?(?:1\\\\{0,3}\/2|½))/u', $rest, $m ) ) {
			$pos += strlen( $m[0] );
			$bare = false;
		}
		return array( $n, $pos, $bare );
	}

	/** A number that may be a year. */
	private static function is_year( string $n ): bool {
		return 1 === preg_match( '/^(?:19\d\d|20[0-4]\d)$/D', $n );
	}

	/** Where a street ends that ends at $at: behind its direction and its unit. */
	private static function tail( string $p, int $at, bool $company = false ): int {
		$w = ZDZ_Contact_Text::behind( $p, $at, 90 );
		if ( $company && false !== strpos( $w, "\n" ) ) {
			$w = (string) strstr( $w, "\n", true );
		}
		if ( preg_match( '/^' . self::NSEW . '/u', $w, $m ) && '' !== $m[0] && ! self::town_at( self::words( $w, 0, 5 ), 0 ) ) {
			$at += strlen( $m[0] );
			$w   = substr( $w, strlen( $m[0] ) );
		}
		return preg_match( '/^' . self::UNIT . '/u', $w, $m ) ? $at + strlen( $m[0] ) : $at;
	}

	/** Written as a name is: "St", not "ST" or "st". */
	private static function is_titled( string $raw ): bool {
		return ctype_upper( $raw[0] ) && ( ! isset( $raw[1] ) || ! ctype_upper( $raw[1] ) );
	}

	/** The number of words of a street word that stands in front of a name at word $i (0: none). $any: in any letters. */
	private static function front_at( array $t, int $i, bool $any ): int {
		if ( ! isset( $t[ $i ] ) || ( ! $any && ! $t[ $i ][6] ) ) {
			return 0;
		}
		$k = $t[ $i ][1];
		if ( self::town_at( $t, $i ) > 1 ) {
			return 0;   // "350 Plaza Example" where that is a town
		}
		if ( ! $any && isset( self::set( 'FRONT_CAPITAL' )[ $k ] ) ) {
			return 1;
		}
		foreach ( self::fronts()[ $k ] ?? array() as $words => $n ) {
			$said = $k;
			for ( $j = 1; $j < $n && isset( $t[ $i + $j ] ); $j++ ) {
				$said .= ' ' . $t[ $i + $j ][1];
			}
			if ( $said === $words ) {
				return $n;
			}
		}
		return 0;
	}

	/** No word of a name begins here: what is sold or said of it, a day, the next field. $strict: the catalog's words too. */
	private static function stops( array $w, bool $strict = false ): bool {
		$k = $w[1];
		if ( isset( self::set( 'LOOKS_AND_STREETS' )[ $k ] ) ) {
			return false;
		}
		return isset( self::set( 'LOOKS' )[ $k ] ) || self::is_thing( $k ) || in_array( $k, ZDZ_Private::CALENDAR, true ) || ( $strict && self::is_sold( $k ) )
			|| in_array( $k, array( 'gate', 'code', 'call', 'phone', 'cell', 'email', 'job', 'estimate', 'invoice', 'customer', 'client', 'note', 'notes', 'zip', 'unit', 'apt', 'ste', 'suite' ), true );
	}

	/** A word that no street without a kind ever holds. */
	private static function never( array $t, int $i ): bool {
		return isset( self::set( 'NOT_IN_ONE' )[ $t[ $i ][1] ] ) || self::rests( $t[ $i ][1] ) || self::town_at( $t, $i ) > 0;
	}

	/** ... of these, the ones that end one: "job at 1450 Oak tomorrow". */
	private static function rests( string $k ): bool {
		return isset( self::set( 'NOR_THERE' )[ $k ] ) || in_array( $k, ZDZ_Private::CALENDAR, true ) || 1 === preg_match( '/^(?:' . self::MEASURED . ')$/iD', $k );
	}

	/** Word $i in the middle of a street's name: with a capital, "5th", or a small word such as "de". */
	private static function in_a_name( array $w ): bool {
		return $w[6] || ctype_digit( $w[0][0] ) || isset( self::set( 'LITTLE' )[ $w[1] ] );
	}

	/** Streets by their own words, and what is said to be an address. See the head of the file. */
	public static function streets( string $text, callable $fn, bool $company = false ): string {
		$other = ZDZ_Contact_Text::in_plain_digits( $text, $fn, static function ( $t, $f ) use ( $company ) { return self::streets( $t, $f, $company ); } );
		if ( null !== $other ) {
			return $other;
		}
		if ( ! preg_match( '/\d/', $text ) ) {
			return $text;
		}
		if ( ! $company ) {
			$text = self::boxes_and_maps( $text, $fn );
		}
		$text = self::each_number( $text, static function ( $p, $n, $at ) use ( $company ) {
			return self::by_its_words( $p, $n, $at, $company );
		}, $fn );
		return $company ? $text : self::number_last( $text, $fn );
	}

	/** Links to a place on a map, and P.O. boxes. */
	private static function boxes_and_maps( string $text, callable $fn ): string {
		$list = array();
		if ( false !== stripos( $text, 'http' ) ) {
			$list[] = '/\b(?i:https?:\\\\{0,3}\/\\\\{0,3}\/(?:www\.)?(?:(?:maps\.app\.goo\.gl|goo\.gl\\\\{0,3}\/maps)[^\s"\'<>|]{1,200}|(?:google\.[a-z.]{2,6}\\\\{0,3}\/maps|maps\.(?:google\.[a-z.]{2,6}|apple\.com)|waze\.com|bing\.com\\\\{0,3}\/maps|openstreetmap\.org)(?=[^\s"\'<>|]{0,2000}?\d\d)[^\s"\'<>|]{0,2000}))(?<![.,;:!?)\]])/u';
		}
		$list[] = '/\b(?i:P\.?\s?O\.?\s?B(?:ox)?|Post\s+Office\s+Box|Apartado(?:\s+(?:Postal|de\s+correos))?|Postfach|Casella\s+postale|Caixa\s+postal|Bo[iî]te\s+postale)\b\s*#?\s*\d+\b/u';
		return self::each( $list, $text, $fn );
	}

	/** Streets with their number behind them ("Calle Ejemplo #12", "Beispielstraße 12a", "Voorbeeldstraat 12"), for any business. */
	private static function number_last( string $text, callable $fn ): string {
		$cap = '\p{Lu}[\p{L}\'’.\-]*';
		return self::each( array(
			'/(?<!\d )\b(?:Calle|CALLE|Av(?:enida|\.)|AVENIDA|Blvd\.?|Boulevard|Carretera|Paseo|Plaza)\s+(?:(?:de|del|la|las|los|el|y)\s+){0,2}' . $cap . '(?:[^\S\n]+(?:(?:de|del|la|las|los|el|y)[^\S\n]+){0,2}' . $cap . '){0,3}\s+(?:#\s?\d{1,5}(?!\d)|(?i:no|n[uú]m)\.?\s?\d{1,5}(?!\d))' . self::UNIT . '/u',
			'/(?<![\p{L}])(?:' . $cap . '[ ]+){0,2}(?:' . $cap . '[ ]+Stra(?:ß|ss)e|\p{Lu}[\p{L}\'’\-]+(?:stra(?:ß|ss)e|straat))[ ]+\d{1,5}(?:[ ]?[a-zA-Z](?!\p{L}))?(?![\p{L}\p{N}]|[.,]\d)/u',
		), $text, $fn );
	}

	/** Every match of each pattern, given to $fn. */
	private static function each( array $list, string $text, callable $fn ): string {
		foreach ( $list as $re ) {
			$text = ZDZ_Contact_Text::in_pieces( $text, static function ( $p ) use ( $re, $fn ) {
				return preg_replace_callback( $re, static function ( $m ) use ( $fn ) { return $fn( $m[0] ); }, $p );
			}, $fn );
		}
		return $text;
	}

	/** The street that begins with this number and says so itself, or that a label in front of it names: where it ends, or null. */
	private static function by_its_words( string $p, string $n, int $at, bool $company ): ?int {
		$prev = $at > 0 ? $p[ $at - 1 ] : '';
		if ( ( ':' === $prev || '.' === $prev || ( '/' === $prev && strlen( $n ) < 3 ) ) && $at > 1 && ctype_digit( $p[ $at - 2 ] ) ) {
			return null;   // the minutes of a time, the second half of a decimal or a fraction
		}
		if ( strlen( $n ) < 3 && ' ' === $prev && $at > 1 && ctype_digit( $p[ $at - 2 ] ) && ! preg_match( '/:\d\d $/D', substr( $p, max( 0, $at - 4 ), min( 4, $at ) ) ) ) {
			return null;   // "ended 3 15 Elm St" is a time
		}
		list( $no, $pos, $bare ) = self::house( $p, $n, $at );
		$t = '0' === $no ? array() : self::words( $p, $pos );
		if ( ! $t || $t[0][5] > 1 || ( $company && $t[0][5] ) ) {
			return null;
		}
		$before = null;
		$first  = $t[0];
		if ( self::in_a_name( $first ) || 'broadway' === $first[1] || ( isset( $t[1] ) && 'broadway' === $t[1][1] ) || 0 === strcasecmp( $first[0], 'via' ) ) {
			$hit = self::numbered_road( $p, $no, $pos, $first, $company )
				?? self::name_and_kind( $p, $t, $company )
				?? self::kind_and_name( $p, $t, $company )
				?? self::broadway( $p, $no, $t, $company );
			if ( null !== $hit ) {
				list( $end, $k ) = $hit;
				$before = ZDZ_Contact_Text::before( $p, $at, 60 );
				return self::is_no_street( $p, $no, $t, $k, $end, $before, $bare ) ? null : $end;
			}
		}
		if ( $company ) {
			return null;
		}
		$before = ZDZ_Contact_Text::before( $p, $at, 60 );
		$label  = 1 === preg_match( self::LABEL, $before );
		$place  = ! $label && 1 === preg_match( '/(?<!\p{L})(?:address(?:\s+(?:is|was))?|(?:live[sd]?|living|located|(?:house|home|place|property|residence|condo|office|shop|job)(?:\s+is)?)\s+(?:over\s+)?at|location(?:\s+is)?|(?:deliver(?:ed|y)?|ship(?:ped|ping)?)\s+(?:it\s+|them\s+)?to|job\s?site(?:\s+is)?|direcci[oó]n(?:\s+es)?|vivo\s+en|vive\s+en|domicilio(?:\s+es)?|habite\s+au|wohnt\s+in(?:\s+der)?)[^\S\n]{0,2}[:\-]?[^\S\n]{1,2}["\'’]?$/iuD', $before );
		if ( ! $label && ! $place ) {
			return null;
		}
		$end = self::name_said( $p, $no, $t, $label || self::says_home( $before ) );
		if ( null === $end ) {
			return null;
		}
		$s = substr( $p, $at, $end - $at );
		if ( $place && self::is_many( $s ) && ! preg_match( '/\p{Lu}/u', $s ) ) {
			return null;   // "deliver to 350 guests", "address 1450 issues"
		}
		if ( $place && preg_match( '/^\d+\s+[^\p{Lu}]*?\s?(\p{Ll}+)$/uD', $s, $m ) && isset( self::set( 'BY_THE_HUNDRED' )[ self::key( $m[1] ) ] ) ) {
			return null;   // "deliver to 1200 mulch bags"
		}
		if ( $place && self::is_time( $s ) && ! preg_match( '/^\S+\s+\p{Lu}\S*\s/u', $s ) && ! self::says_home( $before ) && ! self::town_next( ZDZ_Contact_Text::behind( $p, $end ) ) ) {
			return null;   // "be at the house at 1030 bring ladder"
		}
		return preg_match( '/\d["\'”]?[^\S\n]*[x×][^\S\n]*$/iuD', $before ) ? null : $end;
	}

	/** "1450 Highway 78", "1450 Old State Route 9", "1450 County Road 12". @return array{0:int,1:int}|null */
	private static function numbered_road( string $p, string $no, int $pos, array $first, bool $company ): ?array {
		if ( strlen( $no ) < 3 || ! in_array( $first[1], array( 'old', 'state', 'county', 'us', 'u', 'hwy', 'highway', 'sr', 'fm', 'rt', 'rte', 'route' ), true ) ) {
			return null;
		}
		$b = $company ? '[^\S\n]+' : '\s+';
		$w = ZDZ_Contact_Text::behind( $p, $pos, 60 );
		if ( ! preg_match( '/^' . $b . '(?:Old' . $b . ')?(?:(?:State|County|US|U\.S\.)' . $b . '(?:Hwy|HWY|Highway|HIGHWAY|Route|ROUTE|Rte|RTE|Road|Rd)|Hwy|HWY|Highway|HIGHWAY|Route|ROUTE|Rte|RTE|Rt|RT|US|SR|FM)(?:\.?' . $b . '|-)\d{1,3}(?!\d|[.\/]\d|"?[^\S\n]*[x×])/u', $w, $m ) ) {
			return null;
		}
		return self::is_year( $no ) ? null : array( self::tail( $p, $pos + strlen( $m[0] ), $company ), -1 );   // "in 2026 Highway 78 was closed"
	}

	/** "1450 N Oak Hollow St": one to six words, and a street word written as one. @return array{0:int,1:int}|null */
	private static function name_and_kind( string $p, array $t, bool $company ): ?array {
		$lines = 0;
		$saint = null;   // "1450 El St. Example View": a saint, where no kind comes
		foreach ( $t as $i => $w ) {
			$lines += $w[5];
			if ( $i > 6 || $lines > 1 || ( $company && $w[5] ) ) {
				break;
			}
			if ( $i > 0 && 'st' === $w[1] && $w[4] > $w[3] && isset( $t[ $i + 1 ] ) && $t[ $i + 1 ][6] && ! $t[ $i + 1 ][5] && ( isset( self::set( 'LITTLE' )[ $t[ $i - 1 ][1] ] ) || self::front_at( $t, $i - 1, false ) ) ) {
				$saint = array( $t[ $i + 1 ][3], $i + 1 );   // "Calle de la St. Example"
				continue;
			}
			if ( ( ( $i > 0 && $w[6] ) || self::is_compound( $w[1] ) ) && self::is_kind( $w ) && self::town_at( $t, $i ) < 2 && ! self::feet_next( $p, $w ) ) {
				$end = $w;
				while ( isset( $t[ $i + 1 ] ) && ! $t[ $i + 1 ][5] && $end[3] === $end[4] && $t[ $i + 1 ][3] === $t[ $i + 1 ][4] && self::is_kind( $t[ $i + 1 ] ) && self::town_at( $t, $i + 1 ) < 2 ) {
					$end = $t[ ++$i ];   // "1450 Oak Court Dr"
				}
				$at = $end[4];
				if ( in_array( $end[1], array( 'hwy', 'highway' ), true ) && preg_match( '/^[^\S\n]+\d{1,3}(?!\d|"?[^\S\n]*(?:[x×]|(?i:' . self::MEASURED . ')(?!\p{L})))/u', ZDZ_Contact_Text::behind( $p, $at, 20 ), $m ) ) {
					$next = self::words( $p, $at + strlen( $m[0] ), 1 );
					$at  += $next && ! $next[0][5] && self::is_goods( $next[0][1] ) ? 0 : strlen( $m[0] );   // "N Example Highway 101"
				}
				return array( self::tail( $p, $at, $company ), $i );
			}
			if ( ! self::in_a_name( $w ) ) {
				break;
			}
		}
		return $saint;
	}

	/** Is this word a street's kind, written as one? The region's own endings count as they are written there. */
	private static function is_kind( array $w ): bool {
		return ( isset( self::set( 'KINDS' )[ $w[1] ] ) && self::is_titled( $w[0] ) ) || ( $w[6] && isset( self::ends()[ $w[1] ] ) ) || ( $w[6] && self::is_compound( $w[1] ) );
	}

	/** A street's name and kind in one word: "Beispielstraße". */
	private static function is_compound( string $k ): bool {
		return strlen( $k ) > 9 && 'strasse' === substr( $k, -7 );
	}

	/** "24 Sq Ft", "300 Ln feet". */
	private static function feet_next( string $p, array $w ): bool {
		return in_array( $w[1], array( 'sq', 'square', 'ln', 'lin' ), true ) && 1 === preg_match( '/^\.?[^\S\n]+(?i:ft|feet|foot|in|inch(?:es)?|m)\b/u', ZDZ_Contact_Text::behind( $p, $w[3], 12 ) );
	}

	/** "1450 Via Example", "88 Rue de l'Exemple", "1450 El Camino Example", "1450 Avenue B". @return array{0:int,1:int}|null */
	private static function kind_and_name( string $p, array $t, bool $company ): ?array {
		$i = isset( self::DIRECTIONS[ $t[0][1] ] ) && strlen( $t[0][1] ) < 3 ? 1 : 0;
		if ( isset( $t[ $i ] ) && $t[ $i ][6] && in_array( $t[ $i ][1], array( 'el', 'la', 'le', 'les', 'los', 'las', 'del', 'de', 'du', 'des', 'da', 'do', 'di' ), true ) && self::front_at( $t, $i + 1, false ) ) {
			$i++;
		}
		$n = self::front_at( $t, $i, false );
		if ( ! $n ) {
			return null;
		}
		$via = 'via' === $t[ $i ][1];
		$j   = $i + $n;
		while ( isset( $t[ $j ] ) && $j < $i + $n + 3 && ( isset( self::set( 'LITTLE' )[ $t[ $j ][1] ] ) || in_array( $t[ $j ][1], array( 'of', 'the' ), true ) && isset( self::set( 'FRONT_CAPITAL' )[ $t[ $i ][1] ] ) ) && isset( $t[ $j + 1 ] ) ) {
			$j++;
		}
		if ( isset( $t[ $j + 1 ] ) && in_array( $t[ $j ][1], array( 'sta', 'sto', 'st', 'ste' ), true ) && $t[ $j ][4] > $t[ $j ][3] ) {
			$j++;   // "Via Sta. Example"
		}
		if ( ! isset( $t[ $j ] ) || ! ( $t[ $j ][6] || ctype_digit( $t[ $j ][0][0] ) ) || ( $via && ( isset( self::set( 'VIA' )[ $t[ $j ][1] ] ) || preg_match( '/^(?:i|sr)-?\d*$/', $t[ $j ][1] ) ) ) || ( ! $via && isset( self::set( 'FRONT_CAPITAL' )[ $t[ $i ][1] ] ) && $j === $i + $n && self::stops( $t[ $j ], true ) ) ) {
			return null;
		}
		$lines = 0;
		for ( $k = 0; $k <= $j; $k++ ) {
			$lines += $t[ $k ][5];
		}
		if ( $lines > 1 || ( $company && $lines ) ) {
			return null;
		}
		$last = $j;
		for ( $k = $j + 1; $k < $j + 4 && isset( $t[ $k ] ) && ! $t[ $k ][5] && $t[ $k - 1 ][3] === $t[ $k - 1 ][4] && ! self::town_at( $t, $k ); $k++ ) {
			if ( isset( self::set( 'KINDS_ANY' )[ $t[ $k ][1] ] ) || ( $t[ $k ][6] && isset( self::set( 'KINDS_ALSO' )[ $t[ $k ][1] ] ) ) ) {   // "1450 Via Oak Hollow ST"
				return $t[ $k ][6] || ! isset( self::NO_STREET[ $t[ $k ][1] ] ) ? array( self::tail( $p, $t[ $k ][4], $company ), $k ) : array( $t[ $k - 1 ][3], $k - 1 );
			}
			if ( ! $t[ $k ][6] ) {
				break;
			}
		}
		for ( $more = 0; $more < 3; $more++ ) {
			if ( $t[ $last ][4] > $t[ $last ][3] && strlen( $t[ $last ][0] ) > 3 ) {
				break;   // the end of a sentence
			}
			$k = $last + 1;
			while ( isset( $t[ $k ] ) && $k < $last + 3 && ! $t[ $k ][6] && isset( self::set( 'LITTLE' )[ $t[ $k ][1] ] ) && 'y' !== $t[ $k ][1] ) {
				$k++;
			}
			if ( ! isset( $t[ $k ] ) || ! $t[ $k ][6] || $t[ $k ][5] || $t[ $last + 1 ][5] || self::never( $t, $k ) || self::stops( $t[ $k ] ) || isset( self::DIRECTIONS[ $t[ $k ][1] ] )
				|| ( strlen( $t[ $k ][0] ) < 3 && ctype_upper( $t[ $k ][0] ) && $t[ $last ][0] !== strtoupper( $t[ $last ][0] ) ) ) {
				break;   // "1450 Via Example OK"
			}
			$last = $k;
		}
		return array( self::tail( $p, $t[ $last ][3], $company ), $last );
	}

	/** "1450 Broadway", in any letters. @return array{0:int,1:int}|null */
	private static function broadway( string $p, string $no, array $t, bool $company ): ?array {
		$i = isset( $t[1] ) && 'broadway' === $t[1][1] && isset( self::DIRECTIONS[ $t[0][1] ] ) ? 1 : 0;
		if ( strlen( $no ) < 2 || 'broadway' !== $t[ $i ][1] || ( 0 === $i && strlen( $no ) < 4 && isset( $t[1] ) && ! $t[1][5] && ( isset( self::set( 'BY_THE_HUNDRED' )[ $t[1][1] ] ) || self::is_own_phrase( array( 'broadway', $t[1][1] ) ) ) ) ) {
			return null;   // "12 Broadway posters"
		}
		return array( self::tail( $p, $t[ $i ][3], $company ), $i );
	}

	/**
	 * Words that end or begin like a street, and are what is sold, counted, or paid: "24 x 36 Front Sq", "add 2 Quarter Circle shelves",
	 * "PAID 1450 VIA EXAMPLEBANK". $k: the last word of the street among $t (-1: a numbered road).
	 */
	private static function is_no_street( string $p, string $no, array $t, int $k, int $end, string $before, bool $bare ): bool {
		if ( $k < 0 ) {
			return false;
		}
		if ( preg_match( '/\d["\'”]?[^\S\n]*[x×][^\S\n]*$/iuD', $before ) ) {
			return true;   // "24 x 36 Front Sq"
		}
		if ( ! $bare ) {
			return false;
		}
		$behind = ZDZ_Contact_Text::behind( $p, $end, 40 );
		$few    = strlen( $no ) < 3;
		$size   = self::is_size( $no );
		$name   = array_slice( $t, 0, $k + 1 );
		$tail   = $end > $t[ $k ][4];
		$kind   = $t[ $k ][1];
		$keys   = array_column( $name, 1 );
		$own    = self::is_own_short( $kind );
		$here   = self::says_where( $before ) || 1 === preg_match( self::LABEL, $before );
		if ( ! $tail && ! $here && self::counts( $no, array_slice( $keys, 0, -1 ), $kind, self::words( $p, $end, 1 ), false ) ) {
			return true;   // "500 Custom Street Signs", "30 Olive Square tiles"
		}
		$sold   = ! $tail && ! array_filter( array_slice( $name, 0, -1 ), static function ( $w ) use ( $own ) { return ! self::is_sold( $w[1], ! $own ) && ! isset( self::set( 'KINDS' )[ $w[1] ] ); } ) && ( isset( self::set( 'KINDS' )[ $kind ] ) || self::is_sold( $kind ) );
		if ( $sold && ( $few || $size ) ) {
			$next = self::words( $p, $end, 1 );
			$thing = (bool) array_filter( array_slice( $keys, 0, -1 ), array( __CLASS__, 'is_thing' ) );
			if ( $next && ! $next[0][5] && self::is_thing( $next[0][1] ) && ( $own || $thing || in_array( $kind, array( 'circle', 'cir', 'loop', 'row', 'point', 'pt', 'square', 'sq' ), true ) ) ) {
				return true;   // "2 Half Circle tables", "10 Steel Road plates"
			}
			if ( $own && preg_match( '/^[^\S\n]+(?:\$\s?\d|\d+(?:[ \-]\d+\/\d+)?["”]?[^\S\n]*[x×][^\S\n]*\d)/iu', $behind ) ) {
				return true;   // where "sq" is one of its things: "1 Side Sq 24 x 36"
			}
		}
		if ( ( 'w' === $t[0][1] && $t[0][4] > $t[0][3] ) || ( ! $size && self::town_next( $behind ) ) || $here ) {
			return false;   // "46 W. Oak Dr", "12 Front Ct, Springfield", "at 12 French Dr"
		}
		if ( ! $tail && self::is_own_phrase( $keys ) ) {
			return true;   // a thing by the business's own list, whatever the number
		}
		if ( $sold ) {
			$thing = (bool) array_filter( array_slice( $name, 0, -1 ), static function ( $w ) { return self::is_thing( $w[1] ); } );
			$shape = $thing && ( $own || in_array( $kind, array( 'circle', 'cir', 'loop', 'row', 'point', 'pt', 'square', 'sq' ), true ) );
			if ( $t[0][5] ? ! self::is_house( $no ) : ( ( $few || $size ) && ( $shape || preg_match( '/\d[^\S\n]$/D', $before ) ) ) ) {
				return true;   // "Qty 2" over "Half Circle 36", "46 Table Sq", "2 1224 Plain Sq"
			}
			if ( $shape && self::says_paper( $before ) ) {
				return true;
			}
			return ! self::is_house( $no ) && isset( self::set( 'TWO_MEANINGS' )[ $kind ] ) && array_filter( $name, static function ( $w ) { return self::is_many_of_it( $w[1] ); } );   // "100 Black Plates Ct"
		}
		if ( $few && ! $tail && ! self::front_at( $t, 0, false ) && ! array_filter( array_slice( $name, 0, -1 ), static function ( $w ) { return ! self::is_sold( $w[1], true ) && ! isset( self::set( 'NOT_IN_ONE' )[ $w[1] ] ) && ! in_array( $w[1], array( 'more', 'pair', 'pairs', 'set', 'sets', 'construction', 'other' ), true ); } )
			&& in_array( $kind, array( 'drive', 'dr', 'loop', 'row', 'point', 'pt', 'place', 'pl', 'way', 'square', 'sq', 'circle', 'cir', 'court', 'ct' ), true ) ) {
			return true;   // "12 Foot Drive"
		}
		return 'via' === $t[0][1] && ! isset( self::set( 'KINDS' )[ $kind ] ) && self::says_money( $before );   // "PAID 1450 VIA EXAMPLEBANK"
	}

	/** What is said to be an address, without a kind or in small letters: where it ends, or null. $label: by a field's name, or as somebody's home. */
	private static function name_said( string $p, string $no, array $t, bool $label ): ?int {
		$few = strlen( $no ) < 3;
		$max = 0;
		if ( $few && $label && ! self::never( $t, 0 ) && ! self::stops( $t[0] ) ) {   // "Address: 12 oak st", not "street: 2 lamps"
			foreach ( $t as $i => $w ) {
				if ( $w[5] || $i > 4 || ( $i > 0 && isset( self::set( 'NOT_IN_ONE' )[ $w[1] ] ) ) ) {
					break;
				}
				if ( $i > 0 && ( isset( self::set( 'KINDS_ANY' )[ $w[1] ] ) || isset( self::set( 'KINDS_ALSO' )[ $w[1] ] ) ) ) {
					return self::tail( $p, $w[4] );
				}
			}
			if ( self::front_at( $t, 0, true ) && isset( $t[1] ) && ! $t[1][5] && ! self::never( $t, 1 ) ) {
				return self::tail( $p, $t[1][4] );
			}
		}
		foreach ( $t as $i => $w ) {
			if ( $w[5] || $i > 4 ) {
				break;
			}
			if ( ! $few && $i > 0 && ( isset( self::set( 'KINDS_ANY' )[ $w[1] ] ) || isset( self::set( 'KINDS_ALSO' )[ $w[1] ] ) || isset( self::ends()[ $w[1] ] ) ) ) {
				return self::tail( $p, $w[4] );
			}
			if ( $i > 3 || self::never( $t, $i ) || ( $few && ( ! $w[6] || self::is_sold( $w[1] ) ) ) ) {
				break;
			}
			$max = $i + 1;
		}
		for ( ; $max > 0; $max-- ) {
			if ( self::ends_here( $p, $t[ $max - 1 ][3] ) ) {
				return $t[ $max - 1 ][3];
			}
		}
		return null;
	}

	/** Behind a street without a kind: the end of a line or a field, a town, or a word that goes on with something else. */
	private static function ends_here( string $p, int $at ): bool {
		$behind = ZDZ_Contact_Text::behind( $p, $at );
		if ( preg_match( '/^\s*(?:$|[\n\r,;|"<>{}\[\]()#\d!?\\\\⟦]|\.(?:\s|$)|[\'’]\s*(?:[,;)}\]]|$)|[\-–—]\s|(?i:in|on|at|to|for|by|near|behind|past|around|across|beside|next|with|from|is|are|was|has|have|will|would|can|could|should|it|we|they|he|i|you|not|so|if|when|where|who|which|but|because|off|out|first|then|again)\b)/u', $behind ) ) {
			return true;
		}
		$t = self::words( $p, $at, 4 );
		return $t && ( self::rests( $t[0][1] ) || self::town_at( $t, 0 ) > 0 );
	}

	/* ------------------------------------------------------------------ the streets of the customers the business has */

	/** The street of a customer on the business's own list, however it is written. See the head of the file. */
	public static function known( string $text, callable $fn ): string {
		$other = ZDZ_Contact_Text::in_plain_digits( $text, $fn, static function ( $t, $f ) { return self::known( $t, $f ); } );
		if ( null !== $other ) {
			return $other;
		}
		if ( ! preg_match( '/\d/', $text ) ) {
			return $text;
		}
		$list = self::customers()['at'];
		if ( ! $list ) {
			return $text;
		}
		return self::each_number( $text, static function ( $p, $n, $at ) use ( $list ) {
			return self::on_the_list( $p, $n, $at, $list );
		}, $fn );
	}

	private static function on_the_list( string $p, string $n, int $at, array $list ): ?int {
		$prev = $at > 0 ? $p[ $at - 1 ] : '';
		if ( '#' === $prev || '$' === $prev || ( '' !== $prev && false !== strpos( '.,:/', $prev ) && $at > 1 && ctype_digit( $p[ $at - 2 ] ) ) || preg_match( '/[€£]$/uD', ZDZ_Contact_Text::before( $p, $at, 4 ) ) ) {
			return null;
		}
		list( $no, $pos ) = self::house( $p, $n, $at );
		$no               = (int) $no;
		if ( ! isset( $list[ $no ] ) ) {
			return null;
		}
		$pos += preg_match( '/^,(?=\s)/', ZDZ_Contact_Text::behind( $p, $pos, 4 ) ) ? 1 : 0;   // "1450, Oak"
		$t    = self::words( $p, $pos, 10 );
		if ( ! $t || array_sum( array_column( array_slice( $t, 0, 2 ), 5 ) ) > 1 ) {
			return null;
		}
		$said = array();   // word by word, "Oak-Hollow" as two
		foreach ( $t as $w ) {
			foreach ( explode( '-', $w[1] ) as $x ) {
				$said[] = array( $x, $w );
			}
		}
		$names = array_map( static function ( $x ) { return explode( ' ', $x ); }, explode( "\n", $list[ $no ] ) );
		usort( $names, static function ( $a, $b ) { return count( $b ) <=> count( $a ); } );
		foreach ( array( 0, 1 ) as $skip ) {   // "1450 n. oak"
			if ( $skip && ! isset( self::DIRECTIONS[ $said[0][0] ] ) ) {
				break;
			}
			foreach ( $names as $w ) {
				$have = array_slice( $said, $skip, count( $w ) );
				if ( array_column( $have, 0 ) !== $w ) {
					continue;
				}
				$last = end( $have )[1];
				$end  = $last[3];
				$i    = array_search( $last, $t, true );
				$next = $last[3] === $last[4] || strlen( $last[0] ) < 4 ? ( $t[ $i + 1 ] ?? null ) : null;
				$kind = $next && ! $next[5] && ( isset( self::set( 'KINDS_ANY' )[ $next[1] ] ) || isset( self::ends()[ $next[1] ] ) || in_array( $next[1], array( 'loop', 'row', 'glen', 'pt', 'point', 'cv', 'cove', 'sq', 'square' ), true ) );
				if ( $kind ) {
					$end = $next[4];
				} else {
					$looks = ! array_filter( $w, static function ( $k ) { return ! isset( self::set( 'LOOKS' )[ $k ] ) && ! self::is_thing( $k ); } );
					$goods = $looks || ( ! self::is_house( (string) $no ) && ! array_filter( $w, static function ( $k ) { return ! self::is_sold( $k ); } ) );
					$many  = $next && ! $have[0][1][6] && self::counts( (string) $no, $w, '', array( $next ), true );   // "750 elm studs", though somebody lives at 750 Elm
					if ( $goods || $many || ( 1 === count( $w ) && ( $no < 100 || ( $no > 1949 && $no < 2050 ) ) ) || self::town_at( array_column( $have, 1 ), 0 ) === count( $w ) ) {
						continue;   // "1480 white" is a thing, "12 elm" may be twelve of something, "2026 summer" a season, and "930 springfield" half past nine
					}
					for ( $j = $i + 1; $j < $i + 4 && isset( $t[ $j ] ) && ! $t[ $j ][5] && $next; $j++ ) {
						if ( $j > $i + 1 && isset( self::set( 'KINDS_ANY' )[ $t[ $j ][1] ] ) ) {
							$end = $t[ $j ][4];   // "1450 Oak Ridge Rd" begins like the street of somebody on the list
							break;
						}
						if ( self::never( $t, $j ) || self::stops( $t[ $j ] ) ) {
							break;
						}
					}
				}
				return self::tail( $p, $end );
			}
		}
		return null;
	}

	/* ------------------------------------------------------------------ streets by the words around them */

	/** Streets that only the words around them tell. See the head of the file. */
	public static function around( string $text, callable $fn ): string {
		$other = ZDZ_Contact_Text::in_plain_digits( $text, $fn, static function ( $t, $f ) { return self::around( $t, $f ); } );
		if ( null !== $other ) {
			return $other;
		}
		if ( ! preg_match( '/\d/', $text ) ) {
			return $text;
		}
		return self::each_number( $text, array( __CLASS__, 'by_what_is_around' ), $fn );
	}

	/** Where the street that begins with this number ends, or null when nothing around it says that it is one. */
	private static function by_what_is_around( string $p, string $n, int $at ): ?int {
		if ( strlen( $n ) < 3 ) {
			return null;
		}
		$prev = $at > 0 ? $p[ $at - 1 ] : '';
		if ( ( '' !== $prev && false !== strpos( ':.,', $prev ) && $at > 1 && ctype_digit( $p[ $at - 2 ] ) ) || '$' === $prev || preg_match( '/[€£]$/uD', ZDZ_Contact_Text::before( $p, $at, 4 ) ) ) {
			return null;
		}
		list( $n, $pos, $bare ) = self::house( $p, $n, $at );
		$t = '0' === $n ? array() : self::words( $p, $pos, 7 );
		if ( ! $t || $t[0][5] > 1 || in_array( $t[0][1], array( 'and', 'by', 'x', 'y', 'plus', 'until', 'till', 'before', 'after', 'between' ), true ) ) {
			return null;
		}
		$hit = self::form( $p, $t );
		if ( null === $hit ) {
			return null;
		}
		list( $form, $k, $end ) = $hit;
		$s      = substr( $p, $at, $end - $at );
		$before = ZDZ_Contact_Text::before( $p, $at, 60 );
		$behind = ZDZ_Contact_Text::behind( $p, $end );
		$lines  = substr_count( $s, "\n" );
		if ( $lines > 1 || ( 1 === $lines && ! self::says_where( $before, true ) ) ) {
			return null;   // "paid 1250 / main street office"; "come to 1450 / oak st" is one
		}
		if ( ( self::town_at( $t, 0 ) === $k + 1 ) || ( 'any' !== $form && 5 === strlen( $n ) && isset( self::customers()['postal'][ substr( $n, 0, 3 ) ] ) ) ) {
			return null;   // "250 Springfield Hills" where that is a town; "62704 south Springfield": a postal code
		}
		if ( strlen( $n ) > 4 && 'any' !== $form && preg_match( '/^[^\n]{0,45}?\d\.\d\d/u', $behind ) && ! self::says_where( $before ) ) {
			return null;   // "10010 Sam Example, Springfield 62704, 1,295.00": a paper, a customer, and an amount
		}
		$house = self::is_house( $n );
		$here  = self::says_where( $before, true ) || ( $house && self::town_next( $behind ) );
		$yes   = false;
		switch ( $form ) {
			case 'road':
				$yes = $here || ( $house && ! ( 0 === $k && self::is_year( $n ) ) );   // "in 2026 highway 78 was closed"
				break;
			case 'any':
				$yes = self::is_street( $n, $t, $k, $before, $behind, $end > $t[ $k ][3] ) && ( $here || '#' !== substr( $before, -1 ) );
				break;
			case 'front':
				$soft = isset( self::set( 'FRONT_SOFT' )[ $t[0][1] ] ) || ! isset( array_fill_keys( ZDZ_Sealed::STREET_FIRST, true )[ $t[0][1] ] ) && ! isset( self::set( 'FRONT' )[ $t[0][1] ] );
				$yes  = ! $soft || ! $bare || self::says_where( $before ) || ( self::town_next( $behind ) && ! self::says_money( $before ) );
				break;
			case 'also':
				$next = self::words( $p, $end, 1 );
				$yes  = $here || ( ! self::says_paper( $before ) && ( ( $house && ! self::is_year( $n ) ) || self::town_next( $behind ) ) && ! ( $next && ! $next[0][5] && isset( self::set( 'BY_THE_HUNDRED' )[ $next[0][1] ] ) ) );   // not "1450 La Example flutes"
				break;
			case 'postal':
				$small = preg_match( '/^\S+\s+\p{Ll}/u', $s ) && preg_match( '/^[\s,]*\p{Lu}/u', $behind )
					&& ( strlen( $n ) > 4 || 0 === $k || 's' === substr( $t[0][1], -1 ) || self::rests( $t[0][1] ) );                                   // "10010 callback, Springfield 62704", not "1450 oak hollow, Springfield 62704"
				$few   = strlen( $n ) < 4 && 0 === $k && ! preg_match( '/^[^\n]{0,40}?\b[A-Z]{2}\b\.?[ ,]+(?:' . self::postal() . ')/u', $behind );   // "385 Examplemodel, Springfield 62704"
				$yes   = ! $small && ! $few && ! self::is_many( $s ) && ! self::says_paper( $before ) && ! self::says_money( $before ) && ! self::is_size( $n )
					&& ! preg_match( '/\b(?:jobs?|po|wo|work\s+order|project|ticket|case)\s+#?$/iuD', $before )
					&& array_filter( array_slice( $t, 0, $k + 1 ), static function ( $w ) { return ! self::is_sold( $w[1] ); } )
					&& ! array_filter( array_slice( $t, 0, $k + 1 ), static function ( $w ) { return in_array( $w[1], ZDZ_Private::BUSINESS, true ) && ! isset( self::ends()[ $w[1] ] ) && ! in_array( $w[1], array( 'the', 'of', 'and', 'farm', 'village', 'estate', 'estates', 'center', 'club', 'park', 'market' ), true ); } );
				break;
			case 'code':
				$yes = strlen( $n ) < 5 && ! self::is_size( $n ) && ! self::is_many( $s ) && ! self::says_paper( $before ) && ! self::says_money( $before );   // "302 Tamarack 62704"
				break;
			case 'ends':
				$kind = $t[ $k ][1];
				$ware = isset( self::set( 'TWO_MEANINGS' )[ $kind ] ) && array_filter( array_slice( $t, 0, $k ), static function ( $w ) { return self::is_thing( $w[1] ); } );   // "640 white tables sq"
				$yes  = ! self::says_paper( $before ) && ( $here || ( ! $ware && ( $house && preg_match( '/(?:^|\n)[^\S\n]*$/D', $before ) && preg_match( '/^[^\S\n]*(?:\n|$)/', $behind ) ) ) );
				break;
			case 'name':
				$yes = self::is_at_a_name( $p, $n, $s, $k, $end, $before, $behind );
				break;
		}
		return $yes ? $end : null;
	}

	/** What the words behind the number look like: [ form, its last word, where it ends ], the first that fits. */
	private static function form( string $p, array $t ): ?array {
		$nor   = self::set( 'NOT_IN_ONE' );
		$kinds = self::set( 'KINDS_ANY' );
		$last  = min( count( $t ), 6 ) - 1;
		$plain = 0;   // how many words from the first on may be a name's
		foreach ( $t as $i => $w ) {
			if ( isset( $nor[ $w[1] ] ) || ( 0 === $i && self::is_many_of_it( $w[1] ) && ! ( isset( $t[1] ) && isset( $kinds[ $t[1][1] ] ) ) ) ) {
				break;
			}
			$plain = $i + 1;
		}
		// "1450 example highway 101", "1450 route 9"
		foreach ( $t as $i => $w ) {
			if ( $i > 3 || $i >= $plain ) {
				break;
			}
			if ( in_array( $w[1], array( 'hwy', 'highway' ), true ) || ( 0 === $i && in_array( $w[1], array( 'route', 'rte' ), true ) ) ) {
				if ( preg_match( '/^[^\S\n]+\d{1,3}(?![\d.\/]|"?[^\S\n]*[x×])/u', ZDZ_Contact_Text::behind( $p, $w[4], 12 ), $m ) ) {
					return array( 'road', $i, self::tail( $p, $w[4] + strlen( $m[0] ) ) );
				}
				break;
			}
		}
		// "1450 oak st", "1450 OAK LOOP"
		for ( $i = 0; $i <= $last && $i <= $plain && $i < 6; $i++ ) {
			$w = $t[ $i ];
			if ( ( ( $i > 0 && ( isset( $kinds[ $w[1] ] ) || in_array( $w[0], array( 'LOOP', 'POINT', 'SQUARE', 'COVE', 'GLEN' ), true ) ) ) || self::is_compound( $w[1] ) ) && ! preg_match( '/^\.?\s*(?i:ft|feet)\b/', ZDZ_Contact_Text::behind( $p, $w[3], 8 ) ) && self::town_at( $t, $i ) < 2 ) {
				return array( 'any', $i, self::tail( $p, $w[4] ) );
			}
			if ( isset( $nor[ $w[1] ] ) ) {
				break;
			}
		}
		// "1450 via example", "1450 camino de la example"
		$d = isset( self::DIRECTIONS[ $t[0][1] ] ) && strlen( $t[0][1] ) < 3 ? 1 : 0;
		$f = self::front_at( $t, $d, true );
		if ( $f ) {
			$j = $d + $f;
			while ( isset( $t[ $j + 1 ] ) && $j < $d + $f + 3 && isset( self::set( 'LITTLE' )[ $t[ $j ][1] ] ) ) {
				$j++;
			}
			if ( isset( $t[ $j ] ) && ! isset( $nor[ $t[ $j ][1] ] ) && ! isset( self::set( 'VIA' )[ $t[ $j ][1] ] ) && ! ctype_digit( $t[ $j ][0][0] ) ) {
				for ( $i = $j + 1; $i < $j + 4 && isset( $t[ $i ] ) && ! $t[ $i ][5] && ! self::never( $t, $i ) && $t[ $i - 1 ][3] === $t[ $i - 1 ][4]; $i++ ) {
					if ( isset( $kinds[ $t[ $i ][1] ] ) ) {
						return array( 'front', $i, self::tail( $p, $t[ $i ][4] ) );   // "1450 via oak hollow place"
					}
				}
				return array( 'front', $j, self::tail( $p, $t[ $j ][3] ) );
			}
		}
		// "1450 La Example", "1450 Cerro Example"
		if ( $t[ $d ][6] ?? false ) {
			$a = $t[ $d ][1];
			if ( ( isset( self::set( 'FRONT_ALSO' )[ $a ] ) || preg_match( '/^ca[ñÑ]ada$/iu', $t[ $d ][0] ) ) && ( 'vista' === $a || ! self::town_at( $t, $d ) ) ) {
				$j = $d + 1;
				while ( isset( $t[ $j + 1 ] ) && $j < $d + 3 && ! $t[ $j ][6] && isset( self::set( 'LITTLE' )[ $t[ $j ][1] ] ) ) {
					$j++;
				}
				$k = -1;
				for ( ; isset( $t[ $j ] ) && $k < $d + 5 && $t[ $j ][6] && ! self::never( $t, $j ) && ! self::stops( $t[ $j ], true ) && ! ( $k >= 0 && $t[ $j ][5] ); $j++ ) {
					$k = $j;
					if ( $k - $d >= 3 ) {
						break;
					}
				}
				if ( $k > 0 ) {
					return array( 'also', $k, self::tail( $p, $t[ $k ][3] ) );
				}
			}
		}
		// "1450 Example Hollow, Springfield, IL 62704", "302 Tamarack 62704"
		$line = $plain;
		foreach ( array_slice( $t, 0, $plain ) as $i => $w ) {
			if ( $w[5] ) {
				$line = $i;
				break;
			}
		}
		if ( $line && preg_match( '/(?<![\p{L}\p{N}])' . self::postal_there() . '/u', ZDZ_Contact_Text::behind( $p, $t[0][3], 140 ) ) ) {
			for ( $i = 0; $i < min( $line, 5 ); $i++ ) {
				$end = self::unit_end( $p, $t[ $i ][3] );
				if ( self::postal_line( ZDZ_Contact_Text::behind( $p, $end, 100 ) ) ) {
					return array( 'postal', $i, $end );
				}
			}
			for ( $i = 0; $i < min( $line, 3 ) && $t[ $i ][6] && ! self::never( $t, $i ) && ! self::stops( $t[ $i ] ); $i++ ) {
				if ( preg_match( '/^[ ,\t]{1,3}(?:' . self::postal() . ')(?![\p{L}\p{N}]|[.,]\d)/u', ZDZ_Contact_Text::behind( $p, $t[ $i ][3], 24 ) ) ) {
					return array( 'code', $i, $t[ $i ][3] );
				}
			}
		}
		// "1450 Oak Ridge"
		$also = self::set( 'KINDS_ALSO' ) + self::ends();
		for ( $i = 1; $i <= $last && $i <= $plain && $i < 5; $i++ ) {
			if ( isset( $also[ $t[ $i ][1] ] ) ) {
				return array( 'ends', $i, self::tail( $p, $t[ $i ][3] ) );
			}
			if ( isset( $nor[ $t[ $i ][1] ] ) ) {
				break;
			}
		}
		// "1450 Oak Hollow"
		$k = -1;
		for ( $i = 0; $i < min( $line, 3 ) && $t[ $i ][6] && ! self::never( $t, $i ) && ! self::stops( $t[ $i ] ); $i++ ) {
			$k = $i;
		}
		return $k < 0 ? null : array( 'name', $k, $t[ $k ][3] );
	}

	private static function unit_end( string $p, int $at ): int {
		return preg_match( '/^' . self::UNIT . '/u', ZDZ_Contact_Text::behind( $p, $at, 60 ), $m ) ? $at + strlen( $m[0] ) : $at;
	}

	/** Behind a street: a town and its postal code ("Springfield, IL 62704", "75001 Exempleville"). */
	private static function postal_line( string $behind ): bool {
		$code = self::postal_there();
		if ( preg_match( '/^[ ]*[,\n][ \n]*(?:(?:\p{L}[\p{L}.\'’\-]*[ ]?){1,3}[ ,\n]*(?:\p{L}{2,20}\.?[ ,]+)?' . $code . '|' . $code . '[ ]+\p{Lu}\p{L}+)/u', $behind ) ) {
			return true;
		}
		$t = self::words( $behind, 0, 4 );
		$n = self::town_at( $t, 0 );
		return $n > 0 && 1 === preg_match( '/^\.?[ ,\n]*(?:\p{L}{2,20}\.?[ ,]*)?' . $code . '/u', substr( $behind, $t[ $n - 1 ][3] ) );
	}

	/** "job at 1450 Oak tomorrow" and "customer at 1450 Example", not "2 lamps at 385 Example", "we're at 412 Google reviews", or "ads at 1204 Clicks". */
	private static function is_at_a_name( string $p, string $n, string $s, int $k, int $end, string $before, string $behind ): bool {
		if ( ! self::says_where( $before, true ) ) {
			return false;
		}
		if ( self::town_next( $behind ) || self::says_home( $before ) ) {
			return true;
		}
		$at    = 1 === preg_match( '/(?:([\p{L}\'’\-]+|\d{1,3})\s+)?\bat\s*$/iuD', $before, $m );
		$who   = self::key( $m[1] ?? '' );
		$sold  = '' !== $who && ( ctype_digit( $who ) || self::is_goods( $who ) );
		$price = $at && 0 === (int) $n % 5 && ( $sold || in_array( $who, array( 'ea', 'each', 'pcs', 'one', 'ones' ), true ) );
		$whose = ( $sold && ! ctype_digit( $who ) ) || in_array( $who, explode( ' ', 'customer customers cust client clients owner lady guy crew install installer installers installed measure measured repair repaired service serviced services meet appt appointment parked arrive arrived done finished delivery onsite site she he her his be job jobs' ), true );
		$weak  = $at && ( strlen( $n ) < 4 || ( ! $whose && $k < 1 ) );
		return ! $price && ! $weak && ! self::is_time( $s ) && ! self::is_many( $s ) && self::ends_here( $p, $end );
	}

	/** "1450 oak dr" is a street; "525 hard drive", "150 one way", "1200 pine st studs", and what the business lists among its things are not. $k: the kind among $t. $tail: a dot, a direction, or a unit behind it. */
	private static function is_street( string $n, array $t, int $k, string $before, string $behind, bool $tail ): bool {
		$raw  = $t[ $k ][0];
		if ( self::is_compound( $t[ $k ][1] ) ) {
			return true;
		}
		$low  = strtolower( $raw );
		$name = array_slice( $t, 0, $k );
		$full = self::SHORT[ $low ] ?? $low;
		$here = self::says_where( $before ) || ( self::is_house( $n ) && self::town_next( $behind ) );
		$last = $name[ $k - 1 ][1];
		if ( in_array( $last, explode( ' ', self::NO_STREET[ $full ] ?? '' ), true ) && ( ! $here || in_array( $low, array( 'place', 'way', 'court', 'circle', 'terrace' ), true ) ) ) {
			return false;   // "at 1450 cross st" is a street; "at 1030 one way" is not
		}
		$keys  = array_column( $name, 1 );
		$small = ! array_filter( $name, static function ( $w ) { return $w[6]; } );
		if ( ! $tail && ! self::says_where( $before ) && ( self::counts( $n, $keys, $low, self::words( $behind, 0, 1 ), $small ) || ( ! $here && self::is_own_phrase( array_merge( $keys, array( $low ) ) ) ) ) ) {
			return false;
		}
		$own  = self::is_own_short( $low );
		$sold = ! array_filter( $name, static function ( $w ) use ( $own ) { return ! self::is_sold( $w[1], ! $own ) && ! isset( self::set( 'KINDS' )[ $w[1] ] ); } );
		$has  = static function ( callable $is ) use ( $name ) { return (bool) array_filter( $name, static function ( $w ) use ( $is ) { return $is( $w[1] ); } ); };
		$two  = $own || isset( self::set( 'TWO_MEANINGS' )[ $low ] );
		$main = $two && ! $sold && self::is_house( $n ) && ! array_filter( $keys, static function ( $k ) { return ! self::is_sold( $k ) || self::is_thing( $k ); } );   // "1450 main circle"
		if ( $main && ! self::says_paper( $before ) ) {
			return true;
		}
		if ( ! $sold || ! $two ) {
			if ( $own && ! $here && self::is_size( $n ) && ( 1 === $k || $has( static function ( $x ) { return self::is_sold( $x ); } ) ) ) {
				return false;   // one of its things, as wide and high as the number says
			}
			// an English word in small letters ("drive", "way", "place") ends a street only where something ends or a place goes on
			$next = self::words( $behind, 0, 1 );   // "1450 example court windows"
			return ! in_array( $raw, array( 'drive', 'way', 'place', 'court', 'circle' ), true ) || $here || $tail
				|| ( self::is_house( $n ) && $next && ( isset( self::set( 'NO_MANY' )[ $next[0][1] ] ) || isset( self::set( 'HOUSE_HAS' )[ $next[0][1] ] ) ) )
				|| 1 === preg_match( '/^\s*(?:$|[\n,.;:)\]|!?"\'’⟦]|#?\d|(?i:unit|apt|ste|suite|at|on|in|by|for|and|is|was|has|needs|wants|called|calls|says|said|customer|client|owner|homeowner|today|tomorrow|gate|code|call|phone|cell|near|between|off|' . implode( '|', ZDZ_Private::CALENDAR ) . ')\b)/u', $behind );
		}
		if ( $here && ( self::is_house( $n ) || self::says_where( $before, true ) ) ) {
			return true;    // "delivered at 210 spring ct", "1450 french sq, springfield"
		}
		// "1450 spring ct" may be somebody's house, "1450 oak ct 640" is a row of a price list
		$price = 1 === preg_match( '/^[^\S\n]*(?:[:.\-–—|][^\S\n]*)*\$?(?!\d{5}\b)\d{1,3}(?:,?\d{3})?(?![\d\-])/u', $behind );   // the end of one row, and the next
		return self::is_house( $n ) && ! $has( static function ( $x ) { return self::is_thing( $x ); } ) && ! self::says_paper( $before ) && ! $price;
	}

	/**
	 * A number, words, and an English street word, as countries outside North America write them (ZDZ_Contact_Text::addresses()): is it
	 * what is sold, counted, or said, and no house: "3 Racing Green chairs", "12 forest green" of a paint shop, "14 days from the road"?
	 * $level: how sure the street word is, and $own: whether it is one of these countries' (data/street-words.php).
	 */
	public static function is_count( string $no, string $name, string $kind, string $level, bool $own, string $before, string $behind ): bool {
		$raw   = explode( ' ', (string) preg_replace( '/[ ]+/', ' ', $name ) );
		$keys  = array_map( static function ( $x ) { return self::key( trim( $x, '.' ) ); }, $raw );
		$caps  = mb_strtoupper( $name, 'UTF-8' ) === $name && strlen( $name ) > 2;
		$small = $caps || array_filter( $raw, static function ( $x ) { return ! preg_match( '/^(?:\p{Lu}|\d|(?:of|the|de|la)$)/u', $x ); } );
		$here  = self::says_where( $before ) || 1 === preg_match( self::LABEL, $before );
		$town  = self::town_next( $behind ) || ( preg_match( '/^[\s,]{1,3}(?:\p{L}[\p{L}\-]+[ ,]+){0,3}?([\p{L}\d]{2,4}[ ]?[\p{L}\d]{3,4})(?![\p{L}\d])/u', $behind, $m ) && '' !== ZDZ_Contact_Text::land_of( $m[1] ) );
		$next  = self::words( $behind, 0, 1 );
		if ( preg_match( '/\d["\'”]?[^\S\n]*[x×][^\S\n]*$/iuD', $before ) || ( ! $here && self::counts( $no, $keys, $kind, $next, (bool) $small, 'words' === $level ) ) ) {
			return true;
		}
		if ( $here || $town ) {
			return $small && ! $own;
		}
		if ( 'words' === $level && $next && self::is_many_next( $next[0] ) && preg_match( '/^[^\S\n]+\S+[^\S\n]+(?:(?:at|for)[^\S\n]+)?(?:[£€$]\s?\d|\d+[^\S\n]?[x×])/iu', $behind ) ) {
			return true;    // "2 Garden Walk gates 900 x 1200 mm"
		}
		if ( 'words' === $level && preg_match( '/^[^\S\n]*(?:@|(?:at|for)[^\S\n]+[£€$]?\d|[£€$]\s?\d|\d+[^\S\n]?[x×])/iu', $behind ) ) {
			return true;    // "2 Olive Green at 450"
		}
		$goods = self::trade()['goods'];
		if ( self::is_own_phrase( array_merge( $keys, array( $kind ) ) ) || ( 'behind' !== $level && isset( $goods[ $kind ] ) && ! array_filter( $keys, static function ( $k ) use ( $goods ) { return ! isset( $goods[ $k ] ); } ) ) ) {
			return true;    // what the business sells
		}
		if ( ! $small ) {
			return false;
		}
		// small letters or capitals: only this country's words, and no sentence
		$said = 'the' === $keys[0] ? array_slice( $keys, 1 ) : $keys;
		$ends = 1 === preg_match( '/^\s*(?:$|[\n,.;:)\]|!?"⟦])/u', $behind );
		if ( ! $own || array_filter( $said, static function ( $k ) { return isset( self::set( 'NOT_IN_ONE' )[ $k ] ) || self::rests( $k ) || self::is_many_of_it( $k ) || in_array( $k, array( 'bed', 'bedroom', 'storey', 'story', 'mph', 'ton', 'tonne', 'seater' ), true ); } ) ) {
			return true;
		}
		if ( ! array_diff( $said, array( 'lane', 'way', 'street', 'road' ) ) ) {
			return ! ( $keys !== $said && $ends );    // "3 lane road", "2 way street"; but "7 the avenue"
		}
		$sold = ! array_filter( $said, static function ( $k ) { return ! self::is_sold( $k ) || isset( self::set( 'LOOKS_AND_STREETS' )[ $k ] ); } );
		return 'words' === $level || ( $sold && ( 'ending' === $level || '1' === $no ) ) || ( 'ending' === $level && ! $ends );
	}

	/* ------------------------------------------------------------------ what the words around a number say */

	/** "4417 Users", "5000 Postcards": one word, and there are many of it. */
	private static function is_many( string $s ): bool {
		return 1 === preg_match( '/^\d+\s+\p{L}{2,}s$/u', $s );
	}

	/** Can the number in front of these words be the time ("1030", "920")? */
	private static function is_time( string $s ): bool {
		return 1 === preg_match( '/^(?:[1-9]|1[0-2])[0-5][05](?!\d)/', $s );
	}

	/** Do these words, right before a number, say where something is ("installed at", "address:", "go to")? Not "up to", "for", "change to", or "look at". $line: in the same line. */
	private static function says_where( string $before, bool $line = false ): bool {
		return 1 === preg_match( '/\b(?:(?<!look |looks |looked |looking |start |starts |starting |sold |priced |quoted )at|near|behind|address|addr|site|located|lives?|living|visit|(?:go|goes|going|went|come|coming|drive|driving|drove|be|get|out|over)\s+to)\b' . ( $line ? '(?:[^\S\n]|[:.#\-])*' : '[\s:.#\-]*' ) . '$/iuD', $before );
	}

	/** ... that somebody lives there, or that it is an address? */
	private static function says_home( string $before ): bool {
		return 1 === preg_match( '/\b(?:address|addr|site|locat(?:ed|ion)|live[sd]?|living|deliver(?:ed|y)?|ship(?:ped|ping)?|direcci[oó]n|vivo|vive|domicilio|adresse|visit)\b[^\d\n]{0,14}$/iuD', $before );
	}

	/** Is a town or a postal code the next thing, also in the next cell of a table? */
	private static function town_next( string $behind ): bool {
		if ( ! preg_match( '/^\s*(?:[,;|\/\-–—]\s*|in\s+)?/u', $behind, $m ) ) {
			return false;
		}
		$rest = substr( $behind, strlen( $m[0] ) );
		if ( '' === $rest || ( '' === $m[0] ) ) {
			return false;
		}
		return 1 === preg_match( '/^(?:' . self::postal() . ')(?![\p{L}\p{N}])/u', $rest ) || self::town_at( self::words( ' ' . $rest, 0, 4 ), 0 ) > 0;
	}

	/** Do these words, right before a number, say that it is a paper's or an item's ("Estimate 10010", "invoice #", "SKU")? */
	private static function says_paper( string $before ): bool {
		return 1 === preg_match( '/(?:\b(?:estimates?|est|invoices?|inv|quotes?|leads?|orders?|number|no|nr|items?|sku|upc|pn|part|model|serial|tracking|id)\b[^\p{L}\d]{0,4}|#\s?)$/iuD', $before );
	}

	/** ... that it is money, or how many went out ("paid 1450 via ...", "deposit 750 ...")? */
	private static function says_money( string $before ): bool {
		return 1 === preg_match( '/\b(?:paid|pd|pays?|deposit|dep|refund(?:ed)?|received|rec\'?d|charged?|billed|collected|sent|shipped|mailed|wired|owes?|owed|balance|total|price[ds]?|costs?|quoted|invoiced)\b[^\p{L}\d\n]{0,3}$/iuD', $before );
	}
}
