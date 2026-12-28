<?php
/**
 * ZANA_Count_Words — is this message a question about how many pieces were sold, of what, and when? Pure words: no read and
 * no model. What can be counted comes from the catalog (ZDZ_Item_Engine: every countable item's
 * name, aliases, unit nouns, subtype and parent), the period from ZANA_Ledger_Periods, which never widens or guesses one.
 *
 * read() answers null, or what the question asks:
 *   ids      the catalog items it names, [] for every countable item ("how many units …")
 *   period   array( from, to, label ), kept as the person said it
 *   periods  every period it names, in that order: one, or two or three to be put side by side ("in November than in
 *            October"), each counted for itself
 *   by       what it asks the count by: 'month', 'quarter', 'year' ("by month this year", "which month of 2025 ...")
 *   lead     'sold', or 'paid' when it is worded about pay ("… did we get paid for", "… by paid date")
 *   whole    every word of it was understood: it asks this count and nothing else, so code may answer it. When false, the
 *            count belongs in the answer but the question asks more, so the model writes it from the count (as data)
 *   plain    nothing in it narrows or adds to the count, although it may compare: the only questions that may be answered
 *            from an old copy while the billing system cannot be read (the count of all lamps is not that of the blue ones)
 *   parts    each month's (quarter's, year's) own count belongs in the answer (ZANA_Count_Parts)
 *
 * null, always: a count of jobs, customers, invoices or estimates (the ledger's); no catalog word; no period, an unclear
 * one, or more than three; and, unless every word was understood, a question narrowed to a place, a person, a customer or a payment
 * status (the count is the whole company's), one that asks for advice, stock or a plan, or one with no sold / installed
 * word. A question in Spanish ("¿Cuántas … vendimos en noviembre?") is read too; its answer is the model's to write.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Count_Words {

	const MAX_CHARS = 400;

	/** Asks how many. */
	const ASKS    = '/\bhow many\b|\b(?:total )?(?:number|count|quantity|qty|tally) of\b/';
	const ASKS_ES = '/(?:^|\by )cuant[oa]s\b|\b(?:numero|cantidad)(?: total)? de\b/';

	/** Words for selling or putting in. */
	const SELLS    = '/\b(?:sold|sell|selling|sales|install(?:s|ed|ing)?|put in|invoiced?|billed|(?:did|have|had) (?:we|you|they)(?: do| done)?|get paid|got paid|paid|pay)\b/';
	const SELLS_ES = '/\b(?:vend(?:imos|ieron|io|id[oa]s?|emos)|instal(?:amos|aron|o|ad[oa]s?)|pusimos|pusieron|puest[oa]s|hicimos|pag(?:aron|amos|ad[oa]s?))\b/';

	/** Things that are counted by the ledger, not by the piece. */
	const NOT_PIECES    = 'jobs?|customers?|clients?|invoices|estimates?|quotes?|bids?|leads?|houses|homes|households|appointments?|calls?|orders?|visits?|projects?|installs|installations?';
	const NOT_PIECES_ES = 'trabajos?|clientes?|encargos?|facturas?|obras?|presupuestos?|cotizaciones?|estimados?|prospectos?|proyectos?|visitas?|casas|hogares|citas?|llamadas?|pedidos?|ordenes|instalaciones|veces|dia(?:s)?|horas|semanas|meses|personas?';

	/** Words that join a piece to such a thing without making it one ("lamps on the invoices", "shelves per job"). */
	const BETWEEN = '/ (?:did|do|does|were|was|are|is|have|has|had|we|they|you|on|in|for|from|across|per|with|to|of|at|by|en|de|del|por|para|con|que|vendimos|instalamos) /';

	/** Every word a plain count question may hold besides the catalog's and the period's. */
	const FILLER = array( 'how', 'many', 'number', 'count', 'quantity', 'qty', 'tally', 'of', 'what', 'whats', 'which', 'was', 'were', 'is', 'are', 'the', 'did', 'do', 'have', 'has', 'had', 'we',
		'you', 'our', 'us', 'been', 'sell', 'sold', 'selling', 'sales', 'sale', 'install', 'installed', 'put', 'in', 'invoice', 'invoiced', 'billed', 'done', 'and', 'or', 'any', 'all', 'a', 'an',
		'total', 'totals', 'together', 'altogether', 'there', 'got', 'get', 'give', 'tell', 'show', 'me', 'please', 'pls', 'can', 'could', 'i', 'see', 'know', 'want', 'to', 'company', 'wide', 'whole', 'as',
		'hey', 'ok', 'okay', 'for', 'during', 'that', 'went', 'out', 'by', 'date' );

	/** Words a period is said with. None of them is a product's name. */
	const PERIOD = array( 'this', 'last', 'past', 'previous', 'year', 'years', 'month', 'months', 'week', 'weeks', 'day', 'days', 'quarter', 'q1', 'q2', 'q3', 'q4', 'first', 'second', 'third', 'fourth',
		'today', 'yesterday', 'so', 'far', 'ytd', 'mtd', 'date', 'since', 'in', 'during', 'for', 'over', 'of', 'the', 'from', 'on', 'to', 'now', 'through', 'onward', 'onwards' );

	/** What may stand beside a period that ZANA_Ledger_Periods has read and taken out: any other word, or a number, is not understood. */
	const BESIDE = array( 'in', 'during', 'for', 'over', 'of', 'the', 'from', 'on', 'so', 'far', 'within', 'now' );

	/** One figure for each month, quarter or year is asked for. Months and quarters are taken out before the period is read; "by year" the period reader knows. */
	const BY = array(
		'month'   => '/\b(?:by|per|each|every|which|what|best|worst|busiest|slowest) (?:calendar )?months?\b|\bmonth[ -](?:by|over|on)[ -]month\b|\bmonthly\b/',
		'quarter' => '/\b(?:by|per|each|every|which|what|best|worst|busiest|slowest) (?:calendar )?quarters?\b|\bquarter[ -](?:by|over|on)[ -]quarter\b|\bquarterly\b/',
		'year'    => '/\b(?:by|per|each|every|which|what|best|worst|busiest|slowest) (?:calendar )?years?\b|\byear[ -](?:by|over|on)[ -]year\b|\b(?:yearly|annual(?:ly)?)\b/',
	);
	const BY_ES = array(
		'month' => '/\b(?:por|cada) mes\b|\bmes (?:a|por) mes\b|\bmensual(?:es|mente)?\b/',
		'year'  => '/\b(?:por|cada) ano\b|\bano (?:a|por) ano\b|\banual(?:es|mente)?\b/',
	);

	/** Words that set one period, or one item, against another. */
	const COMPARES = array( 'more', 'less', 'fewer', 'most', 'least', 'fewest', 'than', 'compare', 'compared', 'comparing', 'comparison', 'with', 'versus', 'vs', 'against', 'difference', 'between', 'better', 'worse', 'up', 'down', 'higher', 'lower', 'or' );

	/** Money is asked about: a count is only carried along. */
	const MONEY = '/\p{Sc}|\b(?:revenue|money|dollars?|euros?|pounds|amounts?|turnover|income|profits?|margins?|values?|worth|prices?|cost|costs|billed|much)\b/u';

	/** What a plain question in Spanish may hold besides the catalog's words. */
	const FILLER_ES = array( 'cuantos', 'cuantas', 'numero', 'cantidad', 'total', 'de', 'del', 'en', 'el', 'la', 'los', 'las', 'y', 'por', 'cada', 'a', 'se', 'nos', 'hemos', 'fueron', 'que', 'lo', 'va', 'mes', 'ano', 'semana', 'pasado', 'pasada', 'anterior',
		'este', 'esta', 'hoy', 'ayer', 'vendimos', 'vendieron', 'vendio', 'vendidos', 'vendidas', 'vendido', 'vendida', 'instalamos', 'instalaron', 'instalados', 'instaladas', 'pusimos', 'hicimos' );

	/** The pay wording of a piece count: taken out before the words are checked; the answer then leads with the paid count. */
	const PAID_SHAPES = array(
		'/\b(?:did|do|have|has|had|were|was) (?:we|you|they|the company) (?:pay|paid|paying)(?: (?:the |our )?(?:people|staff|workers|drivers|installers|techs|technicians|crews?|them))?(?: out)? (?:for|on)\b/',
		'/\b(?:did |do |have |had |were |was )?(?:we |you |they |(?:the |our )?(?:people|staff|workers|drivers|installers|techs|technicians|crews?) )?(?:get|gets|got|getting|be|been|being|were|was) paid(?: out)?(?: for| on)?\b/',
		'/\bpaid(?: out)? (?:for|on)\b/',
		'/\bby (?:the )?(?:paid date|payment date|date (?:it was |they were )?paid|pay date)\b/',
		'/\b(?:count(?:s|ed)?|go(?:es)?|went) (?:toward|towards|to|for) (?:the )?(?:commissions?|pay|payroll)\b/',
		'/\b(?:the )?commission (?:count|calculator|app|tool)(?: s)?(?: (?:count|counted|show|shows|say|says|have|has))?(?: for)?\b/',
		'/\bcommissionable\b/',
		'/\b(?:were|was|are) paid\b|\bpaid\b/',
	);

	/** Advice, stock, orders, documents to write: the count is not what is asked. */
	const OTHER = '/\b(?:should|would|might|ought|why|advice|advise|tips?|ideas?|strateg\w*|goals?|targets?|forecast\w*|project(?:ed|ion|ions)|budget\w*|stock|inventory|on hand|left over|need|needs|needed|order|ordered|ordering|orders|estimate\w*|quoted?|quotes|measured?|schedul\w*|booked|deliver\w*|email|e-mail|write|draft|post|message|remind\w*|warrant\w*|repair\w*|broken|return(?:s|ed)|refund\w*|cancel\w*|debo|debemos|deberia\w*|necesit\w*|consejos?|escrib\w*|redact\w*)\b/';

	/** Words that narrow a count to less than the whole company. */
	const NARROWER = '/\b(?:towns?|city|cities|areas?|zips?|zip ?codes?|postcodes?|neighbou?rhoods?|regions?|county|counties|coast(?:al)?|valley|islands?|downtown|suburbs?|north|south|east|west|salesperson|salespeople|sales ?reps?|reps?|sold by|delivered by|installed by|by (?:rep|person|installer|crew|town|city|customer)|each (?:rep|person|installer|crew)|per (?:rep|person|installer|crew)|territor(?:y|ies)|my|mine|i|unpaid|outstanding|overdue|owed?|owing|customers?|clients?|residential|commercial|retail|wholesale|schools?|hotels?|restaurants?|homeowners?|builders?|contractors?|lead sources?|referr\w*|google|tag(?:s|ged)?|streets?|avenue|jobsite|offices?|teams?|zones?|who|whose|mi|mis)\b|\$ ?\d|\bjobs? (?:over|under|above|below)\b/';

	/** Asking for the answer is not being the subject of it ("can I see …", "show me …"). */
	const ASKING = '/\b(?:can|could|may|would) (?:i|you) (?:please )?(?:see|get|have|know|tell me|show me|give me)\b|\bi (?:would )?(?:want|like|need|wanted)(?: to)? (?:know|see)\b|\b(?:show|tell|give) me\b/';

	/** What a count may be split by without being narrowed. */
	const SPLITS = array( 'type', 'kind', 'brand', 'size', 'colour', 'color', 'model', 'style', 'family', 'category' );

	/** The generic nouns: every countable item. */
	const EVERY = array( 'unit', 'piece', 'item', 'product', 'thing', 'unidad', 'pieza', 'producto' );

	const MONTHS_ES = array( 'enero' => 'january', 'febrero' => 'february', 'marzo' => 'march', 'abril' => 'april', 'mayo' => 'may', 'junio' => 'june', 'julio' => 'july', 'agosto' => 'august',
		'septiembre' => 'september', 'setiembre' => 'september', 'octubre' => 'october', 'noviembre' => 'november', 'diciembre' => 'december' );

	/** @var array|null phrase => item ids, for this request */
	private static $vocabulary = null;

	/** Tests hand in the vocabulary's items: [ id => { display_name, aliases, unit_noun_singular, unit_noun_plural, subtype, parent_item_id } ]. */
	public static $items = null;

	public static function flush(): void {
		self::$vocabulary = null;
	}

	/* ─────────────────────────── the words ─────────────────────────── */

	/** Lower case, accents off, "# of" spelled out, marks to spaces, one space. */
	public static function plain( string $s ): string {
		$s = mb_strtolower( $s );
		$s = strtr( $s, array( 'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o',
			'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ñ' => 'n', 'ç' => 'c', "\u{2019}" => "'", "\u{2018}" => "'" ) );
		$s = (string) preg_replace( '/#\s*of\b/', ' number of ', $s );
		$s = (string) preg_replace( "/\\b(what|that|how|it|we|you|they)'(?:s|ve|re|d|ll)\\b/", '$1', $s );
		$s = (string) preg_replace( '/[^\p{L}\p{N}$]+/u', ' ', $s );
		return trim( (string) preg_replace( '/\s+/', ' ', $s ) );
	}

	/** A name as the vocabulary keeps it: plain words, each without its plural s. */
	private static function phrase( string $s ): string {
		$w = array_filter( explode( ' ', self::plain( $s ) ), 'strlen' );
		return implode( ' ', array_map( array( __CLASS__, 'singular' ), $w ) );
	}

	private static function singular( string $w ): string {
		return ( mb_strlen( $w ) > 3 && 's' === substr( $w, -1 ) && ! preg_match( '/(?:ss|us|is)$/', $w ) ) ? substr( $w, 0, -1 ) : $w;
	}

	/**
	 * What the catalog can count, by the words people use: phrase => the item ids it means. A subtype, a parent item and a
	 * unit noun mean every item under them. A word that is a filler, a period or a generic noun is never a product.
	 */
	public static function vocabulary(): array {
		if ( null !== self::$vocabulary ) {
			return self::$vocabulary;
		}
		self::$vocabulary = array();
		$items            = self::$items;
		$labels           = array();
		if ( null === $items ) {
			$items = array();
			try {
				if ( class_exists( 'ZDZ_Item_Engine' ) ) {
					$items = (array) ZDZ_Item_Engine::all( array( 'countable' => true ) );
					if ( $items && function_exists( 'taxonomy_exists' ) ) {
						foreach ( ZDZ_Item_Engine::subtypes() as $s ) {
							$labels[ (string) $s['slug'] ] = (string) $s['label'];
						}
					}
				}
			} catch ( \Throwable $e ) {
				$items = array();
			}
		}
		$common = array_merge( self::FILLER, self::PERIOD, self::EVERY );
		foreach ( $items as $id => $it ) {
			$sub    = (string) ( $it['subtype'] ?? '' );
			$names  = array( (string) ( $it['display_name'] ?? '' ), (string) ( $it['unit_noun_singular'] ?? '' ), (string) ( $it['unit_noun_plural'] ?? '' ), str_replace( array( '-', '_' ), ' ', $sub ), (string) ( $labels[ $sub ] ?? '' ) );
			$parent = '' !== (string) ( $it['parent_item_id'] ?? '' ) ? ( self::$items[ $it['parent_item_id'] ] ?? ( null === self::$items && class_exists( 'ZDZ_Item_Engine' ) ? ZDZ_Item_Engine::get( $it['parent_item_id'] ) : null ) ) : null;
			foreach ( array_filter( array( $it, $parent ), 'is_array' ) as $of ) {
				$names[] = (string) ( $of['display_name'] ?? '' );
				foreach ( (array) ( $of['aliases'] ?? array() ) as $a ) {
					$names[] = is_array( $a ) ? (string) ( $a['value'] ?? '' ) : (string) $a;
				}
			}
			$noun = self::phrase( (string) ( $it['unit_noun_singular'] ?? '' ) );
			$many = self::phrase( (string) ( $it['unit_noun_plural'] ?? '' ) );
			foreach ( $names as $n ) {
				$p = self::phrase( $n );
				if ( mb_strlen( $p ) < 3 || ! array_diff( explode( ' ', $p ), $common ) ) {
					continue;
				}
				self::$vocabulary[ $p ][ (string) $id ] = true;
				if ( '' !== $noun && '' !== $many && $noun !== $many && ' ' . $noun === substr( ' ' . $p, -strlen( ' ' . $noun ) ) ) {
					self::$vocabulary[ substr( $p, 0, strlen( $p ) - strlen( $noun ) ) . $many ][ (string) $id ] = true;   // "oak shelves" for "Oak shelf"
				}
			}
		}
		self::$vocabulary = array_map( 'array_keys', self::$vocabulary );
		return self::$vocabulary;
	}

	/**
	 * The items these words name: { ids, every (a generic noun), left (the words that are no item) }. At each word the
	 * longest name that starts there wins.
	 */
	public static function named( array $words ): array {
		$v    = self::vocabulary();
		$max  = 1;
		foreach ( array_keys( $v ) as $p ) {
			$max = max( $max, substr_count( (string) $p, ' ' ) + 1 );
		}
		$one  = array_map( array( __CLASS__, 'singular' ), $words );
		$ids  = array();
		$left = array();
		$all  = false;
		for ( $i = 0, $n = count( $words ); $i < $n; $i++ ) {
			for ( $len = min( $max, $n - $i ); $len >= 1; $len-- ) {
				$p = implode( ' ', array_slice( $one, $i, $len ) );
				if ( isset( $v[ $p ] ) ) {
					$ids = array_merge( $ids, $v[ $p ] );
					$i  += $len - 1;
					continue 2;
				}
			}
			if ( in_array( $one[ $i ], self::EVERY, true ) ) {
				$all = true;
			} else {
				$left[] = $words[ $i ];
			}
		}
		return array( 'ids' => array_values( array_unique( array_map( 'strval', $ids ) ) ), 'every' => $all, 'left' => $left );
	}

	/* ─────────────────────────── the question ─────────────────────────── */

	public static function read( string $message ): ?array {
		$raw = trim( $message );
		if ( '' === $raw || mb_strlen( $raw ) > self::MAX_CHARS || ! self::vocabulary() ) {
			return null;
		}
		$t    = self::plain( $raw );
		$es   = 1 === preg_match( self::ASKS_ES, $t ) || 1 === preg_match( '/\x{bf}\s*cu[a\x{e1}]nt[oa]s\b/iu', $raw );
		$asks = $es || 1 === preg_match( self::ASKS, $t );
		$sold = 1 === preg_match( $es ? self::SELLS_ES : self::SELLS, $t );
		if ( ( ! $asks && ! $sold ) || self::counts_things( $t ) ) {
			return null;
		}
		list( $said, $by ) = $es ? self::by( $t, self::BY_ES ) : self::by( self::period_text( $raw ), array_diff_key( self::BY, array( 'year' => 1 ) ) );
		$said    = $es ? self::english_period( $said, $raw ) : $said;
		$periods = self::periods( $said, $by );
		if ( ! $periods ) {
			return null;   // none, an unclear one, or too many: never a guessed window
		}
		$rest = $es ? $t : self::plain( ZANA_Ledger_Periods::without( $said ) );   // the period is read: what is left has to be known too
		if ( ! $es ) {
			list( $rest, $years ) = self::by( $rest, array( 'year' => self::BY['year'] ) );
			$by                   = array_merge( $by, $years );
		}
		$paid = false;
		if ( ! $es ) {
			foreach ( self::PAID_SHAPES as $re ) {
				$rest = (string) preg_replace( $re, ' ', $rest, -1, $n );
				$paid = $paid || $n > 0;
			}
		} else {
			$paid = 1 === preg_match( '/\bpag(?:aron|amos|ad[oa]s?)\b|\bcomision(?:es)?\b/', $t );
		}
		$named = self::named( array_values( array_filter( explode( ' ', $rest ), 'strlen' ) ) );
		if ( ! $named['ids'] && ! $named['every'] ) {
			return null;   // nothing the catalog counts
		}
		$unknown = array_filter( $named['left'], function ( $w ) {
			return ! in_array( $w, self::FILLER, true ) && ! in_array( $w, self::BESIDE, true );
		} );
		$whole = ! $es && ! $unknown && 1 === count( $periods );
		$plain = $es ? ! preg_grep( '/^20\d\d$/', array_diff( $named['left'], self::FILLER_ES, array_keys( self::MONTHS_ES ) ), PREG_GREP_INVERT ) : ! array_diff( $unknown, self::COMPARES );
		$money = 1 === preg_match( self::MONEY, $t . ( preg_match( '/\p{Sc}/u', $raw ) ? ' $' : '' ) );
		if ( ! $asks && ! ( $named['ids'] && ( $whole || ( ( $by || count( $periods ) > 1 ) && ! $money ) ) ) ) {
			return null;   // "Desk lamps sold in November?" is a count only when that is all it says, or when months are set side by side
		}
		if ( ! $whole ) {
			$ask = (string) preg_replace( self::ASKING, ' ', $t );
			if ( ! $sold || 1 === preg_match( self::OTHER, $ask ) || self::narrower( $raw, $ask ) ) {
				return null;
			}
		}
		return array( 'ids' => $named['ids'], 'period' => $periods[0], 'lead' => $paid ? 'paid' : 'sold', 'whole' => $whole,
			'periods' => $periods, 'by' => $by, 'plain' => $plain, 'parts' => $by || ( ! $whole && ! $money ) );
	}

	/** The text without the words that ask for one figure each month (quarter, year), and which of them it asks for. */
	public static function by( string $said, array $patterns = self::BY ): array {
		$by = array();
		foreach ( $patterns as $unit => $re ) {
			$x = (string) preg_replace( $re, ' ', $said, -1, $n );
			if ( $n > 0 ) {
				$by[] = $unit;
				$said = trim( (string) preg_replace( '/\s+/', ' ', $x ) );
			}
		}
		return array( $said, $by );
	}

	/** The periods a text names, one to three, each with one reading; array() otherwise. A breakdown has one. */
	private static function periods( string $said, array $by ): array {
		$r = ZANA_Ledger_Periods::read( $said );
		if ( $r['unclear'] || $r['loose'] || $r['ahead'] || count( $r['periods'] ) > ( $by ? 1 : 3 ) ) {
			return array();
		}
		return array_map( function ( $p ) { return array_slice( $p, 0, 3 ); }, array_values( $r['periods'] ) );
	}

	/** The message as the period reader takes it: lower case, its marks kept (a range, a date). */
	public static function period_text( string $raw ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', (string) preg_replace( '/[?!;:"()]+|[.,](?!\d)/', ' ', ZANA_Ledger_Rules::fold( $raw ) ) ) );
	}

	/**
	 * "How many jobs / customers / invoices …" counts those, and a product word right before one is part of it ("desk lamp
	 * jobs"). With a verb or a preposition between them it is a count of pieces ("lamps on the invoices", "shelves per job").
	 */
	public static function counts_things( string $t ): bool {
		if ( ! preg_match( '/\b(?:how many|number of|count of|cuant[oa]s|numero de|cantidad de) ((?:[\p{L}\p{N}]+ ){0,5}?)(?:' . self::NOT_PIECES . '|' . self::NOT_PIECES_ES . ')\b/u', $t, $m ) ) {
			return false;
		}
		return ! preg_match( self::BETWEEN, ' ' . $m[1] ) || ! ( self::named( array_values( array_filter( explode( ' ', $m[1] ), 'strlen' ) ) )['ids'] );
	}

	/** A place, a person, a customer or a payment status: the count is the whole company's, so not this one's. Errs toward yes. */
	public static function narrower( string $raw, string $t ): bool {
		if ( preg_match( self::NARROWER, $t ) || preg_match( '/(?<![\d$.,])\d{5}(?![\d,])/', $raw ) ) {
			return true;
		}
		$known = function ( string $w ): bool {
			$w = self::phrase( $w );
			if ( '' === $w || isset( ZANA_Ledger_Periods::MONTHS[ $w ] ) || isset( self::MONTHS_ES[ $w ] ) || isset( ZANA_Ledger_Periods::NUMBER_WORDS[ $w ] ) || preg_match( '/^(?:\d+|q[1-4]|commission|calculator|charts?|el|la|los|las|este|esta|mes|ano|semana)$/', $w ) ) {
				return true;
			}
			if ( in_array( $w, self::EVERY, true ) || in_array( $w, self::SPLITS, true ) || in_array( $w, array_map( array( __CLASS__, 'singular' ), array_merge( self::FILLER, self::PERIOD ) ), true ) ) {
				return true;
			}
			foreach ( array_keys( self::vocabulary() ) as $p ) {
				if ( in_array( $w, explode( ' ', (string) $p ), true ) ) {
					return true;
				}
			}
			return false;
		};
		// a name after a preposition ("in Northtown", "for riley"), or the one who sold ("did casey sell")
		if ( preg_match_all( '/\b(?:in|at|near|around|for|from|through|via|by|en|para) ([\p{L}][\p{L}\p{N}]+)/u', $t, $m ) ) {
			foreach ( $m[1] as $w ) {
				if ( ! $known( $w ) ) {
					return true;
				}
			}
		}
		if ( preg_match( '/\bdid (\p{L}+) (?:\p{L}+ )?(?:sell|install|do|put|get|earn)\b/u', $t, $m ) && ! in_array( $m[1], array( 'we', 'you', 'they', 'it', 'our', 'the', 'everyone', 'everybody' ), true ) && ! $known( $m[1] ) ) {
			return true;
		}
		// a capitalised word that does not start a sentence and is no month, period or product
		foreach ( preg_split( '/(?<=[.?!])\s+/u', $raw ) as $sentence ) {
			foreach ( array_slice( (array) preg_split( '/[\s\-]+/u', trim( (string) $sentence ), -1, PREG_SPLIT_NO_EMPTY ), 1 ) as $w ) {
				$w = (string) preg_replace( '/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $w );
				if ( preg_match( '/^\p{Lu}/u', $w ) && ! $known( $w ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** The Spanish words of a period in the period reader's English; a word it cannot place exactly makes the period unclear. */
	private static function english_period( string $t, string $raw = '' ): string {
		$mes = implode( '|', array_keys( self::MONTHS_ES ) );
		if ( preg_match( '/\b(?:desde|hasta|entre|antes|despues|cada|promedio|trimestres?|temporadas?|ultim[oa]s?|proxim[oa]s?|siguiente|finales?|principios?|inicios?|mediados|quincenas?|mitad|hace)\b|\b\d{1,2} (?:al \d{1,2} )?de \p{L}+/u', $t )
			|| preg_match( '/\b\d{1,2} (?:' . $mes . ')\b|\b(?:' . $mes . ') \d{1,2}\b|\b(?:' . $mes . ') (?:pasado|anterior)\b|\b(?:pasado|anterior) (?:' . $mes . ')\b/', $t ) || preg_match( '/\d[\/.-]\d/', $raw ) ) {
			return 'before';
		}
		$t = (string) preg_replace( array(
			'/\b(?:el |del )?mes (?:pasado|anterior)\b/', '/\beste mes\b|\ben lo que va del mes\b/', '/\b(?:el |del )?ano (?:pasado|anterior)\b/', '/\beste ano\b|\ben lo que va del ano\b/',
			'/\b(?:la )?semana pasada\b/', '/\besta semana\b/', '/\bhoy\b/', '/\bayer\b/',
		), array( ' last month ', ' this month ', ' last year ', ' this year ', ' last week ', ' this week ', ' today ', ' yesterday ' ), $t );
		$t = (string) preg_replace( '/\bmes de (?=(?:' . $mes . ')\b)|\bano (?=20\d\d\b)/', '', $t );
		if ( preg_match( '/\b(?:semanas?|dia(?:s)?|mes|meses|anos?|horas?|manana|tarde|noche|lunes|martes|miercoles|jueves|viernes|sabados?|domingos?|primer[oa]?|segund[oa]|tercer[oa]?|verano|invierno|otono|primavera|navidad|fiscal|reciente\w*)\b/', $t ) ) {
			return 'before';   // a part of a period, or a time this reader does not place
		}
		$t = (string) preg_replace( '/\b(' . $mes . ')\b(?: (?:de|del)(?: ano)? (?=20\d\d))?/', ' $1 ', $t );
		$t = strtr( $t, self::MONTHS_ES );
		preg_match_all( '/\b(?:(?:last|this) (?:month|year|week)|today|yesterday|' . implode( '|', array_unique( self::MONTHS_ES ) ) . '|20\d\d)\b/', $t, $m );
		return $m[0] ? 'in ' . implode( ' ', $m[0] ) : '';
	}
}
