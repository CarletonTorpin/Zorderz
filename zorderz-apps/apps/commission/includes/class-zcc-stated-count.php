<?php
/**
 * ZCC_Stated_Count: the number of pieces an invoice line says in its words.
 *
 * People write a count in the quantity, in brackets ("(6) table lamps"), or in words on a line of quantity 1: "6 x custom
 * table lamps", "Total of 9 lamps", "(1) set of 3 lamps". ZCC_Classifier reads the first two; this reads the third. It
 * decides nothing about money, and it knows no product: what a number belongs to comes from the business's own catalog.
 *
 * WHAT IS A COUNT. A number (or one to twenty in words) that begins what is said and stands right before the item's own
 * name in the plural, with at most a few plain describing words between (a colour, a size, "custom"); "6 x lamp" and "lamp x
 * 6"; "2 sets of 3 lamps". Never a size (12 x 24, 2-inch, 28', 5/8), a price, a share, a date, a "two story", a "3-light", a
 * room, side or option number, a range, or the number in the item's own name. Never what the item is for ("4 table lamps for
 * 4 tables"). A word it does not know between the two ("4 wheel carts") may make the number something else: then the line's
 * quantity stands as billed.
 *
 * SEVERAL NUMBERS. A total and its breakdown count once ("5 table lamps - 2 white table lamps and 3 black table lamps");
 * two sorts in a list are added ("2 white table lamps and 3 black table lamps").
 *
 * SEVERAL ITEMS. "2 floor lamps, 3 desk lamps and a shelf" is each its own when the catalog knows every one of them.
 *
 * ONLY WHAT THE LINE SELLS. One order can be billed twice (a deposit and a balance), and a bill can be for work on pieces
 * that were sold elsewhere, or long ago. So a number beside words of payment, or led by work, is in `doubt`: "50% deposit, 7
 * table lamps", "7 table lamps, payment 1 of 2", "Delivery, 7 table lamps", "Repair 7 table lamps", "Install 7 table lamps".
 * "Supply and install 7 table lamps" and "7 table lamps, installed" sell them.
 *
 * A PRICE IN BRACKETS is money: "(240)" on a line of 240.00, or "$ (240)" (prices_as_money(), which whoever reads a line
 * calls first).
 *
 * NEVER A GUESS. What can be read two ways (a list with something the catalog does not know, "5 lamps, 2 white lamps") is
 * `unclear`: the line is for a person. What says no number says 0, and the line's quantity stands as billed.
 *
 * WORK DONE AGAIN ("Rekey 3 locks") is work on pieces that are there already, unless the business sells that work and says so
 * under "Reading invoices" (ZCC_Reading, `work_again`): then the line counts like any other, as it is billed.
 *
 * Words in, numbers out: nothing is read but those words of the business. The words are English, with the item names of the
 * catalog in any language; the filters `zcc_number_words` ( word => number ) and `zcc_describing_words` ( a list ) add a
 * business's own.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Stated_Count {

	/** A number in words above this is a lot sold as one ("500 business cards"), a model or a price: the quantity stands. */
	const MAX = 99;

	/** At most this many describing words between a number and the item's name. */
	const BETWEEN = 4;

	const NUMBERS = [ 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12,
		'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19, 'twenty' => 20 ];

	const MONTHS = 'january|february|march|april|may|june|july|august|september|october|november|december|jan|feb|mar|apr|jun|jul|aug|sept?|oct|nov|dec';

	/** What a number before it measures. */
	const MEASURE = 'inch(?:es)?|ft|feet|foot|yds?|yards?|mm|cm|m|km|mil|mils|sq|lbs?|kg|g|oz|w|watts?|v|volts?|amps?|k|gal|gallons?|l|lit(?:er|re)s?|ml|cl|quarts?|qts?|pints?|tons?|tonnes?|hp|psi|btus?|rpm|gb|tb|mb|mp|mah|miles?|mph|acres?|count|ct|carats?|karats?|gauge|ga|ply|hours?|hrs?|h|minutes?|mins?|days?|weeks?|months?|years?|yrs?|am|pm|stor(?:y|ies|ey|eys)|percent|degrees?';

	/** What a number after it only names: "option 2", "side 4". */
	const LABEL = 'no|nr|number|option|phase|side|unit|step|model|type|size|series|version|building|bldg|suite|apt|apartment|gate|code|story|floor|level|room|lot|page|ref|invoice|estimate|po|job|bay|zip';

	/** After one of these a number says where, or for what, and not how many were sold. */
	const BEFORE = [ 'for', 'per', 'on', 'in', 'over', 'at', 'to', 'into', 'onto', 'from', 'between', 'behind', 'under', 'above', 'near', 'beside', 'by', 'with', 'without', 'except', 'like', 'than', 'until', 'least', 'most', 'fits', 'covers', 'covering', 'holds', 'matches', 'matching', 'of', 'or', 'not', 'was', 'were' ];

	/** Words that describe what is sold, and may stand between a number and its name; so may one that ends in "ed" ("painted"). */
	const DESCRIBING = [
		'white', 'black', 'grey', 'gray', 'silver', 'gold', 'golden', 'brown', 'red', 'blue', 'green', 'yellow', 'orange', 'pink', 'purple', 'beige', 'cream', 'ivory', 'bronze', 'brass', 'chrome', 'copper', 'nickel', 'clear', 'matte', 'satin', 'dark', 'bright',
		'small', 'medium', 'large', 'big', 'little', 'tall', 'short', 'long', 'wide', 'narrow', 'mini', 'jumbo', 'giant', 'round', 'square', 'oval', 'flat', 'upper', 'lower', 'left', 'right', 'front', 'rear', 'back', 'side', 'top', 'bottom', 'inside', 'outside', 'indoor', 'outdoor', 'interior', 'exterior',
		'wood', 'wooden', 'oak', 'pine', 'walnut', 'maple', 'cherry', 'birch', 'teak', 'bamboo', 'metal', 'steel', 'stainless', 'iron', 'aluminum', 'aluminium', 'glass', 'plastic', 'vinyl', 'leather', 'cotton', 'linen', 'wool', 'silk', 'paper', 'ceramic', 'stone', 'marble', 'granite', 'rubber',
		'used', 'old', 'vintage', 'antique', 'standard', 'regular', 'basic', 'deluxe', 'premium', 'modern', 'classic', 'plain', 'matching', 'double', 'replacement', 'spare', 'additional', 'extra', 'assorted', 'various', 'wall', 'ceiling', 'floor', 'desk', 'kitchen', 'office', 'garden',
	];

	/** What may stand before a number that counts, beside the item's own name and the words for work on it. */
	const LEAD = [ 'a', 'the', 'total', 'lot', 'of', 'set', 'sets', 'new', 'custom', 'supply', 'supplied', 'sale', 'sold', 'made', 'make', 'build', 'built', 'order', 'ordered', 'qty', 'quantity', '~' ];

	/** Describing words that say nothing about which sort: "3 separate lamps". */
	const NEUTRAL = [ 'separate', 'individual', 'custom', 'new', 'total', 'such', 'identical', 'single', 'different', '~' ];

	/** Counted in a list, but nothing that is sold. */
	const NO_THING = 'rooms?|bedrooms?|bathrooms?|floors?|levels?|sides?|walls?|corners?|trips?|visits?|times?|people|persons?|men|man|coats?|colou?rs?|sizes?|sorts?|kinds?|types?|options?|phases?|locations?|places?|areas?|spots?|holes?|screws?|bolts?|nails?|bulbs?|keys?|ones?|left|right|more|extra|others?';

	/** After a count these say that it may not have been sold. */
	const NOT_SOLD = '/(?:^| )(?:not (?:yet|incl(?:uded)?|sold|taken|needed|ordered|wanted|approved)|excluded|optional|declined|cancell?ed)(?: |$)/';

	/** Beside a number these say that the line may bill the pieces a second time, or pieces that somebody else supplied. */
	const DOUBT = 'deposits?|down ?payments?|payments?|pre-?pay(?:s|ing|ments?)?|install?ments?|partial|final (?:bill|billing|invoice|half|draw|due)|final(?= \||$)|(?:first|second) half|half (?:now|down|up[ -]?front|due|payments?)|remaining|remainder|rest (?:due|now|later|on|upon|to follow)|retainer|milestones?|part \d+|up[ -]?front|(?:on|upon|at) completion|to start|(?<!self )(?<!soft )closing|quoted|shown|billed|taken|(?:\d+!?|~|pay|paid|bill|rest|others?) later|(?:less|minus) \d+|(?:suppli|furnish)ed by|(?:customer|client|owner)s?[ -](?:suppli|furnish)ed';

	/** The same, read in the line as it is written: "payment 1 of 2", "50% now", "1/2 down", "2nd half", "stage 2". */
	const SHARE = '\b\d+\s+of\s+\d+\b|\d\s*%\s*(?:now|down|due|up[ -]?front|on)\b|\b(?:1st|2nd)\s+half\b|(?:(?<![\d\/.])1\/[234]|½|⅓|¼)\s*(?:now|down|due|up[ -]?front|payment|deposit|paid|on (?:order|completion|delivery|approval|signing))\b|(?:^|[,(\n-])\s*(?:1\/[234]|½|⅓|¼)\s*(?=[()\n]|$)|\b(?:stage|phase|draw)\s*#?\s*(?:\d+|one|two|three|four)\b';

	/** "Balance" and "progress" say so with a word of payment beside them, before the item or its number, or at the end of the line; not "balance weights", "progress photos". */
	const OWED = '(?:balance|progress) (?:due|owed|owing|outstanding|unpaid|open|pay|payable|payments?|paid|bill|billed|billing|invoiced?|claims?|draws?|deposit|remaining|later|now|on|upon|at|after|of (?:payment|the|order|account|contract|invoice|job)|to (?:pay|be|follow))|(?:due|pay|payment|paid|final|outstanding|unpaid|open|half|bill|billing|invoice) (?:balance|progress)|(?:balance|progress)(?: (?:of|on|for|the))*(?= (?:\d|@))|(?:balance|progress)(?= \||$)';

	/** No balance is no doubt, and neither is one that holds a lamp up. */
	const NOT_OWED = '(?:no|zero|nil|without)(?: (?:remaining|further|open|outstanding))? balance(?: (?:due|owed|owing|remaining|left|outstanding))?|(?:counter|color|colour|white|in) balance';

	/** Work that often comes with a sale. */
	const SETTING = 'instal(?:l|ls|led|ling|lations?)|deliver(?:s|ed|ing|y|ies)?|labou?r|fit(?:s|ted|ting)?|mount(?:s|ed|ing)?|assembl(?:e|es|ed|ing|y)|set-? ?up|hang|hanging|hung|paint(?:s|ed|ing)?|pick-? ?up';

	/** Work on pieces that are there already. */
	const MENDING = 'repair(?:s|ed|ing)?|remov(?:e|es|ed|ing|als?)|clean(?:s|ed|ing|up)?|servic(?:e|es|ed|ing)|haul(?:s|ed|ing)?|mov(?:e|es|ed|ing)';

	/** Doing something again: "rewire", "re-anchored", "restoration". Not "replacement", which describes a piece that is sold. */
	const AGAIN = 're-\w+|redid|re(?:anchor|arrang|assembl|attach|bolt|build|built|cabl|calibrat|carpet|caulk|cement|coat|condition|configur|connect|cover|cut|decorat|design|do|fasten|fill|finish|fit|fix|fram|fresh|furbish|glaz|glu|grout|hab|hang|hing|hung|inspect|install|instat|key|lamp|level|lin|locat|lock|mad|mak|mesh|model|mount|nail|new|novat|open|order|pack|paint|panel|patch|pip|plac|plaster|plumb|point|polish|position|pot|program|purpos|roof|rout|sand|screen|seal|seat|secur|set|shap|shingl|siz|solder|spray|stain|stock|stor|string|strung|styl|surfac|test|thread|tighten|til|touch|trim|tun|upholster|us|varnish|wax|weav|weld|wir|work|wrap)[a-z]?(?:e|es|ed|ing|s|als?|ations?|ions?)?';

	/** How such a verb ends, after its stem: "rekey", "rekeys", "rekeyed", "rekeying". */
	const AGAIN_ENDS = '[a-z]?(?:e|es|ed|ing|s|als?|ations?|ions?)?';

	/** Trades' words for work done again. A line with one counts as it is billed on a site that is updated: the update writes them into the settings (ZCC_Reading). */
	const WORK_AGAIN_BEFORE = [
		'rebolt', 'recable', 'recarpet', 'recaulk', 'recoat', 'reframe', 'reglaze', 'regrout', 'rehang', 'rehinge', 'rekey', 'relamp', 'remesh', 'repaint',
		'repanel', 'repipe', 'replaster', 'replumb', 'repoint', 'repot', 'reroof', 'resand', 'rescreen', 'reseal', 'reshingle', 'resolder', 'restain',
		'restring', 'resurface', 'rethread', 'retile', 'reupholster', 'revarnish', 'rewax', 'reweave', 'reweld', 'rewire', 'rewrap',
	];

	/** What was taken back: no doubt on a line that takes back. */
	const BACK = 'returns?|returned|returning|(?:came|brought|sent|given) back';

	/** After the number these are part of the sale ("7 table lamps, installed"), unless another line sells the pieces. */
	const DONE = 'instal(?:l|ls|led|ling|lations?)|deliver(?:s|ed|ing|y|ies)?';

	/** After the number these say that the pieces were there already: nobody sells a "repaired" lamp. Not "clean lines", "service included", a "repair kit". */
	const MENDED = '(?:repair(?:s|ed|ing)?|remov(?:e|es|ed|ing|als?)|cleaned|cleaning|servic(?:ed|ing)|hauled|hauling|haul|moved|moving)(?! (?:kits?|cloths?|instructions?|manual)(?: |$))';

	/** What was done again to a piece that is sold ("refurbished"), or to something else ("kitchen remodeling"). */
	const SOLD_AGAIN = 're-?(?:furbish|condition|model|decorat|design|novat|open|order|new|us)';

	/** Before the number these say that the line sells the pieces, whatever is done with them as well. */
	const SELLS = 'suppl(?:y|ies|ied|ying)|sells?|selling|sold|sales?|furnish(?:es|ed|ing)?|new(?! (?:york|jersey|england|hampshire|mexico|orleans|haven|zealand|delhi|castle|london)(?: |$))';

	/** Work on an item: such a line speaks of pieces another line may already sell. */
	const WORK = 'install\w*|deliver\w*|fit(?:ting|ted)?|assembl\w*|set-?\s?up|remov\w*|mov(?:e|es|ed|ing)|repair\w*|mount\w*|hang|hanging|hung|labou?r|service|servicing|clean\w*|restor\w*|refinish\w*|paint\w*|haul\w*|pick-?\s?up';

	/** The pieces a plural of any item may be called by. */
	const PIECES = [ 'pieces', 'pcs', 'units' ];

	/**
	 * What one line says.
	 *
	 * @param string   $text The line's words, as billed.
	 * @param array    $item The catalog item the line was matched to: { id, display_name, aliases, unit_noun_plural }.
	 * @param callable $find function( string $phrase ): ?array  the catalog item a phrase names.
	 * @return array{n:int,parts:array<string,int>,unclear:bool,items:string[],list:bool,sets:bool,bracket:bool,work:bool,doubt:string}
	 *   n: pieces of the item, 0 when the words say none; parts: item id => pieces, when the line lists several items;
	 *   unclear: it can be read two ways; items: the known items of an unclear line; list: it is unclear because it
	 *   lists several things; sets: n is so many to a set;
	 *   bracket: the number stood in brackets; work: the line speaks of work on the item before it says the number;
	 *   doubt: a number is said, and the line may not sell those pieces: 'yes'; 'back' when they were taken back; 'after' when
	 *   the work in it stands after the number, so that it sells them unless another line of the invoice does (doubt()).
	 */
	public static function read( string $text, array $item, callable $find ): array {
		$out = [ 'n' => 0, 'parts' => [], 'unclear' => false, 'items' => [], 'list' => false, 'sets' => false, 'bracket' => false, 'work' => false, 'doubt' => '' ];
		if ( ! preg_match( '/\d/', $text ) && ! preg_match( '/(?<!\pL)(?:' . implode( '|', array_map( static function ( $w ) { return preg_quote( (string) $w, '/' ); }, array_keys( self::number_words() ) ) ) . ')(?!\pL)/ui', $text ) ) {
			return $out;   // most lines
		}
		$plain = self::plain( $text, self::names( $item )['numbered'] );
		if ( ! preg_match( '/\d/', $plain ) ) {
			return $out;
		}
		$chunks = self::chunks( $plain );
		$id     = (string) ( $item['id'] ?? '' );

		// The things the line lists: "2 floor lamps", "3 desk lamps", "a shelf".
		$things = [];
		$listed = false;
		foreach ( $chunks as $i => $c ) {
			$phrase = $c['aside'] ? '' : self::listed_thing( $c['words'], $listed );
			if ( '' === $phrase ) {
				continue;
			}
			$listed       = true;
			$it           = false !== strpos( $phrase, '#' ) && self::name_at( explode( ' ', $phrase ), 0, self::names( $item )['any'] ) ? $item : $find( $phrase );
			$things[ $i ] = [ 'phrase' => $phrase, 'item' => is_array( $it ) ? $it : null ];
		}
		$known = [];
		foreach ( $things as $t ) {
			if ( $t['item'] ) {
				$known[ (string) $t['item']['id'] ] = $t['item'];
			}
		}
		if ( count( $known ) > 1 ) {
			$out['items'] = array_map( 'strval', array_keys( $known ) );
			$parts        = self::parts( $chunks, $things, $known, $find );
			return null === $parts ? [ 'unclear' => true, 'list' => true ] + $out : [ 'parts' => $parts, 'doubt' => self::doubt( $text, $plain, $known ) ] + $out;
		}
		if ( $known && ! isset( $known[ $id ] ) && 'service' === ( $item['type'] ?? '' ) && self::named_before( $chunks, (int) array_key_first( $things ), $item ) ) {
			return $out;   // "Lamp rewiring, 3 table lamps": one service, and what it is done to
		}
		if ( $known && ( ! isset( $known[ $id ] ) || self::something_else( $chunks, $things, $item ) ) ) {
			return [ 'unclear' => true, 'items' => [ $id ], 'list' => true ] + $out;
		}

		$counts = self::counts( $chunks, $item );
		$n      = self::together( $counts );
		if ( null === $n ) {
			return [ 'unclear' => true, 'items' => [ $id ] ] + $out;
		}
		if ( $n > 0 && self::another_item( $chunks, $things, $item, $find ) ) {
			return [ 'unclear' => true, 'items' => [ $id ], 'list' => true ] + $out;
		}
		if ( $counts || self::counts( $chunks, $item, true ) ) {   // "Final payment for 7 table lamps": no count of what is sold, but a number
			$out['doubt'] = self::doubt( $text, $plain, [ $id => $item ] );
		}
		if ( $n > 0 ) {
			$out['n']       = $n;
			$out['sets']    = (bool) array_filter( array_column( $counts, 'sets' ) );
			$out['bracket'] = (bool) array_filter( array_column( $counts, 'bracket' ) );
			$out['work']    = (bool) $counts[0]['work'];
		}
		return $out;
	}

	/**
	 * What a line says whose name and text the billing system gives apart. People repeat the name in the text ("3 table lamps",
	 * and under it "3 table lamps, oak"): the same number in the same words is said twice and counts once. Where both say a
	 * number and it is not that, and the two together would come to more than either, the line can be read two ways.
	 *
	 * @return array as read()
	 */
	public static function read_line( string $name, string $text, array $item, callable $find ): array {
		if ( self::name( $name ) === self::name( $text ) ) {
			return self::read( $name, $item, $find );
		}
		$all = self::read( $name . "\n" . $text, $item, $find );
		if ( ! $all['n'] && ! $all['parts'] && ! $all['unclear'] ) {
			return $all;
		}
		$id   = (string) ( $item['id'] ?? '' );
		$says = static function ( array $r ) use ( $id ): array { return $r['parts'] ?: ( $r['n'] ? [ $id => $r['n'] ] : [] ); };
		$a    = self::read( $name, $item, $find );
		$b    = self::read( $text, $item, $find );
		$one  = $says( $a );
		$two  = $says( $b );
		if ( ! $one || ! $two ) {
			return $all;
		}
		if ( $one == $two && self::same_words( $name, $text, $item ) ) {   // (in any order)
			foreach ( [ 'yes', 'back', 'after', '' ] as $doubt ) {
				if ( in_array( $doubt, [ $a['doubt'], $b['doubt'] ], true ) ) {
					return [ 'doubt' => $doubt ] + $a;   // each by itself: together they hold the number twice
				}
			}
		}
		foreach ( $says( $all ) as $k => $n ) {
			if ( $n > max( $one[ $k ] ?? 0, $two[ $k ] ?? 0 ) ) {
				return [ 'n' => 0, 'parts' => [], 'unclear' => true, 'items' => array_map( 'strval', array_keys( $one + $two ) ), 'list' => count( $one + $two ) > 1, 'sets' => false, 'bracket' => false, 'work' => false, 'doubt' => '' ];
			}
		}
		return $all;
	}

	/** Of the words that stand with their numbers: does one of the two say nothing that the other does not say too? */
	private static function same_words( string $a, string $b, array $item ): bool {
		$words = static function ( string $s ) use ( $item ): array {
			$out = [];
			foreach ( self::chunks( str_replace( '!', '', self::plain( $s, self::names( $item )['numbered'] ) ) ) as $c ) {
				if ( ! $c['aside'] && preg_grep( '/^\d+$/', $c['words'] ) ) {
					$out = array_merge( $out, array_diff( $c['words'], [ 'x', '~' ] ) );
				}
			}
			return $out;
		};
		$a = $words( $a );
		$b = $words( $b );
		return ! array_diff( $a, $b ) || ! array_diff( $b, $a );
	}

	/** AGAIN without the work this business sells: "rekey" there leaves "rekey", "rekeys", "rekeyed" and "rekeying" out of it. */
	private static function again(): string {
		$sold = class_exists( 'ZCC_Reading' ) ? ZCC_Reading::words( 'work_again' ) : [];
		return $sold ? '(?!(?:' . implode( '|', array_map( static function ( $w ) { return preg_quote( (string) preg_replace( '/e$/', '', mb_strtolower( $w ) ), '/' ); }, $sold ) ) . ')' . self::AGAIN_ENDS . '(?: |$))(?:' . self::AGAIN . ')' : self::AGAIN;
	}

	/**
	 * May the line not sell the pieces it gives a number of? What an item is called says nothing ("Window cleaning" is that
	 * service). Then:
	 *   - words of payment in parts (DOUBT, OWED, SHARE), and work "only": 'yes';
	 *   - work decides where it leads: it begins the line, or stands right before the number ("Install 7 ...", "Delivery of 7
	 *     ..."): 'yes', unless the line says before the number that it sells them ("Supply and install 7 ..."), or they are new;
	 *   - after the number, mending is work on pieces that were there already ("7 table lamps repaired"): 'yes'. Being installed
	 *     or delivered is part of the sale ("7 table lamps, installed"): 'after'. Not when a second number of pieces stands
	 *     there ("7 table lamps, 4 delivered"): 'yes';
	 *   - taken back, and nothing else: 'back'. '' when nothing says any of this.
	 *
	 * @param array $items The catalog items the line speaks of.
	 */
	private static function doubt( string $text, string $plain, array $items ): string {
		$s    = self::marked( $plain, $items );
		$work = self::SETTING . '|' . self::MENDING . '|' . self::again();
		if ( ! array_filter( $items, static function ( $it ) { return 'service' !== ( $it['type'] ?? '' ); } ) ) {
			$s = (string) preg_replace( '/(^| )service calls? (?=@ \d)/', '$1', $s );   // "Service call: lamp rewiring 2 lamps": the work is what is sold
		}
		$owed = (string) preg_replace( '/(?:^| )(?:' . self::NOT_OWED . ')(?= |$)/', '', $s );
		if ( preg_match( '/(?:^| )(?:' . self::DOUBT . '|' . self::OWED . '|(?:' . $work . ') only)(?: |$)/', $owed ) || preg_match( '~' . self::SHARE . '~i', $text ) ) {
			return 'yes';
		}
		$s = self::without_describing( $s );
		$s = (string) preg_replace( '/\d+!? (?:x )?sets? of (?=\d)/', '', $s );
		$s = (string) preg_replace( '/(^| )\d+!? (?:[^@| ]+ )?(?!(?:left|right|more|extra|ones?|others?)(?: |$))(?:' . self::NO_THING . ')(?= |$)/', '$1', $s );   // rooms, trips, men: no pieces
		$s = (string) preg_replace( '/((?:^| )(?:' . implode( '|', array_diff( self::BEFORE, [ 'of' ] ) ) . ')) \d+!?(?= |$)/', '$1', $s );                          // "for 4 tables"
		$s = trim( (string) preg_replace( '/ +/', ' ', $s ) );

		$leads = [];   // { the work, what stands before the number, the number and what follows it }
		if ( preg_match( '/^(?:[^\d]*\| )?(' . $work . ') (?:[^\d]* )?(?=\d)/', $s, $m ) ) {
			$leads[] = [ $m[1], $m[0], substr( $s, strlen( $m[0] ) ) ];
		}
		preg_match_all( '/(?:^| )(' . $work . ')(?: (?:of|the|all|away|up|\|))* (?=\d+!?(?: |$))/', $s, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $all as $m ) {
			$at      = $m[0][1] + strlen( $m[0][0] );
			$leads[] = [ $m[1][0], substr( $s, 0, $at ), substr( $s, $at ) ];
		}
		foreach ( $leads as list( $done, $before, $rest ) ) {
			$sells = preg_match( '/(?:^| )(?:' . self::SELLS . ')(?: |$)/', $before )
				|| ( preg_match( '/^(?:' . self::SETTING . ')$/', $done ) && preg_match( '/^\d+!? (?:x )?(?:[^@\d| ]+ ){0,3}new (?:[^@\d| ]+ ){0,3}@/', $rest ) );
			if ( ! $sells ) {
				return 'yes';
			}
		}
		$at   = strcspn( $s, '0123456789' );
		$tail = substr( $s, $at );
		if ( preg_match( '/(?:^| )(?:' . self::MENDED . '|' . self::redone() . ')(?: |$)/', $tail ) && ! preg_match( '/(?:^| )(?:' . self::SELLS . ')(?: |$)/', substr( $s, 0, $at ) ) ) {
			return 'yes';
		}
		$after = preg_match( '/(?:^| )(?:' . self::DONE . ')(?: |$)/', $tail );
		if ( ( $after || preg_match( '/(?:^| )ordered(?: |$)/', $tail ) ) && preg_match_all( '/(?:^| )\d+!?(?= |$)/', $s ) > 1 ) {
			return 'yes';
		}
		return preg_match( '/(?:^| )(?:' . self::BACK . ')(?: |$)/', $s ) ? 'back' : ( $after ? 'after' : '' );
	}

	/** Words and numbers alone; "@" the item, "|" the end of a line. A salesperson's code at the end of one is left out. */
	private static function marked( string $plain, array $items ): string {
		$plain = (string) preg_replace( '/\(\s*\pL{1,3}(?:\s*[\/,&+]\s*\pL{1,3})*\s*\)(?=\s*(?:\n|$))/u', ' ', $plain );
		$last  = [];
		foreach ( $items as $item ) {
			$names = self::names( $item );
			$last  = array_merge( $last, $names['last'] );
			foreach ( $names['any'] as $name ) {
				$plain = (string) preg_replace( '/(?<![\pL\d#])' . self::spaced( $name ) . '(?![\pL\d])/u', ' @ ', $plain );
			}
		}
		$s = trim( (string) preg_replace( '/[^\pL\pN@#!~|-]+/u', ' ', str_replace( "\n", ' | ', str_replace( '|', ' ', $plain ) ) ) );
		return (string) preg_replace( '/(^| )(?:' . implode( '|', array_map( static function ( $w ) { return preg_quote( $w, '/' ); }, $last ) ) . ')(?= |$)/', '$1@', $s );
	}

	/** "Refurbished table lamps", "painted table lamps": what they are, and not what is billed. */
	private static function without_describing( string $s ): string {
		return (string) preg_replace( '/(^| )(?:(?=\S+ed )(?:' . self::again() . ')|rebuilt|remade|painted|mounted|fitted|assembled|hanging) (?=(?:[^@\d| ]+ ){0,2}@)/', '$1', $s );
	}

	/** Something done again to the pieces themselves ("rewired"), after the number. */
	private static function redone(): string {
		return '(?!' . self::SOLD_AGAIN . ')(?=\S+(?:ed|ing|hung|built)(?: |$))(?:' . self::again() . ')';
	}

	/**
	 * Is a line called after work on the item, with no word that it supplies it: "Table lamp installation", "Installation" with
	 * the item under it, "Labor to install table lamps"? 2: beside another line that sells the item it bills no pieces, whatever
	 * its quantity. 1 when the name only ends in "installed" or "delivered": that is a sale too, unless a plain line sells the
	 * item. 0: no; "Table lamp, painted" says which sort it is, as "painted table lamp" does.
	 */
	public static function bills_work( string $name, string $text, array $item ): int {
		$numbered = self::names( $item )['numbered'];
		$s        = self::marked( self::plain( '' !== $name ? $name : $text, $numbered ), [ $item ] );
		if ( preg_match( '/(?:^| )(?:(?!new)(?:' . self::SELLS . ')|parts(?: and)? labou?r)(?: |$)/', $s . ' ' . self::marked( self::plain( $text, $numbered ), [ $item ] ) ) ) {
			return 0;
		}
		$s    = rtrim( self::without_describing( $s ), ' ~' );
		$work = self::SETTING . '|' . self::MENDING . '|' . self::again();
		if ( preg_match( '/^(?:' . $work . ')(?: |$)/', $s ) ) {
			return 2;
		}
		return preg_match( '/ (?!' . self::SOLD_AGAIN . '|painted$)(' . $work . ')$/', $s, $m ) ? ( in_array( $m[1], [ 'installed', 'delivered' ], true ) ? 1 : 2 ) : 0;
	}

	/** Does the line give a number of another catalog item too, where no list says so: "Table lamp x 2, floor lamp x 3"? */
	private static function another_item( array $chunks, array $things, array $item, callable $find ): bool {
		foreach ( $chunks as $i => $c ) {
			if ( isset( $things[ $i ] ) || $c['aside'] || ! preg_match( self::own_number(), implode( ' ', $c['words'] ) ) ) {
				continue;
			}
			$it = $find( implode( ' ', $c['words'] ) );
			if ( is_array( $it ) && (string) $it['id'] !== (string) ( $item['id'] ?? '' ) && ! self::names_it( $c['words'], $item ) ) {
				return true;
			}
		}
		return false;
	}

	/** A number that stands after a word, and does not say where or for what. */
	private static function own_number(): string {
		return '/(?:^| )(?!(?:' . implode( '|', self::BEFORE ) . ') )\S+ \d{1,3}!?(?: |$)/';
	}

	private static function names_it( array $words, array $item ): bool {
		$names = self::names( $item )['any'];
		foreach ( array_keys( $words ) as $at ) {
			if ( self::name_at( $words, $at, $names ) ) {
				return true;
			}
		}
		return false;
	}

	/* ─────────────────────────── the words, without what is no count ─────────────────────────── */

	/** Lower case, numbers in figures, "~" for every number that counts no pieces, "6!" for a number in brackets. */
	private static function plain( string $s, array $numbered ): string {
		$s = mb_strtolower( mb_check_encoding( $s, 'UTF-8' ) ? $s : mb_convert_encoding( $s, 'UTF-8', 'ISO-8859-1' ) );
		$s = (string) preg_replace( '/(?<=\d)–(?=\d)/u', '-', $s );
		$s = str_replace( [ '!', '~', "\r", "\t", "\u{00a0}", '×', '’', '‘', '′', '“', '”', '″', '–', '—' ], [ ' ', ' ', '', ' ', ' ', 'x', "'", "'", "'", '"', '"', '"', ' - ', ' - ' ], $s );
		foreach ( $numbered as $name ) {
			$s = (string) preg_replace( '/(?<![\pL\d])' . self::spaced( $name ) . '(?![\d])/u', self::without_digits( $name ), $s );   // "5 light chandelier" is that item's name
		}
		$words = self::number_words();
		$s = (string) preg_replace_callback( '/(?<![\pL\d-])(' . implode( '|', array_map( static function ( $w ) { return preg_quote( (string) $w, '/' ); }, array_keys( $words ) ) ) . ')(?![\pL\d])/u', static function ( $m ) use ( $words ) {
			return (string) $words[ $m[1] ];
		}, $s );

		$num = '\d+(?:[ -]\d+\/\d+|\/\d+|[.,]\d+)?';
		$dim = $num . '\s*(?:"|\'\'|\'|(?:inch(?:es)?|in|ft|feet|foot|cm|mm|m)\b\.?)?';
		foreach ( [
			'/\p{Sc}\s*\d[\d.,]*|(?<![\d.,])\d[\d.,]*\s*\p{Sc}/u',                                                       // a price
			'/\b\d{4}-\d{1,2}-\d{1,2}\b|\b\d{1,2}([\/.-])\d{1,2}\1\d{2,4}\b/',                                          // a date
			'/\b(?:' . self::MONTHS . self::local_months() . ')\b\.?\s+\d{1,2}(?:st|nd|rd|th)?\b|\b\d{1,2}(?:st|nd|rd|th|\.)?\s+(?:of\s+)?(?:' . self::MONTHS . self::local_months() . ')\b/u',
			'/\+?\b\d{3}[-. ]\d{3}[-. ]\d{4}\b/',                                                                       // a phone
			'/' . $dim . '\s*(?:x|by)\s*' . $dim . '(?:\s*(?:x|by)\s*' . $dim . ')*/',                                    // a size
			'/(?:\b\d+[ -])?\b\d+\/\d+\b/',                                                                             // 5/8
			'/\b\d+[.,]\d+\b|\b\d{4,}\b/',
			'/\b\d+(?:-|\s+(?:to|or|of)\s+)\d+\b/',                                                                 // 4-6, 2 or 3, 2 of 3
			'/\b\d+\s*(?:"|\'\'|\'(?!\pL)|%|°|-?\s?(?:' . self::MEASURE . ')\b(?!\')|in\b\.?(?!\s+(?:the|a|an|all|each|every|total|stock)\b))/u',
			'/\b\d+(?:st|nd|rd|th)\b/',
			'/\b\d+-(?=\pL)[\pL-]+/u',                                                                                  // 3-light, 2-drawer
			'/(?:\b(?:' . self::LABEL . ')\b\.? *#? *|# *)\d+\b/',
		] as $re ) {
			$s = (string) preg_replace( $re, ' ~ ', $s );
		}
		$s = (string) preg_replace( '/\(\s*(\d{1,3})\s*\)/', ' $1! ', $s );
		$s = (string) preg_replace( '/\b(\d+)\s+\1!/', '$1!', $s );                       // "six (6)"
		$s = (string) preg_replace( '/\b(\d{1,3})!?\s*x\b(?!\s*\d)/', '$1 x ', $s );       // "6x", "6 x"
		$s = (string) preg_replace( '/(?<=\pL)\s*:\s*(\d{1,3})(?:\s*(?:' . implode( '|', self::PIECES ) . ')\b)?(?=\s*(?:$|[,;.\n(]))(?!\s*,\s*\d+\s*(?:$|[,;.\n]|and\b))/u', ' x $1', $s );   // "Table lamps: 7"
		return (string) preg_replace( '/\b(\d{1,3})(?=\pL{4})/u', '$1 ', $s );             // "6table lamps"
	}

	/** The numbers that are read as words: the English ones and a business's own. */
	private static function number_words(): array {
		$words = self::NUMBERS;
		foreach ( (array) apply_filters( 'zcc_number_words', [] ) as $w => $n ) {
			if ( is_string( $w ) && '' !== trim( $w ) && is_int( $n ) && $n > 0 ) {
				$words[ mb_strtolower( trim( $w ) ) ] = $n;
			}
		}
		return $words;
	}

	/** The months in the site's own language, for the pattern of a date. */
	private static function local_months(): string {
		$l   = $GLOBALS['wp_locale'] ?? null;
		$out = '';
		foreach ( is_object( $l ) && is_array( $l->month ?? null ) ? $l->month : [] as $m ) {
			$out .= is_string( $m ) && '' !== $m ? '|' . preg_quote( mb_strtolower( $m ), '/' ) : '';
		}
		return $out;
	}

	/**
	 * The words between commas, "and", dashes, full stops and brackets: rows of { words, sep, aside }. sep, what stands before
	 * it: 'and' (and, plus, &, +), ',' (a comma, a semicolon, a new line before a number), '-' (a dash, a colon, a full stop,
	 * a bracket, "including": what follows describes), '' for the first. aside: it stands in brackets.
	 */
	private static function chunks( string $s ): array {
		$parts = preg_split( '/(\s-\s|\s\/\s|:|\.(?=\s|$)|[(),;&+\n]|\b(?:and|plus|including|incl|of which|to include|consisting of|made up of)\b\.?)/u', $s, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = [];
		$sep   = '';
		$line  = false;   // a new line began
		$deep  = 0;
		foreach ( (array) $parts as $k => $p ) {
			if ( 1 === $k % 2 ) {
				$p    = trim( $p, " ." ) ?: ( "\n" === $p ? "\n" : '.' );
				$deep = '(' === $p ? $deep + 1 : ( ')' === $p ? max( 0, $deep - 1 ) : $deep );
				$kind = in_array( $p, [ 'and', 'plus', '&', '+' ], true ) ? 'and' : ( in_array( $p, [ ',', ';', '/', "\n" ], true ) ? ',' : '-' );
				$sep  = '-' === $sep || '-' === $kind ? '-' : ( '' === $sep || 'and' === $kind ? $kind : $sep );   // ", and" is an "and"
				$line = $line || "\n" === $p;
				continue;
			}
			$words = preg_split( '/[\s"]+/u', trim( str_replace( '-', ' ', $p ) ), -1, PREG_SPLIT_NO_EMPTY );
			if ( $words ) {
				$sep   = $line && ! preg_match( '/^\d/', $words[0] ) ? '-' : $sep;
				$out[] = [ 'words' => $words, 'sep' => $out ? ( $sep ?: ',' ) : '', 'aside' => $deep > 0 ];
				$sep   = '';
				$line  = false;
			}
		}
		return $out;
	}

	/* ─────────────────────────── the item's names ─────────────────────────── */

	/**
	 * What an item is called: { any: every form of its names, many: the plural ones, last: the plural of the last word of
	 * each name ("lamps" of "table lamp") and of its unit, numbered: its names that hold a number, unit: what several of its
	 * pieces are called }. Longest first.
	 */
	private static function names( array $item ): array {
		$names = [ (string) ( $item['display_name'] ?? $item['name'] ?? '' ) ];
		foreach ( (array) ( $item['aliases'] ?? [] ) as $a ) {
			$names[] = is_array( $a ) ? (string) ( $a['value'] ?? '' ) : ( is_scalar( $a ) ? (string) $a : '' );
		}
		$out  = [ 'any' => [], 'many' => [], 'last' => self::PIECES, 'numbered' => [], 'unit' => [] ];
		$unit = self::name( (string) ( $item['unit_noun_plural'] ?? '' ) );
		if ( '' !== $unit ) {
			$out['last'][] = $unit;
			$out['unit'][] = $unit;
		}
		foreach ( $names as $raw ) {
			$n = self::name( $raw );
			if ( mb_strlen( $n ) < 2 ) {
				continue;
			}
			if ( preg_match( '/\d/', $n ) ) {
				$out['numbered'][] = $n;
				$n                 = self::without_digits( $n );
			}
			list( $one, $many ) = self::forms( $n );
			$out['any']         = array_merge( $out['any'], $one, $many );
			$out['many']        = array_merge( $out['many'], $many );
			$last               = strrpos( $n, ' ' );
			if ( false !== $last && mb_strlen( substr( $n, $last + 1 ) ) > 2 ) {
				$out['last'] = array_merge( $out['last'], self::forms( substr( $n, $last + 1 ) )[1] );
			}
		}
		foreach ( $out as $k => $list ) {
			$list = array_values( array_unique( $list ) );
			usort( $list, static function ( $a, $b ) { return strlen( $b ) - strlen( $a ); } );
			$out[ $k ] = $list;
		}
		return $out;
	}

	private static function name( string $s ): string {
		return trim( (string) preg_replace( '/[\s-]+/u', ' ', mb_strtolower( $s ) ) );
	}

	/** A name's digits as the letter of no number, so they never read as a count: "5 light chandelier" → "# light chandelier". */
	private static function without_digits( string $s ): string {
		return (string) preg_replace( '/\d+/', '#', $s );
	}

	/** A name as a pattern in which a space may be a hyphen. */
	private static function spaced( string $name ): string {
		return str_replace( ' ', '[\s-]+', preg_quote( $name, '/' ) );
	}

	/**
	 * The text with a price in brackets written as one: "Table lamp (240)" on a line of 240.00, or of two at 240.00 each, and
	 * "$ (240)", become "(¤240)", with the sign that stands for any currency. That is money to every reader of numbers, and no number of pieces.
	 *
	 * @param float|null $amount The line's amount; null: not known.
	 */
	public static function prices_as_money( string $text, float $qty, ?float $amount ): string {
		if ( false === strpos( $text, '(' ) ) {
			return $text;
		}
		$text  = preg_replace( '/(?<!\d)(?<!\d\s)\p{Sc}\s*\(\s*(\d{1,3})\s*\)|\(\s*(\d{1,3})\s*\)\s*\p{Sc}(?!\s*\d)/u', '(¤$1$2)', $text ) ?? $text;
		$cents = (int) round( abs( (float) $amount ) * 100 );
		return $cents < 1 ? $text : (string) preg_replace_callback( '/\(\s*(\d{1,3})\s*\)/', static function ( $m ) use ( $cents, $qty ) {
			$price = 100 * (int) $m[1];
			return $price === $cents || abs( $price * abs( $qty ) - $cents ) < 0.5 ? '(¤' . (int) $m[1] . ')' : $m[0];
		}, $text );
	}

	/** { the name as it may be written for one, for several }. */
	public static function forms( string $n ): array {
		$many = [];
		$one  = [ $n ];
		if ( preg_match( '/ves$/', $n ) ) {
			$one = [ substr( $n, 0, -3 ) . 'f', substr( $n, 0, -3 ) . 'fe' ];
		} elseif ( preg_match( '/[^aeiou]ies$/', $n ) ) {
			$one = [ substr( $n, 0, -3 ) . 'y' ];
		} elseif ( preg_match( '/(?:s|x|z|ch|sh)es$/', $n ) ) {
			$one = [ substr( $n, 0, -2 ), substr( $n, 0, -1 ) ];
		} elseif ( preg_match( '/[^s]s$/', $n ) ) {
			$one = [ substr( $n, 0, -1 ) ];
		}
		if ( [ $n ] !== $one ) {
			return [ $one, [ $n, $n . 'es' ] ];   // it is written for several already, or ends in an s of its own ("canvas")
		}
		foreach ( [ 's', 'es', 'n', 'en' ] as $end ) {
			$many[] = $n . $end;
		}
		if ( preg_match( '/[^aeiou]y$/', $n ) ) {
			$many[] = substr( $n, 0, -1 ) . 'ies';
		}
		if ( preg_match( '/fe?$/', $n ) ) {
			$many[] = preg_replace( '/fe?$/', 'ves', $n );
		}
		return [ $one, $many ];
	}

	/** How many words of $words from $at on are one of these names, 0 for none. */
	private static function name_at( array $words, int $at, array $names ): int {
		foreach ( $names as $n ) {
			$w = explode( ' ', $n );
			if ( array_slice( $words, $at, count( $w ) ) === $w ) {
				return count( $w );
			}
		}
		return 0;
	}

	/* ─────────────────────────── numbers that count the item ─────────────────────────── */

	/**
	 * Every number that counts this item: rows of { n, chunk, total, plain (no word says which sort), sets, bracket, work }.
	 * $loose: also one that stands before the item's name and says where, or for what.
	 */
	private static function counts( array $chunks, array $item, bool $loose = false ): array {
		$names = self::names( $item );
		$out   = [];
		$work  = false;
		foreach ( [ false, true ] as $aside ) {   // what stands in brackets counts only when nothing outside does
			foreach ( $chunks as $i => $c ) {
				if ( $aside === $c['aside'] ) {
					foreach ( self::counts_in( $c['words'], $names, $work, $loose ) as $one ) {
						$out[] = [ 'chunk' => $i, 'sep' => $c['sep'] ] + $one;
					}
					$work = $work || self::says_work( $c['words'] );
				}
			}
			if ( $out ) {
				break;
			}
		}
		return $out;
	}

	private static function counts_in( array $w, array $names, bool $work, bool $loose ): array {
		$out   = [];
		$total = in_array( 'total', $w, true ) || in_array( 'altogether', $w, true );
		$last  = count( $w );
		for ( $i = 0; $i < $last; $i++ ) {
			$len = self::name_at( $w, $i, $names['any'] );
			if ( $len ) {
				$x    = 'x' === ( $w[ $i + $len ] ?? '' ) ? 2 : 1;
				$next = $i + $len + $x;
				if ( preg_match( '/^(?:x ?)?(\d{1,3})(!?)$/', implode( ' ', array_slice( $w, $i + $len, $x ) ), $m ) && ( '!' === $m[2] || 'x' === $w[ $i + $len ][0] ) && self::fits( (int) $m[1] )
					&& ! in_array( $w[ $next ] ?? '', [ 'set', 'sets', 'x' ], true ) && ! self::name_at( $w, $next, $names['any'] ) && ! self::name_at( $w, $next, $names['last'] ) ) {
					$out[] = self::one( (int) $m[1], $total, true, false, '!' === $m[2], $work );   // "lamp x 6", "lamps (6)"
					$i     = $next - 1;
					continue;
				}
			}
			if ( ! preg_match( '/^(\d{1,3})(!?)$/', $w[ $i ], $m ) || ! self::fits( (int) $m[1] ) ) {
				continue;
			}
			$n    = (int) $m[1];
			$j    = $i + 1;
			$sets = false;
			$free = '!' === $m[2];   // written so that one name for all of them is enough: "(6) table lamp", "6 x table lamp"
			if ( 'x' === ( $w[ $j ] ?? '' ) ) {
				$free = true;
				$j++;
			}
			if ( in_array( $w[ $j ] ?? '', [ 'set', 'sets' ], true ) && 'of' === ( $w[ $j + 1 ] ?? '' ) && preg_match( '/^(\d{1,2})!?$/', $w[ $j + 2 ] ?? '', $of ) ) {
				$n   *= (int) $of[1];
				$j   += 3;
				$free = $sets = true;
			}
			$k = in_array( $w[ $j ] ?? '', self::PIECES, true ) ? ( 'of' === ( $w[ $j + 1 ] ?? '' ) ? 2 : 1 ) : 0;
			if ( $k && self::name_at( $w, $j + $k, $names['any'] ) ) {
				$free = true;   // "7 pcs table lamp"
				$j   += $k;
			}
			$before = $w[ $i - 1 ] ?? '';
			$said   = $work || self::says_work( array_slice( $w, 0, $i ) );
			if ( ! $free && ! $loose && ! self::leads( array_slice( $w, 0, $i ), $names ) ) {
				continue;   // "Series S 15 lamps": what the number belongs to is not said
			}
			if ( 'of' === $before && in_array( $w[ $i - 2 ] ?? '', [ 'set', 'sets' ], true ) ) {
				$free = $sets = true;   // "Set of 3 table lamps"
			} elseif ( ! $loose && in_array( $before, self::BEFORE, true ) && ! ( 'of' === $before && ( $said || in_array( $w[ $i - 2 ] ?? '', [ 'total', 'lot', 'sale', 'supply' ], true ) ) ) ) {
				continue;
			}
			for ( $k = 0, $plain = true; $k <= self::BETWEEN && isset( $w[ $j + $k ] ); $k++ ) {
				$len  = self::name_at( $w, $j + $k, $free || 1 === $n ? $names['any'] : $names['many'] );
				$weak = ! $len && $plain ? self::name_at( $w, $j + $k, $names['last'] ) : 0;
				$weak = $weak && ( self::alone( array_slice( $w, 0, $i ), array_slice( $w, $j + $k + $weak ), $names ) || ( ! $loose && 0 === $k && self::name_at( $w, $j, $names['unit'] ) && self::named_right_before( $w, $i, $names ) ) ) ? $weak : 0;
				if ( $len || $weak ) {
					$to = $j + $k + ( $len ?: $weak );
					if ( self::each_of( array_slice( $w, $to, 3 ), $names ) || preg_match( self::NOT_SOLD, implode( ' ', array_slice( $w, $to ) ) ) ) {
						$n = 0;   // "3 lamps per room": how many rooms is not said. "3 lamps not included"
					}
					$out[] = self::one( $n, $total, $plain, $sets, '!' === $m[2], (bool) $said );
					$i     = $to - 1;
					break;
				}
				$word = $w[ $j + $k ];
				if ( ! in_array( $word, self::NEUTRAL, true ) ) {
					$plain = false;
					if ( ! self::describes( $word ) ) {
						break;
					}
				}
			}
		}
		return $out;
	}

	private static function says_work( array $words ): bool {
		return (bool) preg_match( '/(?:^| )(?:' . self::WORK . ')(?: |$)/', implode( ' ', $words ) );
	}

	/** Is all that stands before a number the item's name, work on it, or words that lead up to a count? */
	private static function leads( array $before, array $names ): bool {
		for ( $i = 0, $k = count( $before ); $i < $k; $i++ ) {
			$len = self::name_at( $before, $i, $names['any'] );
			if ( $len ) {
				$i += $len - 1;
			} elseif ( ! in_array( $before[ $i ], self::LEAD, true ) && ! self::says_work( [ $before[ $i ] ] ) ) {
				return false;
			}
		}
		return true;
	}

	/** Does a word only describe what is sold (a colour, a size, "painted")? */
	public static function describes( string $word ): bool {
		static $own = null, $of = null;
		$more = (array) apply_filters( 'zcc_describing_words', [] );
		if ( $of !== $more ) {
			$of  = $more;
			$own = array_map( static function ( $w ) { return is_string( $w ) ? mb_strtolower( trim( $w ) ) : ''; }, $more );
		}
		return in_array( $word, self::DESCRIBING, true ) || in_array( $word, $own, true ) || (bool) preg_match( '/^\pL{3,}ed$/u', $word );
	}

	/**
	 * "9 lamps" for a table lamp counts only when nothing else is said with it: before it at most the item's own name, or
	 * "total of", after it nothing.
	 */
	private static function alone( array $before, array $after, array $names ): bool {
		$len = self::name_at( $before, 0, $names['any'] );
		return ! array_diff( array_slice( $before, $len ), [ 'total', 'of', 'a', 'set', 'sets', '~' ] ) && ! array_diff( $after, [ 'total', 'in', 'altogether', '~' ] );
	}

	/**
	 * Does what is said up to word $at end in the item's own name, with nothing before it but words that lead up to a count?
	 * Then the pieces after the number are the item's, whatever else is said of them: "Rewire 2 lamps on site" for an item
	 * called "rewire" that is counted in lamps.
	 */
	private static function named_right_before( array $w, int $at, array $names ): bool {
		for ( $i = 0; $i < $at; $i++ ) {
			if ( self::name_at( $w, $i, $names['any'] ) === $at - $i ) {
				return self::leads( array_slice( $w, 0, $i ), $names );
			}
		}
		return false;
	}

	private static function one( int $n, bool $total, bool $plain, bool $sets, bool $bracket, bool $work ): array {
		return [ 'n' => $n, 'total' => $total, 'plain' => $plain, 'sets' => $sets, 'bracket' => $bracket, 'work' => $work ];
	}

	private static function fits( int $n ): bool {
		return $n > 0 && $n <= self::MAX;
	}

	/** Do the words after "3 lamps" say so many to each of something: "per room", "each side", "in each hall"? A price per lamp does not. */
	private static function each_of( array $after, array $names ): bool {
		$at = in_array( $after[0] ?? '', [ 'per', 'each', 'every' ], true ) ? 1 : ( in_array( $after[0] ?? '', [ 'in', 'on', 'for', 'at' ], true ) && in_array( $after[1] ?? '', [ 'each', 'every' ], true ) ? 2 : 0 );
		return $at > 0 && isset( $after[ $at ] ) && ! in_array( $after[ $at ], [ 'piece', 'unit', 'pc', '~' ], true ) && ! self::name_at( $after, $at, $names['any'] );
	}

	/** One number out of all that count the item: 0 when none does, null when they can be read two ways. */
	private static function together( array $c ): ?int {
		if ( ! $c || in_array( 0, array_column( $c, 'n' ), true ) ) {
			return $c ? null : 0;
		}
		$totals = array_values( array_unique( array_column( array_filter( $c, static function ( $x ) { return $x['total']; } ), 'n' ) ) );
		if ( $totals ) {
			return 1 === count( $totals ) ? $totals[0] : null;
		}
		$n    = array_column( $c, 'n' );
		$sum  = array_sum( $n );
		$rest = $sum - $n[0];
		if ( ! $rest ) {
			return $n[0];
		}
		$seps = [];
		for ( $i = 1, $k = count( $c ); $i < $k; $i++ ) {
			$seps[] = $c[ $i ]['chunk'] === $c[ $i - 1 ]['chunk'] ? ',' : $c[ $i ]['sep'];
		}
		if ( '-' === $seps[0] ) {
			// "5 lamps - 2 white lamps and 3 black lamps". Not "5 lamps - 3 lamps": five, or three?
			return $c[0]['plain'] && ( $rest === $n[0] || ( $rest < $n[0] && ! $c[1]['plain'] ) ) ? $n[0] : null;
		}
		if ( in_array( '-', $seps, true ) ) {
			return null;
		}
		if ( $rest === $n[0] && $k > 2 ) {
			return $c[0]['plain'] ? $n[0] : null;                       // "5 lamps, 2 white lamps and 3 black lamps"
		}
		return $rest < $n[0] && $c[0]['plain'] && ! $c[1]['plain'] && ',' === $seps[0] ? null : $sum;   // "5 lamps, 2 white lamps": 5 or 7?
	}

	/* ─────────────────────────── several things on one line ─────────────────────────── */

	/** The thing a list names here ("3 desk lamps for the office" → "desk lamps"), or '' when these words count no thing. */
	private static function listed_thing( array $w, bool $listed ): string {
		if ( ! preg_match( '/^\d{1,3}!?$/', $w[0] ) && ! ( $listed && in_array( $w[0], [ 'a', 'an' ], true ) ) ) {
			return '';
		}
		$i = 'x' === ( $w[1] ?? '' ) ? 2 : 1;
		if ( in_array( $w[ $i ] ?? '', [ 'set', 'sets' ], true ) && 'of' === ( $w[ $i + 1 ] ?? '' ) ) {
			$i += preg_match( '/^\d+!?$/', $w[ $i + 2 ] ?? '' ) ? 3 : 2;
		}
		$phrase = [];
		foreach ( array_slice( $w, $i ) as $x ) {
			if ( in_array( $x, self::BEFORE, true ) || 'each' === $x || preg_match( '/\d/', $x ) ) {
				break;
			}
			if ( '~' !== $x ) {
				$phrase[] = $x;
			}
		}
		$phrase = implode( ' ', $phrase );
		return preg_match( '/\pL{3}/u', $phrase ) ? $phrase : '';
	}

	/** Is the item named, without a number, before the list begins? */
	private static function named_before( array $chunks, int $first, array $item ): bool {
		foreach ( array_slice( $chunks, 0, $first ) as $c ) {
			if ( self::names_it( $c['words'], $item ) ) {
				return true;
			}
		}
		return false;
	}

	/** Is this phrase, which the catalog does not know, a thing that is sold, and not a room, a coat of paint or a screw? */
	private static function is_thing( string $phrase ): bool {
		return ! preg_match( '/(?:^| )(?:' . self::NO_THING . ')$/', $phrase ) && ! preg_match( '/^(?=\w*s |people |men )(?:' . self::NO_THING . ') /', $phrase );
	}

	/**
	 * The line counts one known item. Does it list something else that the catalog does not know, so that the line is not
	 * about this item alone? Something listed before it ("2 stools and a shelf"), or another sort of the same thing ("2 floor
	 * lamps, 3 desk lamps"). Anything else after it is a detail of the item.
	 */
	private static function something_else( array $chunks, array $things, array $item ): bool {
		$seen = $dash = false;
		$last = self::names( $item )['last'];
		foreach ( $chunks as $i => $c ) {
			$dash = $dash || '-' === $c['sep'];
			$t    = $things[ $i ] ?? null;
			if ( $t && $t['item'] ) {
				$seen = true;
				$dash = false;   // since the item was named, has a dash begun to describe it?
			}
			if ( ! $t || $t['item'] ) {
				continue;
			}
			if ( ! self::is_thing( $t['phrase'] ) ) {
				continue;
			}
			$words = explode( ' ', $t['phrase'] );
			if ( ! $seen && self::same_list( $chunks, $things, $i ) ) {
				return true;
			}
			$sort  = array_diff( array_slice( $words, 0, -1 ), self::NEUTRAL );
			if ( ! $sort || ! in_array( end( $words ), array_diff( $last, self::PIECES ), true ) ) {
				continue;
			}
			if ( ! $dash || array_filter( $sort, static function ( $w ) { return ! self::describes( $w ); } ) ) {
				return true;   // ("5 table lamps - 2 white lamps ...": after a dash that is a detail)
			}
		}
		return false;
	}

	/** Does the list go on from chunk $i to a known item with commas and "and" alone? */
	private static function same_list( array $chunks, array $things, int $i ): bool {
		for ( $j = $i + 1; isset( $chunks[ $j ] ) && '-' !== $chunks[ $j ]['sep']; $j++ ) {
			if ( ! empty( $things[ $j ]['item'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** Each item of a list with its number; null when one of them is not known, or has no number of its own. */
	private static function parts( array $chunks, array $things, array $known, callable $find ): ?array {
		$own = [];
		foreach ( $chunks as $i => $c ) {
			if ( isset( $things[ $i ] ) ) {
				$t = $things[ $i ];
				if ( $t['item'] ) {
					$own[ (string) $t['item']['id'] ][ $i ] = $c;
				} elseif ( self::is_thing( $t['phrase'] ) ) {
					return null;
				}
			} elseif ( ! $c['aside'] ) {
				if ( preg_match( self::own_number(), implode( ' ', $c['words'] ) ) ) {
					return null;   // "Hall 2 floor lamps, 3 desk lamps": a number that stands in no list
				}
				$it = $find( implode( ' ', $c['words'] ) );
				if ( is_array( $it ) && ! isset( $known[ (string) $it['id'] ] ) ) {
					return null;   // "2 floor lamps, table lamp, 3 shelves": one of them says no number
				}
			}
		}
		$out = [];
		foreach ( $own as $id => $mine ) {
			foreach ( $mine as $i => $c ) {
				if ( in_array( $c['words'][0], [ 'a', 'an' ], true ) ) {
					$mine[ $i ]['words'][0] = '1';
				}
			}
			$n = self::together( self::counts( $mine, $known[ $id ] ) );
			if ( ! $n || count( self::counts( $mine, $known[ $id ] ) ) !== count( $mine ) ) {
				return null;
			}
			$out[ (string) $id ] = $n;
		}
		return $out;
	}
}
