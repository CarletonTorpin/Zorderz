<?php
/**
 * Who the door-hanger routes are ranked for: the weights sent to Charts' prospecting verb (`charts.prospect`), what a person
 * may wish for in a sentence ("big lots", "near our customers"), and the words the page says back.
 *
 *   weights   the business's starting mix (zrp_hang_rank_weights), then its row for the product line, then each wish raises its
 *             figure to 1. With a starting mix of the business's own the whole mix is sent, and Charts ranks by it and by
 *             nothing else; with none, only what was wished for is sent, on top of the mix Charts itself starts from.
 *   wishes    a fixed list, read from the sentence by ZRP_Hang_Ask, never by a model. Each names the figures it raises, or
 *             sets to 0 ("near our customers" is not "few customers yet"). Core has the plain words for each; what people
 *             say in the business's own region, and in its trade, is its own list (zrp_hang_wish_words).
 *   later     things a person may ask for that Charts holds no figure for (over 55 and retired, new developments, next to open
 *             land, income and home value). Heard and said back as not ranked yet, never guessed at with another figure.
 *
 * The figures are Charts': FIGURES is their closed list, in Charts' own order. Owners, older homes and the hazard zone are per ZIP
 * code there. What a region's own figures are (its hazard, its past events, its communities) the hub's region pack says; what
 * they are called on this page is the business's to say (zrp_hang_wish_labels). No database and no request here.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Hang_Rank {

	/** Charts' figures, in Charts' own order: it breaks a tie between two equal weights. */
	const FIGURES = array( 'few_customers', 'product_nearby', 'hazard_zone', 'past_event', 'in_community', 'near_coast', 'far_from_coast', 'lot_size', 'single_family', 'owners', 'older_homes', 'not_hung', 'close' );

	/** The order the form shows the wishes in. (wishes() is in reading order.) */
	const SHOW = array( 'owners', 'single_family', 'older_homes', 'lot_size', 'not_hung', 'few_customers', 'near_customers', 'close', 'hazard_zone', 'past_event', 'in_community', 'near_coast', 'far_from_coast' );

	/** The wishes every business's form offers. The others need figures only some regions have; a business adds its own (zrp_hang_wish_keys). */
	const OFFERED = array( 'owners', 'single_family', 'older_homes', 'not_hung', 'few_customers', 'near_customers', 'close' );

	/** How many wishes a plan carries, at most (this only bounds what a request may send). */
	const MAX_WISHES = 12;

	/** The lead-in a wish may carry ("prefer big lots", "with lots of homeowners", "focus on older homes"). */
	const LEAD = '(?:(?:prefer(?:ably|red|ring)?|favou?r(?:ing)?|focus(?:ed|ing)? on|target(?:ing)?|aim(?:ing)? for|go(?:ing)? for|lean(?:ing)? (?:to|towards?)|mostly|mainly|only|with|in|on|among|around|where there are|where there\'s|that have|that has|which have|having|lots of|plenty of|a lot of|more|many|some|good|nice)\s+)*(?:the\s+|some\s+)?';

	/**
	 * Words that may stand in a wish's own thought and say nothing against it ("areas with big lots", "big lots and older
	 * homes"), beside the reader's own filler words: any other word there and the wish is not taken (ZRP_Hang_Ask).
	 */
	const QUIET = 'prefer|preferably|preferred|preferring|favor|favour|favoring|favouring|focus|focused|focusing|target|targeting|aim|aiming|lean|leaning|towards|toward|mostly|mainly|only|first|ideally|if|possible|especially|lots|plenty|many|much|good|nice|very|areas|area|neighborhoods|neighbourhoods|neighborhood|neighbourhood|places|place|spots|spot|streets|street|ones|parts|part|where|there|which|that|having|has|have|with|lot|those|all|any|as|well|plus|either|homes|home|houses|house|properties|property|subdivisions|tracts|blocks|yards|hit|after|target|w/|&';

	/** Words anywhere in a sentence that put a wish off or take it back: then no wish is taken, and the plan waits. */
	const OFF = '\\b(?:next time|another (?:day|time|week|run)|(?:some )?other (?:day|time|week)|a different (?:day|time)|in the future|future (?:run|routes?|walks?)|some ?day|some point|down the road|scratch that|scratch|strike that|cancel that|never ?mind|wait,? no|nope|nah|oops|sorry|correction|i mean)\\b|(?:^|,)\\s*(?:out|no|not that)\\s*(?:,|$)';

	/** What may follow a wish and says nothing more ("big lots only", "older homes first", "homeowners if possible"). */
	const TAIL = '(?:\s+(?:only|mostly|mainly|first|ideally|preferably|preferred|if possible|especially|please)(?![a-z0-9]))?';

	/** Each figure in the planner's own words, as they stand in "Ranked for ... by ..."; one the business has a name for by that. */
	public static function labels() {
		$core = array(
			'few_customers'  => __( 'few customers yet', 'zorderz' ),
			'product_nearby' => __( 'our jobs nearby', 'zorderz' ),
			'hazard_zone'    => __( 'hazard zone', 'zorderz' ),
			'past_event'     => __( 'a past event nearby', 'zorderz' ),
			'in_community'   => __( 'listed communities', 'zorderz' ),
			'near_coast'     => __( 'near the coast', 'zorderz' ),
			'far_from_coast' => __( 'away from the coast', 'zorderz' ),
			'lot_size'       => __( 'big lots', 'zorderz' ),
			'single_family'  => __( 'single-family homes', 'zorderz' ),
			'owners'         => __( 'homeowners', 'zorderz' ),
			'older_homes'    => __( 'older homes', 'zorderz' ),
			'not_hung'       => __( 'not hung lately', 'zorderz' ),
			'close'          => __( 'close by', 'zorderz' ),
		);
		return array_replace( $core, array_map( array( __CLASS__, 'lc_first' ), array_intersect_key( zrp_hang_wish_labels(), $core ) ) );
	}

	/**
	 * The wishes, in the order they are read (a longer phrase before a shorter one that it holds: "not near our customers" before
	 * "near our customers"). key => [ label said back, the words (a pattern, lower case), the figures it sets ].
	 */
	public static function wishes() {
		return self::called( array(
			'few_customers'  => array( __( 'Few customers yet', 'zorderz' ), '(?:(?<!\ba )(?<!\bquite a )few(?:er)?|not many|hardly any|no) customers(?: (?:yet|there|so far|around))?|(?:where|that) we (?:have|got) no customers|(?:where|that) we (?:don\'t|dont|do not) have (?:any |many )?customers|new territory|new ground|untapped(?: areas?| neighbou?rhoods?| territory)?|fresh (?:territory|ground)|(?:not|nowhere) near (?:our |any )?(?:existing |past |current )?(?:customers|clients|jobs)|away from (?:our |any )?(?:existing |past |current )?(?:customers|clients|jobs)' . self::own( 'few_customers' ), array( 'few_customers' => 1.0, 'product_nearby' => 0.0 ) ),
			'near_customers' => array( __( 'Near our customers', 'zorderz' ), '(?:near|by|around|close to|next to|beside) (?:our |some of our )?(?:existing |past |current |happy |old )?(?:customers|clients|jobs|installs)|referrals?|neighbou?rs of (?:our )?(?:customers|clients)|where we(?:\'ve| have) (?:done|installed|had) (?:jobs|work|installs)' . self::own( 'near_customers' ), array( 'product_nearby' => 1.0, 'few_customers' => 0.0 ) ),
			'owners'         => array( __( 'Homeowners', 'zorderz' ), 'home ?owners?|house ?owners?|owner occupied|owners|people who own(?: their)? (?:homes?|houses?)|owned homes|(?:no|not|avoid|skip|fewer|few) renters' . self::own( 'owners' ), array( 'owners' => 1.0 ) ),
			'single_family'  => array( __( 'Single-family homes', 'zorderz' ), 'single family(?: homes?| houses?| residences?| neighbou?rhoods?)?|detached (?:homes|houses)|houses(?:,)? not (?:apartments|condos)|(?:no|not|avoid|skip) (?:the )?(?:apartments|apartment complexes|condos|townhomes|townhouses)' . self::own( 'single_family' ), array( 'single_family' => 1.0 ) ),
			'older_homes'    => array( __( 'Older homes', 'zorderz' ), '(?:older|old|established|original) (?:homes?|houses?|neighbou?rhoods?|subdivisions?|housing)(?: areas?)?|(?:homes |houses )?built before (?:19|20)\d\d|pre (?:19|20)\d\d(?: homes| houses)?' . self::own( 'older_homes' ), array( 'older_homes' => 1.0 ) ),
			'lot_size'       => array( __( 'Big lots', 'zorderz' ), '(?:big|bigger|large|larger|huge|wide) (?:lots|yards|properties|parcels|backyards)|acreage|rural lots' . self::own( 'lot_size' ), array( 'lot_size' => 1.0 ) ),
			'past_event'     => array( __( 'A past event nearby', 'zorderz' ), 'past events?' . self::own( 'past_event' ), array( 'past_event' => 1.0 ) ),
			'in_community'   => array( __( 'Listed communities', 'zorderz' ), 'listed communit(?:y|ies)' . self::own( 'in_community' ), array( 'in_community' => 1.0 ) ),
			'hazard_zone'    => array( __( 'Hazard zone', 'zorderz' ), 'hazard (?:zones?|areas?|risk)' . self::own( 'hazard_zone' ), array( 'hazard_zone' => 1.0, 'past_event' => 0.7 ) ),
			'near_coast'     => array( __( 'Near the coast', 'zorderz' ), '(?:near|along|by|close to) the (?:coast|beach|ocean|sea|shore)' . self::own( 'near_coast' ), array( 'near_coast' => 1.0 ) ),
			'far_from_coast' => array( __( 'Away from the coast', 'zorderz' ), 'inland|(?:away|far) from the (?:coast|beach|ocean|sea|shore)' . self::own( 'far_from_coast' ), array( 'far_from_coast' => 1.0 ) ),
			'not_hung'       => array( __( 'Not hung lately', 'zorderz' ), 'not hung (?:lately|recently|in a while|before|yet)|(?:haven\'t|havent|have not|hasn\'t|hasnt|has not) (?:been )?hung(?: (?:lately|recently|in a while|there|yet))?|never (?:been )?hung|somewhere new|fresh streets|(?:we )?(?:haven\'t|havent|have not) been (?:there )?(?:lately|recently|in a while)' . self::own( 'not_hung' ), array( 'not_hung' => 1.0 ) ),
			'close'          => array( __( 'Close by', 'zorderz' ), 'close by|close to (?:the |our )?(?:home base|shop|home|base|office)|close to home|nearby|short drive|not (?:too )?far(?: away| out)?|(?:less|little|minimal|not much) driving' . self::own( 'close' ), array( 'close' => 1.0 ) ),
		) );
	}

	/**
	 * Asked for, and Charts has no figure to rank by. key => [ label, the words, the wishes it also carries ("older homeowners" is
	 * homeowners too) ]. Read before the wishes, so "older people" is never "older homes" and "new developments" never "new
	 * territory".
	 */
	public static function later() {
		return self::called( array(
			'over_55'   => array( __( 'Over 55 and retired', 'zorderz' ), '(?:older|retired|senior) (?:home ?owners?|owners)|seniors?|senior citizens?|retirees?|retired(?: (?:people|folks|couples|residents|neighbou?rs|households))?|(?:(?:people|folks|homeowners|owners) )?(?:over|above|older than) (?:55|65|fifty five|sixty five)|(?:55|65) ?\+|(?:55|65) (?:plus|and (?:up|over|older))|empty nesters?|elderly(?: (?:people|folks|residents))?|older (?:people|folks|residents|couples|neighbou?rs|households|crowd|demographic)|age (?:55|65)' . self::own( 'over_55' ), array( 'owners' ) ),
			'new_homes' => array( __( 'New homes in a new development', 'zorderz' ), '(?:new|newer|brand new) (?:homes|houses|construction|builds?|developments?|subdivisions?|housing)|newer neighbou?rhoods|new development areas?|recently built(?: homes| houses)?|built (?:after|since) 2000' . self::own( 'new_homes' ), array() ),
			'open_land' => array( __( 'Next to open land or the hills', 'zorderz' ), '(?:next to|near|by|close to|beside|along|bordering|backing (?:onto|on to|up to)|backs? (?:onto|on to|up to)) (?:the |a |an )?(?:mountains|hills|hillsides|foothills|open space|open land|wilderness|valleys?' . self::own( 'open_land' ) . ')|(?:mountain|hillside|open space) adjacent|foothills|hillsides' . self::own( 'open_land' ), array() ),
			'income'    => array( __( 'Income and home value', 'zorderz' ), '(?:high|higher|good|upper|middle|above average) incomes?|affluent(?: areas?| neighbou?rhoods?)?|wealthy(?: areas?| neighbou?rhoods?)?|well off|(?:rich|richer) (?:areas?|neighbou?rhoods?|people|folks)|(?:expensive|pricey|pricier|upscale|high end|higher end|luxury|million dollar) (?:homes|houses|neighbou?rhoods|areas)|(?:high |higher )?(?:home|house|property) values?' . self::own( 'income' ), array() ),
		) );
	}

	/** The rows, each that the business has a name for (zrp_hang_wish_labels) under that name. */
	private static function called( array $rows ) {
		foreach ( array_intersect_key( zrp_hang_wish_labels(), $rows ) as $k => $label ) {
			$rows[ $k ][0] = $label;
		}
		return $rows;
	}

	/** The business's own words for one of them, joined onto its pattern; '' when it has none. */
	private static function own( $key ) {
		$words = zrp_hang_wish_words()[ $key ] ?? array();
		return $words ? '|' . implode( '|', array_map( function ( $w ) { return preg_quote( $w, '/' ); }, $words ) ) : '';
	}

	/** The keys a business may add words to: every wish, and what is asked for that Charts holds no figure for. */
	const WORDED = array( 'few_customers', 'near_customers', 'owners', 'single_family', 'older_homes', 'lot_size', 'hazard_zone', 'past_event', 'in_community', 'near_coast', 'far_from_coast', 'not_hung', 'close', 'over_55', 'new_homes', 'open_land', 'income' );

	/** The wish keys a request may carry: the known ones, in the list's order, each once. */
	public static function clean_wishes( $raw ) {
		$known = self::wishes();
		$want  = array();
		foreach ( array_slice( is_array( $raw ) ? array_values( $raw ) : array(), 0, 40 ) as $k ) {
			if ( is_string( $k ) && isset( $known[ $k ] ) ) {
				$want[ $k ] = true;
			}
		}
		return array_slice( array_values( array_intersect( array_keys( $known ), array_keys( $want ) ) ), 0, self::MAX_WISHES );
	}

	/** A product slug the reader knows, or ''. */
	public static function clean_product( $raw ) {
		$p = is_string( $raw ) ? strtolower( trim( $raw ) ) : '';
		return '' !== $p && isset( ZRP_Hang_Ask::products()[ $p ] ) ? $p : '';
	}

	/** The key Charts knows a product line by, or '' when the business gave none. */
	public static function charts_product( $slug ) {
		$all = ZRP_Hang_Ask::products();
		return isset( $all[ $slug ] ) ? (string) ( $all[ $slug ]['charts'] ?? '' ) : '';
	}

	/** What a line of "What we promote" is for ("Storm lamps from $90"), as a product slug: the product whose words it holds, the longest words first. '' when none does. */
	public static function product_of_text( $text ) {
		$t    = ' ' . trim( (string) preg_replace( '/[^a-z0-9\' ]+/', ' ', mb_strtolower( ZRP_Words::fold( (string) $text ) ) ) ) . ' ';
		$best = array( '', 0 );
		foreach ( ZRP_Hang_Ask::products() as $slug => $row ) {
			foreach ( (array) $row['words'] as $w ) {
				if ( mb_strlen( $w ) > $best[1] && false !== strpos( $t, ' ' . $w . ' ' ) ) {
					$best = array( (string) $slug, mb_strlen( $w ) );
				}
			}
		}
		return $best[0];
	}

	/** Has the business a starting mix of its own? Then the whole mix is sent; else only what was asked for, on top of Charts' own. */
	private static function own_mix( array $tab ) {
		return (bool) array_filter( (array) ( $tab['default'] ?? array() ) );
	}

	/**
	 * The mix for a plan: figure => 0..1. The business's starting mix, its row for the product line, then the wishes. A wish raises
	 * its figures and never lowers one; a figure a wish sets to 0 is set first, so two wishes that pull apart both count. "Near our
	 * customers" needs a product line Charts knows, or it is left out.
	 */
	private static function mix( $product, array $wishes, array $tab ) {
		$w   = array();
		$put = function ( $row ) use ( &$w ) {
			foreach ( is_array( $row ) ? $row : array() as $k => $v ) {
				if ( in_array( $k, self::FIGURES, true ) && is_numeric( $v ) && is_finite( (float) $v ) ) {
					$w[ $k ] = max( 0.0, min( 1.0, round( (float) $v, 3 ) ) );
				}
			}
		};
		$put( $tab['default'] ?? array() );
		$line = self::charts_product( (string) $product );
		if ( '' !== $line ) {
			$put( $tab[ $line ] ?? array() );
		}
		$all  = self::wishes();
		$used = self::usable( $product, $wishes );
		foreach ( $used as $k ) {
			foreach ( $all[ $k ][2] as $fig => $v ) {
				if ( $v <= 0 ) {
					$w[ $fig ] = 0.0;
				}
			}
		}
		foreach ( $used as $k ) {
			foreach ( $all[ $k ][2] as $fig => $v ) {
				if ( $v > 0 ) {
					$w[ $fig ] = max( (float) ( $w[ $fig ] ?? 0 ), min( 1.0, (float) $v ) );
				}
			}
		}
		return $w;
	}

	/** The mix as sent, the figures at 0 left out, most first; between equal weights what was asked for first, then Charts' own order. */
	public static function weights( $product, array $wishes ) {
		return self::most_first( self::mix( $product, $wishes, zrp_hang_rank_weights() ), $product, $wishes );
	}

	private static function most_first( array $w, $product, array $wishes ) {
		$w     = array_filter( $w, function ( $v ) { return $v > 0; } );
		$all   = self::wishes();
		$asked = array();
		foreach ( self::usable( $product, $wishes ) as $k ) {
			foreach ( $all[ $k ][2] as $fig => $v ) {
				if ( $v >= 1 && ! isset( $asked[ $fig ] ) ) {
					$asked[ $fig ] = count( $asked );
				}
			}
		}
		$order = array_flip( self::FIGURES );
		uksort( $w, function ( $a, $b ) use ( $w, $asked, $order ) {
			return $w[ $b ] <=> $w[ $a ] ?: ( $asked[ $a ] ?? 99 ) <=> ( $asked[ $b ] ?? 99 ) ?: $order[ $a ] <=> $order[ $b ];
		} );
		return $w;
	}

	/** The wishes that count for this product: all of them, but "near our customers" only with a line Charts knows (it could not count their jobs). */
	public static function usable( $product, array $wishes ) {
		$line = self::charts_product( (string) $product );
		return array_values( array_filter( self::clean_wishes( $wishes ), function ( $k ) use ( $line ) { return 'near_customers' !== $k || '' !== $line; } ) );
	}

	/**
	 * The recipe's part that says what to rank by: the product line Charts knows (or none), and the mix. With a starting mix of the
	 * business's own it is sent whole, with replace_weights; else only the figures that were asked for (a 0 among them stands). With
	 * nothing to say, no mix is sent and Charts ranks by its own.
	 */
	public static function recipe_part( $product, array $wishes ) {
		$tab = zrp_hang_rank_weights();
		$out = array();
		if ( self::own_mix( $tab ) ) {
			$w = self::weights( $product, $wishes );
			if ( $w ) {
				$out = array( 'ingredients' => $w, 'replace_weights' => true );
			}
		} else {
			$w = self::mix( $product, $wishes, $tab );
			if ( $w ) {
				$out = array( 'ingredients' => $w );
			}
		}
		$line = self::charts_product( (string) $product );
		if ( '' !== $line ) {
			$out['product'] = $line;
		}
		return $out;
	}

	/**
	 * What the page says the routes were ranked for: "Ranked for Storm lamps by homeowners, single-family homes, ... (most first)."
	 * and "Counted most, as asked: big lots."; then what could not be used, each once. $ran: the figures Charts says it ranked by
	 * (figure => weight), which are used when it gave them. What Charts cannot rank by is said once, with the sentence.
	 */
	public static function ranked_words( $product, array $wishes, array $ran = array() ) {
		$all  = ZRP_Hang_Ask::products();
		$plab = isset( $all[ $product ] ) ? (string) $all[ $product ]['label'] : '';
		$line = self::charts_product( (string) $product );
		$ran  = array_filter( array_intersect_key( $ran, array_flip( self::FIGURES ) ), 'is_numeric' );
		if ( ! $ran && self::own_mix( zrp_hang_rank_weights() ) ) {
			$ran = self::weights( $product, $wishes );
		}
		$by     = array();
		$labels = self::labels();
		foreach ( self::most_first( array_map( 'floatval', $ran ), $product, $wishes ) as $k => $v ) {
			if ( 'product_nearby' !== $k || '' !== $line ) {   // Charts leaves it out without a product line, and says so in its own note
				$by[] = $labels[ $k ];
			}
		}
		$for   = '' !== $plab ? $plab : __( 'any product', 'zorderz' );
		$lines = array( $by
			/* translators: 1: a product, or "any product"; 2: what it was ranked by, "homeowners, big lots, and older homes" */
			? sprintf( __( 'Ranked for %1$s by %2$s (most first).', 'zorderz' ), $for, self::listed( $by ) )
			/* translators: %s: a product, or "any product" */
			: sprintf( __( 'Ranked for %s by Charts’ usual mix.', 'zorderz' ), $for ) );
		$known = self::wishes();
		$wl    = array();
		foreach ( self::usable( $product, $wishes ) as $k ) {
			$wl[] = self::lc_first( $known[ $k ][0] );
		}
		if ( $wl ) {
			/* translators: %s: what somebody asked for, "big lots and older homes" */
			$lines[] = sprintf( __( 'Counted most, as asked: %s.', 'zorderz' ), self::listed( $wl ) );
		}
		if ( '' !== $plab && '' === $line ) {
			/* translators: %s: a product */
			$lines[] = sprintf( __( 'Charts has no %s line yet, so the usual mix is used.', 'zorderz' ), $plab );
		}
		if ( '' === $line && in_array( 'near_customers', $wishes, true ) ) {
			$charted = self::charted_labels();
			$lines[] = $charted
				/* translators: %s: the products there are, "Mailboxes or Storm lamps" */
				? sprintf( __( '“Near our customers” needs what you are selling (%s), so it is not counted.', 'zorderz' ), self::listed( $charted, 'or' ) )
				: __( '“Near our customers” needs a product line that Charts knows, so it is not counted.', 'zorderz' );
		}
		return $lines;
	}

	/** "Not ranked yet: over 55 and retired; income and home value. Charts has no figure for these." (the labels hold "and" themselves, so a semicolon parts them) */
	public static function not_yet( array $labels ) {
		$labels = array_values( array_unique( array_map( array( __CLASS__, 'lc_first' ), array_filter( array_map( 'strval', $labels ), 'strlen' ) ) ) );
		/* translators: %s: what was asked for, "over 55 and retired; income and home value" */
		return sprintf( _n( 'Not ranked yet: %s. Charts has no figure for it.', 'Not ranked yet: %s. Charts has no figure for these.', count( $labels ), 'zorderz' ), implode( '; ', $labels ) );
	}

	/** The products Charts has a line for, by their labels. */
	public static function charted_labels() {
		$out = array();
		foreach ( ZRP_Hang_Ask::products() as $row ) {
			if ( '' !== (string) ( $row['charts'] ?? '' ) ) {
				$out[] = (string) $row['label'];
			}
		}
		return $out;
	}

	/** For the plan's form: the products, and the wishes this business is offered, with their labels, in the order they are shown. */
	public static function boot() {
		$p = array();
		foreach ( ZRP_Hang_Ask::products() as $slug => $row ) {
			$p[] = array( 'slug' => (string) $slug, 'label' => (string) $row['label'], 'charts' => '' !== (string) ( $row['charts'] ?? '' ) );
		}
		$offer = array_merge( self::OFFERED, zrp_hang_wish_keys() );
		if ( ! self::charted_labels() ) {
			$offer = array_diff( $offer, array( 'near_customers' ) );   // with no line that Charts knows it could never count
		}
		$w   = array();
		$all = self::wishes();
		foreach ( self::SHOW as $k ) {
			if ( in_array( $k, $offer, true ) ) {
				$w[] = array( 'key' => $k, 'label' => $all[ $k ][0] );
			}
		}
		return array( 'products' => $p, 'wishes' => $w );
	}

	/** "Big lots" is "big lots" inside a sentence; a word in capitals stays as it is. */
	public static function lc_first( $s ) {
		$s = (string) $s;
		return preg_match( '/^\p{Lu}\p{Ll}/u', $s ) ? mb_strtolower( mb_substr( $s, 0, 1 ) ) . mb_substr( $s, 1 ) : $s;
	}

	/** "a, b, and c", or with "or". */
	public static function listed( array $xs, $and = 'and' ) {
		$xs  = array_values( $xs );
		$n   = count( $xs );
		$and = 'or' === $and ? __( 'or', 'zorderz' ) : __( 'and', 'zorderz' );
		if ( $n <= 1 ) {
			return $n ? (string) $xs[0] : '';
		}
		if ( 2 === $n ) {
			return $xs[0] . ' ' . $and . ' ' . $xs[1];
		}
		return implode( ', ', array_slice( $xs, 0, -1 ) ) . ', ' . $and . ' ' . $xs[ $n - 1 ];
	}
}
