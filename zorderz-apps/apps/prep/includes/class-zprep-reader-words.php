<?php
/**
 * Zorderz Prep — the words a job's notes may be sent to the Ai with.
 *
 * ZPREP_Reader_Cover lets a line of a note leave only when every word on it is on a list. The lists are here, and only
 * here. The ones in this file are what any workshop shares: how a size, a shape, a colour and a part of a building are written, and
 * plain ordinary English. What the business itself calls its pieces, its colours and its products is the business's:
 *
 *   - the names, other names, unit nouns, subtypes and brands of its catalog (Item Engine), the words of Prep's own kinds
 *     of piece, and the colours of its rolls;
 *   - its words for things and its plain words (Identity Pack catalog.yml vocabulary.things, vocabulary.plain_words);
 *   - option zprep_reader_words (Prep's settings page, or catalog.yml prep.reader_words), filter zprep_reader_words:
 *       pieces       what it cuts, the shapes it calls by its own names, and what they go on, over or around;
 *       colors       colours beyond the ordinary ones;
 *       brands       product and brand names: always written with a capital, so they are held to the rules of a name;
 *       short_forms  two to five letters its notes write in capitals: in capitals, never taken for a person;
 *       ordinary     any other word its notes use that is nobody's name (what a place is like, a tool, a way of working).
 *
 * A word that says a person, a way to reach one, a way in or money (HELD) can never be added: a line with one is held
 * back whatever else is on it. The few that are also things a shop makes (LIFTED: "sign", "card") may be, as pieces. A
 * business word that is also a first name or a surname (the kernel's census lists) gets
 * the rules a name gets, unless the business named it in vocabulary.plain_words ("never a name here").
 *
 * The lists are English, as the reader's instructions are. Pure apart from the options, the catalog and the filters.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Reader_Words {

	/** The business's own words: { pieces, colors, brands, short_forms, ordinary }, each a list of single words. */
	const OPT = 'zprep_reader_words';

	const KINDS = array( 'pieces', 'colors', 'brands', 'short_forms', 'ordinary' );

	/** The most words one list may hold, and the longest word. */
	const MAX_WORDS = 400;

	/* ─────────────────────────────────────────────────────────────────
	 * The lists. Lower case, one space between words.
	 * ────────────────────────────────────────────────────────────────── */

	/** Things: shapes, colours, materials, parts of a piece, parts of a building, and the words of measuring. */
	const THINGS = 'round rounds circle circles circular cir half quarter full square squares sq rectangle rectangles rectangular'
		. ' triangle triangles triangular oval ovals octagon octagonal hexagon hexagonal trapezoid diamond semicircle semi arch arched'
		. ' upper lower low high flat large small medium xl xxl under'
		. ' white black brown bronze tan gray grey beige almond ivory cream silver charcoal copper green red blue sand clay gold yellow'
		. ' orange pink purple navy dark light color colour colors colours finish paint painting painted unpainted primed blk wht brn'
		. ' glass fabric metal steel aluminum aluminium galvanized stainless fiberglass plastic vinyl rubber foam leather canvas wood'
		. ' wooden plywood acrylic board boards panel panels strip strips frame frames handle handles hinge hinges guard cap caps tile tiles pipe'
		. ' pipes post posts block blocks space spaces step steps torn spare spares wrap rail rails bracket carpet curtain curtains'
		. ' brackets drawer drawers shelf shelves cabinet cabinets countertop countertops lid lids liner liners sleeve sleeves bay bays'
		. ' wall walls deck decks decking ceiling ceilings stair stairs'
		. ' appliance appliances bathtub blind blinds drain drains dryer faucet faucets filter filters fixture fixtures grout heater heaters hose'
		. ' hoses linoleum mesh mirror mirrors mulch outlet outlets oven planter planters rug rugs screen screens shutter shutters sink sinks'
		. ' switch switches table tables toilet toilets tub tubs valve valves washer washers wire wires'
		. ' closet closets hallway hallways garage garages attic attics kitchen bathroom bath bedroom bedrooms laundry living dining patio porch'
		. ' balcony basement chimney chimneys duct ducts gutter gutters skylight skylights vent vents'
		. ' entry door doors window windows gate fence yard driveway house home building shed barn roof roofs story stories level floor ground'
		. ' row rows corner corners inside outside interior exterior top tops bottom front back side sides left right middle center centre'
		. ' rear north south east west point pt'
		. ' size sizes qty quantity count each piece pieces pcs set sets pair pairs total inch inches ft foot feet wide width tall height'
		. ' long length deep depth run runs section sections area sqft linear measure measured measurement measurements dimension'
		. ' dimensions approx cut cuts cutting fit fits fitted install installed installation installing installs remake remakes replace'
		. ' replaced replacement remove removed add added adding extra additional adjust adjusted adjustment adjustments base detailed line'
		. ' lines item items note notes salesperson internal context estimate estimates type types style styles shape shapes standard'
		. ' custom all';

	/** Ordinary words a note is written with. In lower case none of them is taken for part of a name on the books. */
	const ORDINARY = 'a able about above access across address after afternoon again against agree agreed alarm almost along already also although always'
		. ' am an and another answer any anyone anyway apart apply appointment approve approved approximately apr april are around arrive'
		. ' arrived as asap ask asked asking at attention attn aug august available bad balance be because been before behind being below best'
		. ' better between big bigger block book booked both box bring brought but by call called calling calls came can cancel canceled'
		. ' cancelled card cash cell change changed changes check checked checking client clients clockwise close closed code codes come comes'
		. ' concern concerns confirm confirmed contact cost costs could counter couple crew current customer customers dad date dates daughter'
		. ' day days dear dec december decide decided decline declined deposit detail details did different do does doing done dont double down'
		. ' dozen dr due during early easy edge edges eight either eleven else email emailed end ends entire estimator etc even evening ever'
		. ' every everyone exactly existing far father feb february few fewer final find fine first five for foreman found four fourth fri'
		. ' friday from full further fyi gap gaps gated gave get gets give given go goes gone good got great guy guys had hard has have having'
		. ' he heavy hello her here hey hi higher him his hold holding hole holes homeowner homeowners hour hours how however husband i if im'
		. ' important in info information initial inside installer installers instead into invoice is issue issues it its ive jan january job'
		. ' jobs jul july jun june just keep keeps kept key keypad keys knew know knows lady larger last late later lead leads least leave left'
		. ' less let lets level like liked likely likes list little lock lockbox locked longer look looked looks lot lots made make makes man'
		. ' manager many mar march material materials may maybe me meet mention mentioned message met midnight might minute minutes miss mobile'
		. ' mom mon monday month months more morning most mother move moved moving mr mrs ms much must my name names narrow near need needed'
		. ' needs neighbor neighbors neighbour neighbours neither never new next night nine no nobody none noon nor not noted nov november now'
		. ' number numbering numbers oct october of off office often ok okay old on once one only onsite open opening openings or order ordered'
		. ' orders original other others otherwise our out over own owner owners paid part parts pay payment pending people per person phone'
		. ' place places plan planned please possible prefer preferred prefers previous price prices pricing primary prior probably problem'
		. ' problems project projects property put question questions quote quoted re ready reason recolor remaining remeasure remeasured'
		. ' remember rep required reschedule rescheduled resize rest roll rolls roughly said sales same sat saturday saw say says schedule'
		. ' scheduled second second-story see seen send sending sent sep sept september seven several shall she sheet sheets shop short shorter'
		. ' should show showed shown sign signed since single single-story sir site six skip skipped smaller so some someone sometimes son soon'
		. ' sorry source speak special spoke spot spots spouse start started starting still stock stop stopped story strip stuff such sun sunday'
		. ' sure take taken takes talk talked taller team tech technician techs tell ten tenant tenants text texted than thank thanks that thats'
		. ' the their them then there theres these they thick thin thing things think thinks third this those though thought three through thu'
		. ' thur thurs thursday time times to today together told tomorrow tonight too took toward tried triple truth try tue tues tuesday'
		. ' twelve two two-story unable under unit units unless until up update updated us use used using usually very via visit visits'
		. ' voicemail vs wait waited waiting want wanted wants was way ways we wed wednesday week weekend weeks went were what when where'
		. ' whether which while who whole whom whose why wider wife will with without woman work worked working works worse worst would yeah'
		. ' year years yes yesterday yet you your zero';

	/** More of them, the ones a job is talked about in: in lower case, too, one that is part of a name on the books is taken for it. */
	const JOB_WORDS = 'accepted actual actually advanced apiece app areas attached auto automatically based basic batch bent beside blocked bundle'
		. ' bundles choice correct corrected correction cover covered covers ct damage damaged deduct delete deliver delivered delivery'
		. ' description detached dia diam diameter dim dims drop duty e ea earlier everything except excluding face faces facing field'
		. ' fold folded folds gauge gloss glossy guest h hem ht hvac id include included includes increase l label labels labor'
		. ' labour len lf located location main match matte minus missed missing mount n nothing oc od offcut offcuts omit onto option'
		. ' optional pack packed page pc photo photos pickup pitch plus priced promoted radius reach really recheck recolour record'
		. ' recorded recount recounted recut reduce repair repaired repairs replaced replaces request requested reworded rough rush s saved'
		. ' scrap seam seams separate sf shade sketch sketches stay stays subtotal swap swing sync t tax taxes tbd template thickness tight'
		. ' timing trigger trim typ upgrade verified verify view w waste wd within written wrong x';

	/** Listed words that are also people's names: with a capital they get every rule a name gets. (A name on no list never leaves at all.) */
	const NAMEY = 'almond april august back best black block blue board bottom box brown card cash center centre check clay close copper cream crew day'
		. ' diamond early east edge face field fine foot foreman friday gate glass gold good gray green grey guest guy hard high house ivory'
		. ' jan june key keys kitchen last light liner little lock long look low main matte may more mount new noon north old orange pack page'
		. ' part parts pink pipe pipes place post price prior ready red rolls rush sales sand see shade sheets short side sides silver small son'
		. ' south stair steel stock story sun tan wall walls way weeks west white will wood wooden';

	/** Words a street, a road or a place is named with. */
	const STREETS = 'street st road rd avenue ave drive dr lane ln way court ct boulevard blvd place pl circle cir terrace ter trail trl highway'
		. ' hwy parkway pkwy valley ridge hill hills lake creek ranch point row bay park'
		. ' square heights glen grove springs';

	/** HELD: a person, a way to reach one, a way in, or money. A line with one of these never leaves. */
	const HELD = 'mr mrs ms miss dr sir madam dear hello hi hey thanks thank sorry call called calling calls said say says tell told ask asking'
		. ' spoke speak talk talked meet met email emailed text texted voicemail message phone cell mobile contact wife husband spouse son daughter'
		. ' mom dad mother father neighbor neighbour neighbors neighbours manager guy guys lady man woman person people someone anyone everyone'
		. ' nobody name names address number numbers code codes key keys lock locked lockbox alarm keypad password sign signed pay paid payment cash'
		. ' card deposit balance dob born birthday';

	/** HELD words that are also things a shop makes: one the business lists as a piece, or has in its catalog, is a piece ("sign", "name plate"). */
	const LIFTED = 'sign card text name names number numbers';

	/** Held to the same on a line with a number or a covered detail; in a plain sentence they are ordinary words. */
	const HELD_BY_A_NUMBER = 'asked price prices cost costs quote quoted';

	/**
	 * A role is not a name when it is the one who acts, right before a person's verb ("Customer asked", "Owners want"),
	 * unless this note's own customer is called so. Anywhere else ("Customer: ...", "Customer is ...") it keeps every rule.
	 */
	const ACTORS = 'customer customers client clients homeowner homeowners owner owners tenant tenants installer installers';

	/** The label that opens a line of a saved change ("Why: ..."): there, and only there, no part of a name the site knows. */
	const OPENING_LABELS = 'why';

	/** Ordinary words nobody is called: in lower case, no part of a name the site knows (a "... Repair" on the books). */
	const EVERYDAY = 'repair repairs repaired based damage damaged';

	/** Things that may stand right after a covered detail ("the [private 1] house", "[private 1] add 2"). Lower case only. */
	const AFTER_COVER = 'house home install installed installation remake estimate add added adding remove removed replace replaced cut measure measured';

	/** The HELD words that may stand right before a detail that is already covered ("Mr. [private 1]", "called [private 1]"). */
	const BEFORE_COVER = 'mr mrs ms miss dr sir madam call called calling calls spoke speak talk talked meet met email emailed text texted tell told'
		. ' ask asked asking said say says wife husband spouse name contact phone cell mobile number code key lockbox alarm keypad password address';

	/** A held line with one of these may change a row, so the office is shown it. */
	const SIGNAL = 'add added adding remove removed more less fewer extra additional instead change changed delete drop omit swap replace replaced'
		. ' recolor recolour resize recut remake need needs needed want wants wanted skip cancel minus plus another double none only missed wrong'
		. ' correction correct';

	/** Numbers in words: a held line with one may change a row. */
	const NUMBER_WORDS = 'one two three four five six seven eight nine ten eleven twelve dozen';

	/** Before a person's verb these are not a person's name. */
	const ROLES = 'customer customers client clients owner owners homeowner homeowners tenant tenants crew installer installers tech techs office sales'
		. ' estimator they we it he she';

	/** Days and months written out: "install on Friday" is never a person. */
	const DAYS = 'monday tuesday wednesday thursday friday saturday sunday january february july september october november december mon tue tues wed'
		. ' thur thurs fri sat feb apr jul aug sep sept oct nov';

	/** ... and the ones that are also people's names: these get every rule a name gets. */
	const NAME_DAYS = 'sun jun thu march mar dec';

	/** With a capital these are a first name or a short day or month, and no measurement needs them: the line is held. */
	const NEVER_CAPITAL = 'will may april june august jan sun jun thu march mar dec';

	/** What a colour is said of: "Brown for the walls", "White on the doors". The business's pieces belong here too. */
	const COLOURABLE = 'wall walls ceiling ceilings kitchen bedroom garage attic attics bay bays house roof roofs gutter gutters shutter shutters door'
		. ' doors window windows panel panels piece pieces frame frames shelf shelves cabinet cabinets drawer drawers rest others';

	/** A room, a side or a part of the property: "Garage door", "Back yard", "Kitchen window" are places, not people. */
	const PLACES = 'top bottom front back side sides left right middle center centre rear north south east west corner corners inside outside interior'
		. ' exterior upper lower garage kitchen bathroom bath bedroom closet hallway laundry living dining patio porch balcony basement entry attic deck house'
		. ' home roof building shed barn yard gate fence driveway door doors window windows new old little small short long main guest last more';

	/** Ordinary words of a billing item's name, which is written in Title Case. A closed list: no name is on it. */
	const ITEM_NAME = 'tax taxes included basic optional premium deluxe service services labor labour removal repair repairs existing';

	/** Things that are what somebody does, or a word about the job: no evidence that the capital beside them is a thing. */
	const DOING = 'add added adding remove removed replace replaced replacement install installed installation installing installs remake remakes cut'
		. ' cuts cutting fit fits fitted measure measured adjust adjusted adjustment adjustments paint painting note notes estimate estimates house'
		. ' home building';

	/** Things for counting and sorting: they may open a sentence and stand before a thing ("All White", "Total: 31"). */
	const GENERIC = 'count total approx standard custom all each extra additional type types style styles line lines item items base detailed'
		. ' salesperson internal context size sizes qty quantity piece pieces pcs set sets pair pairs measurement measurements dimension dimensions'
		. ' section sections area full';

	/** The ordinary colours. */
	const COLOURS = 'white black brown bronze tan gray grey beige almond ivory cream silver charcoal copper green red blue sand clay gold yellow orange'
		. ' pink purple navy';

	/** Ordinary words that are the subject of a sentence about pieces ("This needs 2 more", "Each has 3"). */
	const SUBJECTS = 'this that these those there each both all some one two three four five six seven eight nine ten everything nothing rest most many'
		. ' half none another other others same first second third fourth last next new old job order material stock it they we he she customer'
		. ' customers client clients owner owners homeowner homeowners tenant tenants crew installer installers tech techs office sales estimator';

	/** Ordinary words that may open a line before a number, a colon or a dash, or stand alone ("Need 2 more", "Also: 3 white"). */
	const OPENERS = 'need needs also plus minus only about use make order change changed check skip drop delete omit swap reduce increase record'
		. ' remeasure recount recut verify first second third next last other another just still maybe probably now final correction corrected actual'
		. ' wrong missed same both then and or but yes ok okay see with for per from etc tbd total attn fyi re do dont not no if when where while after'
		. ' before until since so to in on at by of as is are was be please put keep leave let get go have has had should could would can might must'
		. ' around over above below between behind near different new old big double single triple more less fewer least waiting ready done'
		. ' pending sorry remember confirm confirmed upgrade trim deduct match rush you my why note notes location updated';

	/** Written in capitals these are never a person ("color TBD"). */
	const ACRONYMS = 'hvac ac lf sf tbd oc id od';

	/** Things that say nothing about a row by themselves: a held line with only these is not shown. */
	const QUIET = 'house home building install installed installation installing installs note notes line lines item items estimate estimates base detailed'
		. ' internal context salesperson all door doors gate fence yard driveway level floor story stories inside outside interior exterior';

	/** Always fine with a capital, or alone in capitals: a compass letter, a day, a month, a measure. */
	const CAPITALS_OK = 'n s e t i ok am pm hvac ac w h l x monday tuesday wednesday thursday friday saturday sunday mon tue tues wed thu thur thurs fri'
		. ' sat sun january february march july september october november december feb mar apr jun jul aug sep sept oct nov dec';

	/** Things that are also surnames or street words. Only these, and the business's own pieces and colours, are ever opened from a sealed run. */
	const SURNAME_THINGS = 'wall walls attic deck decks roof arch arched round circle circles circular cir half quarter'
		. ' full square squares sq rectangle rectangular triangle triangular oval strip strips panel panels bay bays post posts upper lower low high flat'
		. ' large small octagon octagonal hexagon hexagonal trapezoid diamond semicircle white black brown bronze tan gray grey beige almond ivory cream'
		. ' silver charcoal copper green red blue sand clay gold yellow orange pink purple navy steel galvanized stainless glass wood board boards frame'
		. ' frames painted unpainted primed dark light under';

	/** Words that may stand beside them in a "count and words" run ("2 Small Square"). */
	const PHRASE = 'top bottom front back side left right middle row rows point pt color colour colors colours finish type style shape size qty quantity';

	/** Things that are also an everyday first name ("Clay Brown 12 x 24" is a person). */
	const FIRST_NAME_THINGS = 'clay';

	/** A plural thing that may open a line as its heading ("Panels to cut: ..."). The business's plural pieces belong here too. */
	const HEADINGS = 'cabinets doors drawers faucets panels pieces rugs shelves tiles windows';

	/** Things nobody is called, which are fitted: "Panel Installation" is a job's name, not a person's. The business's pieces belong here too. */
	const FITTED = 'panel panels window windows door doors cabinet cabinets shelf shelves drawer drawers countertop countertops carpet curtain curtains'
		. ' appliance appliances blinds faucet faucets fixture fixtures gutters rugs shutters sinks skylight skylights';

	/* ─────────────────────────────────────────────────────────────────
	 * The business's own words
	 * ────────────────────────────────────────────────────────────────── */

	/** @var array|null this request's business words: { pieces, colors, brands, short_forms, ordinary, plain } => sets. */
	private static $own = null;
	/** @var array<string,array<string,int>> the lists above as sets, built when first asked. */
	private static $sets = array();
	/** @var array<string,true> the names of the business's items and kinds of piece, whole, as as_a_name() writes them. */
	private static $items = array();
	/** @var array<string,string> what known() answered this request. */
	private static $memo = array();
	/** @var array|null this request's places: { words, phrases }. */
	private static $towns = null;
	/** @var array<string,true>|null this request's region_words(). */
	private static $region = null;
	/** @var array<string,string> this request's patterns made from the lists. */
	private static $alts = array();

	/** Read the options, the catalog and the filters again (after they change; the suites). */
	public static function flush(): void {
		self::$own   = null;
		self::$items = array();
		self::$memo  = array();
		self::$towns  = null;
		self::$region = null;
		self::$alts   = array();
	}

	/** One word as the lists hold it: lower case, no possessive, no apostrophe. */
	public static function bare( string $w ): string {
		return str_replace( array( "'", '’' ), '', self::lower( (string) preg_replace( "/['’]s$/u", '', $w ) ) );
	}

	public static function lower( string $s ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/** Is $lw (a bare word) on one of the lists above? The business's own words are not looked at. */
	public static function on( string $list, string $lw ): bool {
		if ( ! isset( self::$sets[ $list ] ) ) {
			self::$sets[ $list ] = array_flip( explode( ' ', (string) constant( 'self::' . $list ) ) );
		}
		return isset( self::$sets[ $list ][ $lw ] );
	}

	/**
	 * A business's word lists as data: five lists of single words, lower case, letters only (a hyphen or an apostrophe
	 * inside), 2 to 24 of them; a short form is 2 to 5 letters and nothing else. A phrase is taken as its words. A HELD
	 * word (but for a LIFTED one among the pieces), and one a covered detail could hide behind (a single letter), is left
	 * out. Pure.
	 *
	 * @param mixed $raw { pieces?, colors?, brands?, short_forms?, ordinary? }: each a list, or one text with commas or line ends.
	 * @return array{pieces:string[],colors:string[],brands:string[],short_forms:string[],ordinary:string[]}
	 */
	public static function clean( $raw ): array {
		$out = array_fill_keys( self::KINDS, array() );
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( self::KINDS as $kind ) {
			$list = $raw[ $kind ] ?? array();
			$list = is_string( $list ) ? preg_split( '/[,;\r\n]+/', $list ) : $list;
			$seen = array();
			foreach ( is_array( $list ) ? $list : array() as $entry ) {
				foreach ( self::split( is_scalar( $entry ) ? (string) $entry : '' ) as $w ) {
					$lw = self::bare( $w );
					if ( ( ! self::is_held( $lw ) || ( 'pieces' === $kind && self::on( 'LIFTED', $lw ) ) ) && ( 'short_forms' !== $kind || preg_match( '/^\p{L}{2,5}$/u', $w ) ) ) {
						$seen[ $w ] = true;
					}
				}
				if ( count( $seen ) >= self::MAX_WORDS ) {
					break;
				}
			}
			$out[ $kind ] = array_slice( array_map( 'strval', array_keys( $seen ) ), 0, self::MAX_WORDS );
		}
		return $out;
	}

	/** Does this word hold every line it is on? One the business makes does not. */
	public static function holds( string $lw ): bool {
		return self::on( 'HELD', $lw ) && ! ( self::on( 'LIFTED', $lw ) && self::is_own( 'pieces', $lw ) );
	}

	/** Is a word, or a part of one written with a hyphen, on HELD? */
	private static function is_held( string $lw ): bool {
		foreach ( explode( '-', $lw ) as $part ) {
			if ( self::on( 'HELD', $part ) ) {
				return true;
			}
		}
		return false;
	}

	/** The words of a name or a phrase that a list may hold. */
	private static function split( string $text ): array {
		$out = array();
		foreach ( (array) preg_split( "/[^\p{L}'’\-]+/u", self::lower( $text ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			$w = str_replace( '’', "'", trim( (string) $w, "'-’" ) );
			if ( preg_match( "/^\p{L}[\p{L}'\-]{1,23}$/u", $w ) ) {
				$out[] = $w;
			}
		}
		return $out;
	}

	/** What the business stored (Prep's settings page, or its Identity Pack), cleaned. */
	public static function stored(): array {
		return self::clean( function_exists( 'get_option' ) ? get_option( self::OPT, array() ) : array() );
	}

	/**
	 * This request's business words, as sets. A word of the catalog that Core already lists keeps Core's meaning; a word
	 * the business typed on its own list takes that list's.
	 */
	private static function own(): array {
		if ( is_array( self::$own ) ) {
			return self::$own;
		}
		$list = self::stored();
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * The business's words for the notes the Ai reads.
			 *
			 * @param array $list { pieces, colors, brands, short_forms, ordinary }, each a list of words.
			 */
			$list = self::clean( apply_filters( 'zprep_reader_words', $list ) );
		}
		$own = array();
		foreach ( self::KINDS as $kind ) {
			$own[ $kind ] = array();
			foreach ( $list[ $kind ] as $w ) {
				$own[ $kind ][ self::bare( $w ) ] = true;
				if ( 'pieces' === $kind ) {
					$own[ $kind ][ self::plural( self::bare( $w ) ) ] = true;
				}
			}
		}
		$add = static function ( string $kind, string $text ) use ( &$own ): void {
			foreach ( self::split( $text ) as $w ) {
				foreach ( array_merge( array( $w ), explode( '-', $w ) ) as $one ) {
					$lw = self::bare( $one );
					$new = ! self::core_lists( $lw ) || ( 'pieces' === $kind && self::on( 'LIFTED', $lw ) );
					if ( strlen( $lw ) >= 2 && $new && ! isset( $own['brands'][ $lw ] ) ) {
						$own[ $kind ][ $lw ] = true;
					}
				}
			}
		};
		$items = array();
		try {
			foreach ( ZPREP_Settings::rolls() as $r ) {
				$add( 'colors', (string) $r['color'] );
			}
			foreach ( self::catalog_brands() as $t ) {
				$add( 'brands', $t );
			}
			$kinds = class_exists( 'ZPREP_Kinds' ) && method_exists( 'ZPREP_Kinds', 'all' ) ? (array) ZPREP_Kinds::all() : array();
			foreach ( array_merge( self::catalog_texts(), self::kind_texts( $kinds ) ) as $t ) {
				foreach ( array( $t, self::plural( trim( $t ) ) ) as $one ) {   // the plural is of its last word
					$add( 'pieces', $one );
					$items[ self::as_a_name( $one ) ] = true;
				}
			}
		} catch ( Throwable $e ) {
			unset( $e );   // no catalog to read: the lists stand without it
		}
		unset( $items[''] );
		$own['plain'] = array();
		foreach ( self::option_words( 'zdz_ask_trade_words', 'zdz_sealed_trade_words' ) as $w ) {
			$add( 'pieces', $w );
			$add( 'pieces', self::plural( $w ) );
		}
		foreach ( self::option_words( 'zdz_private_plain_words', 'zdz_private_plain_words' ) as $w ) {
			$own['plain'][ self::bare( $w ) ] = true;
			if ( ! isset( $own['pieces'][ self::bare( $w ) ] ) && ! isset( $own['colors'][ self::bare( $w ) ] ) ) {
				$add( 'ordinary', $w );
			}
		}
		self::$own   = $own;
		self::$items = $items;
		self::$memo  = array();
		self::$alts  = array();
		return $own;
	}

	/** An item's name as two of them are compared: any letter case, one space between words, plain quotes and dashes, "x" for the size sign. */
	private static function as_a_name( string $text ): string {
		$t = strtr( self::lower( $text ), array( '’' => "'", '“' => '"', '”' => '"', '″' => '"', '–' => '-', '—' => '-', '×' => 'x' ) );
		$t = trim( (string) preg_replace( '/\s+/u', ' ', $t ), ' .,;:' );
		return preg_match( '/\p{L}{2}/u', $t ) ? $t : '';
	}

	/** Is $text, as a whole, the name of one of the business's items or kinds of piece ("Door Cover No. 2"), one or many? */
	public static function is_item_name( string $text ): bool {
		self::own();
		return isset( self::$items[ self::as_a_name( $text ) ] );
	}

	/** The plural of an English word, by its ending; a word that ends in "s" is left as it is. */
	private static function plural( string $w ): string {
		if ( '' === $w || preg_match( '/s$/i', $w ) ) {
			return $w;
		}
		if ( preg_match( '/(?:x|z|ch|sh)$/i', $w ) ) {
			return $w . 'es';
		}
		return preg_match( '/[^aeiou]y$/i', $w ) ? substr( $w, 0, -1 ) . 'ies' : $w . 's';
	}

	/** The words the business's catalog names its items with: names, other names, unit nouns, subtypes. */
	private static function catalog_texts(): array {
		if ( ! class_exists( 'ZDZ_Item_Engine' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) ZDZ_Item_Engine::all() as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$out[] = (string) ( $item['display_name'] ?? '' );
			$out[] = (string) ( $item['unit_noun_singular'] ?? '' );
			$out[] = (string) ( $item['unit_noun_plural'] ?? '' );
			foreach ( (array) ( $item['aliases'] ?? array() ) as $a ) {
				$out[] = is_array( $a ) ? (string) ( $a['value'] ?? '' ) : ( is_scalar( $a ) ? (string) $a : '' );
			}
			if ( count( $out ) > 4000 ) {
				break;
			}
		}
		foreach ( method_exists( 'ZDZ_Item_Engine', 'subtypes' ) ? (array) ZDZ_Item_Engine::subtypes() : array() as $t ) {
			$out[] = is_array( $t ) ? (string) ( $t['label'] ?? '' ) : '';
		}
		return $out;
	}

	/** The brands the catalog's items carry (attribute "brand"). */
	private static function catalog_brands(): array {
		$out = array();
		foreach ( class_exists( 'ZDZ_Item_Engine' ) ? (array) ZDZ_Item_Engine::all() : array() as $item ) {
			$b = is_array( $item ) && is_array( $item['attributes'] ?? null ) ? ( $item['attributes']['brand'] ?? '' ) : '';
			if ( is_string( $b ) && '' !== trim( $b ) ) {
				$out[ $b ] = $b;
			}
		}
		return array_values( $out );
	}

	/** The words that name Prep's own kinds of piece: each kind's label and words. PURE. */
	public static function kind_texts( array $kinds ): array {
		$out = array();
		foreach ( $kinds as $k ) {
			if ( is_array( $k ) ) {
				$out[] = is_string( $k['label'] ?? null ) ? $k['label'] : '';
				$out   = array_merge( $out, array_filter( is_array( $k['words'] ?? null ) ? $k['words'] : array(), 'is_string' ) );
			}
		}
		return $out;
	}

	/** A list of words another part of the platform keeps, with its filter. */
	private static function option_words( string $option, string $filter ): array {
		$raw = function_exists( 'get_option' ) ? get_option( $option, array() ) : array();
		$raw = function_exists( 'apply_filters' ) ? apply_filters( $filter, is_array( $raw ) ? $raw : array() ) : $raw;
		return array_values( array_filter( is_array( $raw ) ? $raw : array(), 'is_string' ) );
	}

	/** Is $lw on one of the business's own lists (pieces, colors, brands, short_forms, ordinary, plain)? */
	public static function is_own( string $kind, string $lw ): bool {
		return isset( self::own()[ $kind ][ $lw ] );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * What a word is
	 * ────────────────────────────────────────────────────────────────── */

	/** 'D': a thing (a piece, a colour, a part of a building, a word of measuring); 'C': an ordinary word, or a mix ("two-story"); '': neither. */
	public static function known( string $w ): string {
		$lw = self::bare( $w );
		if ( '' === $lw ) {
			return '';
		}
		self::own();
		if ( isset( self::$memo[ $lw ] ) ) {
			return self::$memo[ $lw ];
		}
		return self::$memo[ $lw ] = self::judge( $lw );
	}

	private static function judge( string $lw ): string {
		foreach ( explode( '-', $lw ) as $part ) {
			if ( self::holds( $part ) ) {
				return '';
			}
		}
		if ( self::is_thing( $lw ) ) {
			return 'D';
		}
		$all = true;
		foreach ( explode( '-', $lw ) as $part ) {
			if ( self::is_thing( $part ) ) {
				continue;
			}
			$all = false;
			if ( ! self::on( 'ORDINARY', $part ) && ! self::on( 'JOB_WORDS', $part ) && ! self::is_own( 'ordinary', $part ) && ! self::is_own( 'brands', $part ) && ! self::is_own( 'short_forms', $part ) ) {
				return '';
			}
		}
		return $all ? 'D' : 'C';
	}

	private static function is_thing( string $lw ): bool {
		return self::on( 'THINGS', $lw ) || self::is_own( 'pieces', $lw ) || self::is_own( 'colors', $lw );
	}

	/** Is a word already on one of Core's lists? */
	private static function core_lists( string $lw ): bool {
		return self::is_held( $lw ) || self::on( 'THINGS', $lw ) || self::on( 'ORDINARY', $lw ) || self::on( 'JOB_WORDS', $lw );
	}

	/** Is every word of $words a thing ("Shelf Square")? */
	public static function all_things( string $words ): bool {
		$n = 0;
		foreach ( (array) preg_split( '/[ \t]+/', trim( $words ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			if ( 'D' !== self::known( (string) $w ) ) {
				return false;
			}
			$n++;
		}
		return $n > 0;
	}

	/** Is $w a thing the coder may take for a surname or a street (or, in a phrase, a word that stands beside one)? */
	public static function may_open( string $w, bool $phrase = false ): bool {
		$w = trim( self::lower( trim( $w ) ), '.,' );
		$w = (string) preg_replace( "/['’]s$/u", '', $w );
		if ( '' === $w ) {
			return false;
		}
		foreach ( explode( '-', $w ) as $part ) {
			if ( '' === $part || ! ( self::on( 'SURNAME_THINGS', $part ) || self::is_own( 'pieces', $part ) || self::is_own( 'colors', $part ) || ( $phrase && self::on( 'PHRASE', $part ) ) ) ) {
				return false;
			}
		}
		return true;
	}

	public static function is_colour( string $lw ): bool {
		return self::on( 'COLOURS', $lw ) || self::is_own( 'colors', $lw );
	}

	public static function is_brand( string $lw ): bool {
		return self::is_own( 'brands', $lw );
	}

	/** One of the business's own pieces that is nobody's name. */
	public static function is_plain_piece( string $lw ): bool {
		return self::is_own( 'pieces', $lw ) && ! self::namey( $lw );
	}

	/** A thing that is fitted and is nobody's name: "Panel installation" is a job, not a person's. */
	public static function is_fitted( string $lw ): bool {
		return self::on( 'FITTED', $lw ) || self::is_plain_piece( $lw );
	}

	/** Is a listed word also a person's name, or a word a street is named with? */
	public static function namey( string $lw ): bool {
		if ( self::on( 'NAMEY', $lw ) || self::on( 'STREETS', $lw ) || isset( self::region_words()[ $lw ] ) ) {
			return true;
		}
		if ( self::is_own( 'plain', $lw ) ) {
			return false;
		}
		return ( self::is_own( 'pieces', $lw ) || self::is_own( 'colors', $lw ) || self::is_own( 'ordinary', $lw ) ) && self::census( $lw, true, true );
	}

	/** The words the region's streets begin or end with, one by one (ZDZ_Sealed). */
	private static function region_words(): array {
		if ( ! isset( self::$region ) ) {
			self::$region = array();
			if ( class_exists( 'ZDZ_Sealed' ) ) {
				foreach ( array( 'street_first_words', 'street_end_words' ) as $list ) {
					foreach ( method_exists( 'ZDZ_Sealed', $list ) ? (array) ZDZ_Sealed::$list() : array() as $w ) {
						self::$region += array_fill_keys( preg_split( '/\s+/', self::lower( (string) $w ) ), true );
					}
				}
			}
			unset( self::$region['via'] );   // "via email" is an ordinary word
		}
		return self::$region;
	}

	/** Is a thing also an everyday first name ("Clay Brown 12 x 24")? */
	public static function first_name_thing( string $lw ): bool {
		return self::on( 'FIRST_NAME_THINGS', $lw )
			|| ( ( self::is_own( 'pieces', $lw ) || self::is_own( 'colors', $lw ) ) && ! self::is_own( 'plain', $lw ) && self::census( $lw, true, false ) );
	}

	/** Is $lw on the kernel's lists of first names or surnames? Without the lists: yes (the stricter answer). */
	private static function census( string $lw, bool $first, bool $last ): bool {
		try {
			if ( ! class_exists( 'ZDZ_Privacy_View' ) || ! method_exists( 'ZDZ_Privacy_View', 'words' ) || ! method_exists( 'ZDZ_Privacy_View', 'name_hash' ) ) {
				return true;
			}
			$lists = ZDZ_Privacy_View::words();
			$h     = ZDZ_Privacy_View::name_hash( $lw );
			return ( $first && isset( $lists['cfirst'][ $h ] ) ) || ( $last && isset( $lists['clast'][ $h ] ) );
		} catch ( Throwable $e ) {
			return true;
		}
	}

	/** What a colour is said of: a part of a building, or one of the business's pieces. */
	public static function is_colourable( string $lw ): bool {
		return self::on( 'COLOURABLE', $lw ) || self::is_own( 'pieces', $lw );
	}

	/** A place on the property, or a thing that is fitted there and is nobody's name ("Panel door"). */
	public static function is_place( string $lw ): bool {
		return self::on( 'PLACES', $lw ) || self::is_fitted( $lw );
	}

	/** A plural thing that may open a line as its heading. */
	public static function is_heading( string $lw ): bool {
		return self::on( 'HEADINGS', $lw ) || ( 's' === substr( $lw, -1 ) && self::is_plain_piece( $lw ) );
	}

	/** Letters that are never a person in capitals: a measure, one of the business's short forms, or its own short code. */
	public static function is_acronym( string $lw ): bool {
		return self::on( 'ACRONYMS', $lw ) || self::is_own( 'short_forms', $lw ) || ( '' !== $lw && self::short_code() === $lw );
	}

	public static function capital_ok( string $lw ): bool {
		return self::on( 'CAPITALS_OK', $lw ) || self::is_brand( $lw ) || ( '' !== $lw && self::short_code() === $lw );
	}

	/** The business's own short code (Business Profile identity.short_code), lower case, or ''. */
	private static function short_code(): string {
		$c = class_exists( 'ZDZ_Business_Profile' ) ? self::lower( trim( (string) ZDZ_Business_Profile::get( 'identity.short_code', '' ) ) ) : '';
		return preg_match( '/^\p{L}{2,6}$/u', $c ) ? $c : '';
	}

	/* ─────────────────────────────────────────────────────────────────
	 * Patterns made from the lists
	 * ────────────────────────────────────────────────────────────────── */

	/** 'a|b|c' of the business's pieces for a pattern, or a word that never matches when it has none. */
	public static function pieces_alt(): string {
		$own = self::own()['pieces'];
		if ( ! isset( self::$alts['pieces'] ) ) {
			$out = array();
			foreach ( array_slice( array_keys( $own ), 0, 1200 ) as $w ) {
				$out[] = preg_quote( (string) $w, '/' );
			}
			self::$alts['pieces'] = $out ? implode( '|', $out ) : '(?!)';
		}
		return self::$alts['pieces'];
	}

	/** 'a|b|c' of every colour. */
	public static function colours_alt(): string {
		$own = self::own()['colors'];
		if ( ! isset( self::$alts['colours'] ) ) {
			$out = array();
			foreach ( array_merge( explode( ' ', self::COLOURS ), array_keys( $own ) ) as $w ) {
				$out[] = preg_quote( (string) $w, '/' );
			}
			self::$alts['colours'] = implode( '|', array_unique( $out ) );
		}
		return self::$alts['colours'];
	}

	/** Are the words after a count a shape, never a street: "2 Small Square"? */
	public static function is_shape_run( string $words ): bool {
		$colours = self::colours_alt();
		if ( ! isset( self::$alts['shape'] ) ) {
			self::$alts['shape'] = '/^(?:(?:(?:half|quarter|full|semi|small|large|big|medium|dark|light|painted|unpainted|primed|' . $colours . ')[ \t]+){1,2}'
				. '(?:circles?|rounds?|squares?)|(?:top|bottom|middle|front|back|upper|lower|left|right)[ \t]+rows?)$/iu';
		}
		return 1 === preg_match( self::$alts['shape'], trim( $words ) );
	}

	/** The words a street's name ends with, for a pattern: the common ones and the region's own (territories.yml jurisdiction). */
	public static function street_alt(): string {
		if ( isset( self::$alts['street'] ) ) {
			return self::$alts['street'];
		}
		$own = array();
		if ( class_exists( 'ZDZ_Sealed' ) && method_exists( 'ZDZ_Sealed', 'street_end_words' ) ) {
			foreach ( ZDZ_Sealed::street_end_words() as $w ) {
				$own[] = preg_quote( self::lower( (string) $w ), '/' );
			}
		}
		return self::$alts['street'] = 'row|point|pt|circle|cir|square|sq|court|ct|lane|ln|way|place|pl|trail|trl|drive|dr|road|rd|street|st|avenue|ave|blvd'
			. '|boulevard|ter|terrace|hwy|highway|pkwy|parkway|cove|loop|path|pass|glen' . ( $own ? '|' . implode( '|', $own ) : '' );
	}

	/** The words a place or a road is named with, for a pattern: the common ones and the words a street's name can start with. */
	public static function geo_alt(): string {
		if ( isset( self::$alts['geo'] ) ) {
			return self::$alts['geo'];
		}
		$own = array();
		if ( class_exists( 'ZDZ_Sealed' ) && method_exists( 'ZDZ_Sealed', 'street_first_words' ) ) {
			foreach ( ZDZ_Sealed::street_first_words() as $w ) {
				if ( 'via' !== $w ) {   // "via email" is an ordinary word
					$own[] = str_replace( ' ', '[ \t]+', preg_quote( (string) $w, '/' ) );
				}
			}
		}
		return self::$alts['geo'] = 'valley|ridge|hill|hills|lake|creek|ranch|bay|park|heights|glen|grove|springs|point|row' . ( $own ? '|' . implode( '|', $own ) : '' );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * Places
	 * ────────────────────────────────────────────────────────────────── */

	/** The places the business works in, from its region (territories.yml place_names): one-word towns and longer names. */
	private static function towns(): array {
		if ( is_array( self::$towns ) ) {
			return self::$towns;
		}
		$list = array();
		if ( class_exists( 'ZDZ_Ask_Context' ) && method_exists( 'ZDZ_Ask_Context', 'place_names' ) ) {
			$list = array_merge( $list, (array) ZDZ_Ask_Context::place_names() );
		}
		if ( class_exists( 'ZDZ_Private' ) && method_exists( 'ZDZ_Private', 'places' ) ) {
			$list = array_merge( $list, (array) ZDZ_Private::places() );
		}
		$out = array( 'words' => array(), 'phrases' => array() );
		foreach ( $list as $p ) {
			$p = trim( (string) preg_replace( '/[\s.,\-]+/u', ' ', self::lower( (string) $p ) ) );
			if ( '' === $p ) {
				continue;
			}
			$out[ false === strpos( $p, ' ' ) ? 'words' : 'phrases' ][ $p ] = true;
		}
		return self::$towns = $out;
	}

	/** Is one word the name of a town the business works in? */
	public static function is_town( string $lw ): bool {
		return isset( self::towns()['words'][ $lw ] );
	}

	/** Does a line name one of the business's longer places ("North Example Valley")? */
	public static function names_a_place( string $line ): bool {
		$t = self::towns()['phrases'];
		if ( ! $t ) {
			return false;
		}
		$flat = ' ' . trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', self::lower( $line ) ) ) . ' ';
		foreach ( $t as $p => $x ) {
			if ( false !== strpos( $flat, ' ' . $p . ' ' ) ) {
				return true;
			}
		}
		return false;
	}

	/** The business's region as an address writes it ("NY"), or '': two or three capitals. */
	public static function region_code(): string {
		$r = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::get( 'contact.address.region', '' ) ) : '';
		return preg_match( '/^\p{Lu}{2,3}$/u', $r ) ? $r : '';
	}
}
