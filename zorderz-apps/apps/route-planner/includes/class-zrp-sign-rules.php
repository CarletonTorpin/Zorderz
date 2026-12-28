<?php
/**
 * ZRP_Sign_Rules -- where a yard sign may stand, town by town.
 *
 * ZRP_Rules asks what a town's own rules say about a sign trailer on a street. A yard sign is another part of those rules, so
 * this is a second question about the same places, read, kept, retried, confirmed and corrected by the same machinery: this
 * class extends ZRP_Rules, whose every call is late bound, and has its own table, hooks and switches. Both switches are off
 * until an administrator turns them on: `sign_read_rules` lets the Ai read at all, `sign_read_ahead` reads every place on
 * the list ahead of time. Without them a person may still write a place's rules.
 *
 * TWO ANSWERS, each with its section, official page and quote, its longest stay in days and its largest size:
 *   corner  a small business sign in the public right-of-way (a corner, a verge, a median)
 *   home    the same sign on private residential ground, with the owner's OK (a customer's home)
 *
 * WHAT IS OFFERED. A corner only where the rules allow such a sign or no rule against one was found, with no permit needed
 * (the app has none to show) and nothing in dispute. A home unless the place's rules say no: its owner decides. Days and sizes
 * only ever make it stricter: the business's own days hold when a place allows more, and a limit given with no source is
 * kept, and said as such. Nothing here is legal advice, and no words say that something is legal.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! class_exists( 'ZRP_Rules' ) && is_readable( __DIR__ . '/class-zrp-rules.php' ) ) {
	require_once __DIR__ . '/class-zrp-rules.php';
}
if ( ! class_exists( 'ZRP_Rules' ) ) {
	return;   // no reader of places' rules on this site: the finder says so and offers no corner
}

class ZRP_Sign_Rules extends ZRP_Rules {

	const HOOK          = 'zrp_sign_read_rules';
	const AHEAD_HOOK    = 'zrp_sign_rules_ahead';
	const AHEAD_LOG     = 'zrp_sign_rules_ahead_log';
	const READ_SETTING  = 'sign_read_rules';
	const AHEAD_SETTING = 'sign_read_ahead';
	const AGAIN_KEY     = 'zrp_sign_reread_';
	const MAX_DAYS      = 365;
	const MAX_SQ_FT     = 200;
	const ANSWERS       = array( 'corner', 'home' );
	const TEXT_MAX      = 24000;   // the checks of its wording read as much of a reading as its second call is given

	/** Words that place a sign in the public right-of-way. Not "corner" alone: a corner lot is private ground. */
	const ROW_WORDS = '/\b(?:right[- ]of[- ]way|rights[- ]of[- ]way|parkways?|medians?|sidewalks?|footpaths?|(?:road|street|grass)\s+verges?|road\s+reserves?|(?:street|public) corners?|public (?:streets?|roads?|highways?))\b/i';

	/** Words that put a sign on private ground. A yard sign is a kind of sign, not a place; a residential street is still public. */
	const PRIVATE_WORDS = '/\b(?:private|residences?)\b|\bresidential\s+(?:propert(?:y|ies)|lots?|yards?|parcels?|premises)\b|\blots?\b(?!\s+of\b)|(?<!public )\bpropert(?:y|ies)\b|\byards?\b(?!\s+signs?\b)/i';

	public static function t() { global $wpdb; return $wpdb->prefix . 'zrp_sign_rules'; }

	/* ------------------------------------------------------------------ setting up */

	public static function boot() {
		parent::boot();
		add_action( 'zrp_rest_routes', array( static::class, 'routes' ) );
		add_filter( 'zrp_default_settings', array( static::class, 'default_settings' ) );
		add_filter( 'zrp_clean_settings', array( static::class, 'clean_settings' ) );
	}

	/** The two switches. Off: the Ai reads nothing until an administrator says so. */
	public static function default_settings( $d ) { return array_merge( is_array( $d ) ? $d : array(), array( self::READ_SETTING => 0, self::AHEAD_SETTING => 0 ) ); }

	public static function clean_settings( $s ) {
		$s = is_array( $s ) ? $s : array();
		foreach ( array( self::READ_SETTING, self::AHEAD_SETTING ) as $k ) {
			$s[ $k ] = empty( $s[ $k ] ) ? 0 : 1;
		}
		return $s;
	}

	/* ------------------------------------------------------------------ the reading */

	/** The question for the web: the place's name and the kinds of rule looked for, and nothing about the business. */
	public static function question( $jur ) {
		return ( static::jurisdictions()[ $jur ]['search'] ?? $jur ) . ': what does ' . static::code_words( $jur ) . ' say about a small temporary commercial sign (a business\'s yard sign on a wire stake, a few square feet at most, advertising its services) '
			. '(a) placed in the public right-of-way: a verge or parkway, a median, a sidewalk or a street corner; and (b) placed on private residential property with the owner\'s permission?' . "\n"
			. 'Look for, by name: (1) whether temporary, portable or "A-frame" signs may stand in the public right-of-way at all, and whether only open-house real-estate or political signs may, or only on some days; '
			. '(2) any permit needed for such a sign; '
			. '(3) the longest a temporary sign may stay up, in days; '
			. '(4) the largest size allowed for one such sign, in the right-of-way and on private residential property; '
			. '(5) whether an off-site or commercial temporary sign on private residential property is allowed with the owner\'s consent; '
			. "(6) whether signs in the right-of-way are removed or fined.\n"
			. 'For each, give the section number, a link to the official page it is on, and quote under 15 words of it. '
			. 'If there is no such rule, say "none found" and list the chapters you searched (signs, streets and sidewalks, zoning). Say if any of these were amended in the last year. Use the official text itself, not news or blogs.'
			. static::region_words();
	}

	/** The second call's fixed shape: every field required, no extras. */
	public static function shape() {
		$item = function ( array $props ) {
			$p = $props + array(
				'verdict'  => array( 'type' => 'string', 'enum' => static::VERDICTS ),
				'days'     => array( 'type' => 'integer' ),
				'sq_ft'    => array( 'type' => 'number' ),
				'section'  => array( 'type' => 'string' ),
				'source'   => array( 'type' => 'integer' ),
				'quote'    => array( 'type' => 'string' ),
				'conflict' => array( 'type' => 'boolean' ),
			);
			return array( 'type' => 'object', 'properties' => $p, 'required' => array_keys( $p ), 'additionalProperties' => false );
		};
		$root = array(
			'corner'   => $item( array( 'says' => array( 'type' => 'string' ), 'permit' => array( 'type' => 'boolean' ) ) ),
			'home'     => $item( array() ),
			'searched' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
			'amended'  => array( 'type' => 'boolean' ),
		);
		return array( 'type' => 'object', 'properties' => $root, 'required' => array_keys( $root ), 'additionalProperties' => false );
	}

	public static function extract_system() {
		return 'You turn a reading of one town\'s rules into a fixed table. Use ONLY the reading given: never add a rule, a section or a source it does not contain. '
			. 'Sources are numbered; "source" is that number, or 0 when the reading gives none for that answer. "section" is the section exactly as the reading writes it ("" when it gives none). '
			. '"quote" is under 15 words of the rule as the reading quotes it ("" when none). '
			. 'corner.verdict, for a small temporary commercial sign in the public right-of-way (a verge, a median, a sidewalk, a street corner): "not_allowed" when the rules ban such signs there, or allow only open-house real-estate, political or government signs there; '
			. '"allowed" when the rules let a small temporary commercial sign stand there (perhaps with limits on days or size, or with a permit); '
			. '"no_ban_found" when the reading says it searched the sign, street and zoning chapters and found no rule on this; "unclear" otherwise. '
			. 'corner.permit: true when the rules require a permit, a licence or an encroachment permit for such a sign in the right-of-way. corner.says: one plain sentence. '
			. 'home.verdict, for the same sign on private residential property with the owner\'s consent: "not_allowed" when the rules ban an off-site or commercial temporary sign there (allowing only on-site, real-estate or political signs), '
			. '"allowed" when the rules let one stand there (perhaps with limits), "no_ban_found" as above, "unclear" otherwise. '
			. 'days: the longest such a sign may stay up there, in days (0 when none stated). '
			. 'sq_ft: the largest area allowed for one such sign there, in square feet (24 by 12 inches is 2; one square metre is 10.8; 0 when none stated). '
			. 'conflict: true when two of the reading\'s sources disagree on that answer. '
			. 'searched: the chapters or titles the reading says it searched. amended: true when the reading says one of these rules changed in the last year.';
	}

	/* ------------------------------------------------------------------ the check */

	/**
	 * A reading checked, here and never by a model: an answer keeps its section only when the reading's own text has it, its
	 * page only when the search returned it and it is official, its quote only when the text has it. Then:
	 *   - "allowed" without both, or with two pages that disagree, is Unclear;
	 *   - "not allowed" without both is Unclear at a corner (not offered either way) and kept for a home, where it is the
	 *     stricter answer;
	 *   - "no rule found" needs two chapters searched, an official page, and one sentence saying nothing was found about THIS
	 *     (signs in the right-of-way, or on private ground): says_none_about();
	 *   - days and sizes are kept with or without a source: they only ever make it stricter;
	 *   - a permit counts when the text names one for such signs, even if the table missed it: says_permit().
	 */
	public static function check( array $j, $text, array $cites, $jur = '' ) {
		list( $searched, $looked ) = static::looked( $j, $cites, $jur );
		$same   = array();   // a section's base number => the page of an answer that is sourced: a subsection is on the same page
		$corner = static::answer( 'corner', $j, $text, $cites, $jur, $looked, $same );
		$home   = static::answer( 'home', $j, $text, $cites, $jur, $looked, $same );
		$corner['says']   = mb_substr( sanitize_text_field( is_scalar( $j['corner']['says'] ?? '' ) ? (string) ( $j['corner']['says'] ?? '' ) : '' ), 0, 300 );
		$corner['permit'] = ! empty( $j['corner']['permit'] );
		if ( ! $corner['permit'] && static::says_permit( $text ) ) {
			$corner['permit']     = true;
			$corner['permit_why'] = __( 'The reading names a permit for such signs.', 'zorderz' );
		}
		return array( 'corner' => $corner, 'home' => $home, 'searched' => $searched, 'amended' => ! empty( $j['amended'] ), 'sources' => $cites, 'read_by' => 'Ai', 'at' => static::now() );
	}

	/** One of the two answers of a reading, checked. */
	protected static function answer( $k, array $j, $text, array $cites, $jur, $looked, array &$same ) {
		$a    = is_array( $j[ $k ] ?? null ) ? $j[ $k ] : array();
		$n    = isset( $a['source'] ) && is_numeric( $a['source'] ) ? (int) $a['source'] : 0;
		$page = $n >= 1 && $n <= count( $cites ) ? $cites[ $n - 1 ] : array( 'url' => '', 'title' => '' );
		$sec  = static::section_in( $a['section'] ?? '', $text );
		$base = static::base_of( $sec );
		if ( '' === $page['url'] && '' !== $sec && isset( $same[ $base ] ) ) {
			$page = $same[ $base ];
		}
		$off = '' !== $page['url'] && static::official( $page['url'], $jur );
		$out = array( 'section' => $sec, 'url' => $off ? $page['url'] : '', 'title' => $off ? $page['title'] : '', 'quote' => '', 'why' => '', 'sourced' => '' !== $sec && $off );
		if ( $out['sourced'] ) {
			$same[ $base ] = $page;
			$out['quote']  = static::quote( $a['quote'] ?? '', $text );
		} elseif ( '' !== $page['url'] && ! $off ) {
			$out['why'] = __( 'Its page is not an official one.', 'zorderz' );
		}
		$apart = ! empty( $a['conflict'] );
		$v     = in_array( $a['verdict'] ?? '', static::VERDICTS, true ) ? (string) $a['verdict'] : 'unclear';
		$home  = 'home' === $k;
		$lacks = static::lacks( $sec, $out['url'] );
		if ( 'unclear' !== $v && $apart ) {
			$keep       = 'not_allowed' === $v && $home;
			$out['why'] = __( 'Two of the reading\'s pages disagree.', 'zorderz' ) . ( $keep ? ' ' . __( 'Applied, as the stricter rule.', 'zorderz' ) : '' );
			$v          = $keep ? $v : 'unclear';
		} elseif ( 'allowed' === $v && ! $out['sourced'] ) {
			/* translators: %s: what the answer lacks ("without a section or a link to an official page") */
			$out['why'] = '' !== $out['why'] ? $out['why'] : sprintf( __( 'The reading said allowed, %s.', 'zorderz' ), $lacks );
			$v          = 'unclear';
		} elseif ( 'not_allowed' === $v && ! $out['sourced'] ) {
			/* translators: %s: what the answer lacks ("without a section or a link to an official page") */
			$out['why'] = $home ? sprintf( __( 'Given %s.', 'zorderz' ), $lacks ) . ' ' . __( 'Applied, as the stricter rule.', 'zorderz' ) : sprintf( __( 'The reading said not allowed, %s.', 'zorderz' ), $lacks );
			$v          = $home ? $v : 'unclear';
		} elseif ( 'no_ban_found' === $v && ! ( $looked && static::says_none_about( $text, $k ) ) ) {
			$out['why'] = ! $looked ? __( 'The reading said it found no rule, but not which chapters of the official rules it searched.', 'zorderz' )
				: ( $home ? __( 'The reading said it found no rule, but never about signs on private property.', 'zorderz' ) : __( 'The reading said it found no rule, but never about signs in the right-of-way.', 'zorderz' ) );
			$v          = 'unclear';
		}
		$d = isset( $a['days'] ) && is_numeric( $a['days'] ) ? (int) $a['days'] : 0;
		$f = isset( $a['sq_ft'] ) && is_numeric( $a['sq_ft'] ) ? round( (float) $a['sq_ft'], 1 ) : 0.0;
		return $out + array(
			'verdict'        => $v,
			'days'           => $d > 0 && $d <= static::MAX_DAYS ? $d : 0,
			'sq_ft'          => $f > 0 && $f <= static::MAX_SQ_FT ? $f : 0.0,
			'limits_sourced' => $out['sourced'] && ! $apart,
		);
	}

	/**
	 * Does one sentence of the reading say it found no rule AND name what this answer is about: a sign in the right-of-way, or
	 * on private ground? One about fines or removal says nothing about whether a sign may stand. For a corner, some part of the
	 * sentence must name the right-of-way and no private ground: "none on corner lots of private property" opens nothing.
	 */
	public static function says_none_about( $text, $k ) {
		foreach ( preg_split( '/(?<=[.!?;])\s+|\n+/', mb_substr( (string) $text, 0, static::TEXT_MAX ) ) as $sentence ) {
			if ( ! preg_match( '/\bsigns?\b/i', $sentence ) || preg_match( '/\b(?:fines?|fined|penalt(?:y|ies)|removed|removal|impound\w*|enforce\w*|citations?)\b/i', $sentence ) ) {
				continue;
			}
			if ( ( 'home' === $k ? preg_match( static::PRIVATE_WORDS, $sentence ) : static::row_part( $sentence ) ) && static::says_none( $sentence ) ) {
				return true;
			}
		}
		return false;
	}

	/** Does one part of a sentence (split at "or", "and" and commas) name the right-of-way and no private ground? */
	protected static function row_part( $sentence ) {
		foreach ( preg_split( '/\s+(?:or|and)\s+|[,;:]/i', (string) $sentence ) as $part ) {
			if ( preg_match( static::ROW_WORDS, $part ) && ! preg_match( static::PRIVATE_WORDS, $part ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Does the reading say a sign in the right-of-way needs a permit? Each sentence is cut into clauses, each judged by itself:
	 *   - it must be about the right-of-way: named in it; or, when it names no sign of its own ("such signs" are the clause
	 *     before's), in the clause before ("in the parkway for 3 days, after which a permit is required"); or in a leading "In
	 *     the parkway," before a clause that names the sign. An encroachment permit is about it wherever it is named;
	 *   - one that names private ground is passed over, unless it names an encroachment permit;
	 *   - a ban "without a permit", "unless ... permit", "only with ... permit" needs one; a clause that says none is needed does
	 *     not count; one that says a permit is required, must be obtained or was obtained does.
	 * Stricter only when it says yes: a corner it marks is not offered until a person corrects it.
	 */
	public static function says_permit( $text ) {
		$one  = '(?:permits?|licen[cs]es?)';
		$p    = '(?:an?\s+)?(?:\w+\s+){0,2}' . $one . '\b';
		$must = '/(?:\bno\s+(?:\w+\s+)?signs?\b|\b(?:may|shall|must|can)\s+not\b|\bcannot\b|\bprohibited\b|\bnot\s+(?:be\s+)?(?:allowed|permitted)\b).*\bwithout\s+' . $p
			. '|\bunless\s+(?:an?\s+)?(?:\w+\s+){0,3}' . $one . '\b|\b(?:only|except)\s+(?:by|under|with)\s+' . $p . '/i';
		$need = '/\bencroachment ' . $one . '\b|\b' . $one . '\s+(?:is|are)\s+(?:required|needed)\b|\brequires?\s+' . $p . '|\bneeds?\s+an?\s+(?:\w+\s+){0,2}' . $one . '\b'
			. '|\bwith\s+an?\s+(?:\w+\s+){0,2}' . $one . '\b|\bsubject\s+to\s+' . $p . '|\b(?:must|shall)\s+(?:first\s+)?(?:obtain|get|secure|apply\s+for)\s+' . $p
			. '|\b(?:if|once|when|after)\s+' . $p . '\s*(?:is|are|has\s+been|have\s+been)\s+(?:obtained|issued|granted)\b/i';
		$not  = '/\b(?:no|without(?: an?)?)\s+(?:\w+\s+){0,2}' . $one . '\b|\b' . $one . '\s+(?:is|are)\s+not\s+(?:required|needed)|\b(?:does|do)\s+not\s+(?:require|need)\b|\bexempt\b/i';
		foreach ( preg_split( '/(?<=[.!?])\s+|\n+/', mb_substr( (string) $text, 0, static::TEXT_MAX ) ) as $sentence ) {
			$before = false;   // the clause before was about the right-of-way
			$lead   = false;   // the clause before was a bare "In the parkway," with no sign of its own
			foreach ( preg_split( '/[,;:]|\b(?:but|after which|after that|however|whereas|while)\b/i', $sentence ) as $clause ) {
				$sign   = preg_match( '/\bsigns?\b/i', $clause ) && ! preg_match( '/\b(?:such|these|those|said)\s+(?:\w+\s+)?signs?\b/i', $clause );
				$row    = (bool) preg_match( static::ROW_WORDS, $clause );
				$here   = $row || ( $sign ? $lead : $before );
				$lead   = ! $sign && $row;
				$before = $here;
				$enc    = (bool) preg_match( '/\bencroachment ' . $one . '\b/i', $clause );
				if ( ! $enc && ( ! $here || preg_match( static::PRIVATE_WORDS, $clause ) ) ) {
					continue;
				}
				if ( preg_match( $must, $clause ) || ( ! preg_match( $not, $clause ) && preg_match( $need, $clause ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** What a reading or a person says, for comparing: the parts the finder obeys. */
	public static function gist( array $v ) {
		$out = array( 'permit' => ! empty( $v['corner']['permit'] ) );
		foreach ( static::ANSWERS as $k ) {
			$out[ $k ]            = (string) ( $v[ $k ]['verdict'] ?? 'unclear' );
			$out[ $k . '_days' ]  = (int) ( $v[ $k ]['days'] ?? 0 );
			$out[ $k . '_sq_ft' ] = (float) ( $v[ $k ]['sq_ft'] ?? 0 );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ a person's word */

	/**
	 * Confirm the reading as it stands ($values null), or correct it ($values: corner, permit, corner_days, corner_sq_ft, home,
	 * home_days, home_sq_ft, section, url, note). The admin tier. A correction changes only what was changed: an answer left as
	 * it was keeps its own section, link and quote.
	 *
	 * @return true|WP_Error
	 */
	public static function set_person( $jur, $uid, $values = null ) {
		$r = static::row_for_person( strtoupper( (string) $jur ), $uid );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$ai = static::json( $r['ai'] );
		if ( null === $values ) {
			return $ai ? static::keep_person( $r, $ai, $uid, 'confirmed' ) : new WP_Error( 'nothing', __( 'There is no reading to confirm yet.', 'zorderz' ) );
		}
		$cur = static::json( $r['person'] ) ?: ( $ai ?: array() );
		$p   = $cur;
		list( $sec, $url, $note ) = static::typed( $values );
		$num = function ( $k, $was, $max ) use ( $values ) {
			$v = $values[ $k ] ?? '';
			return is_numeric( $v ) ? max( 0, min( $max, round( (float) $v, 1 ) ) ) : (float) $was;   // left empty: as it was
		};
		foreach ( static::ANSWERS as $k ) {
			$old = is_array( $cur[ $k ] ?? null ) ? $cur[ $k ] : array();
			$new = array(
				'verdict' => in_array( $values[ $k ] ?? '', static::VERDICTS, true ) ? (string) $values[ $k ] : (string) ( $old['verdict'] ?? 'unclear' ),
				'days'    => (int) $num( $k . '_days', $old['days'] ?? 0, static::MAX_DAYS ),
				'sq_ft'   => (float) $num( $k . '_sq_ft', $old['sq_ft'] ?? 0, static::MAX_SQ_FT ),
			) + ( 'corner' === $k ? array( 'permit' => array_key_exists( 'permit', $values ) ? ! empty( $values['permit'] ) : ! empty( $old['permit'] ) ) : array() );
			$was = array( 'verdict' => (string) ( $old['verdict'] ?? '' ), 'days' => (int) ( $old['days'] ?? 0 ), 'sq_ft' => (float) ( $old['sq_ft'] ?? 0 ) ) + ( 'corner' === $k ? array( 'permit' => ! empty( $old['permit'] ) ) : array() );
			if ( $new !== $was ) {
				$p[ $k ] = $new + array( 'says' => (string) ( $old['says'] ?? '' ), 'section' => $sec, 'url' => $url, 'title' => '', 'quote' => '', 'sourced' => true, 'limits_sourced' => true,
					'why' => '' === $sec && '' === $url ? __( 'Set by a person, with no section given.', 'zorderz' ) : '' );
			}
		}
		if ( '' !== $note ) {
			$p['corner']['says'] = $note;
		}
		return static::keep_person( $r, $p, $uid, 'corrected' );
	}

	/* ------------------------------------------------------------------ what the finder obeys */

	/**
	 * A place's sign rule as the app applies it and a card says it. corner_ok: a public corner there may be offered. home_ok: a
	 * customer's home there may be. days: the business's own, or the place's when fewer. wait: a reading is queued or under way.
	 */
	public static function effective( $jur ) {
		$jur  = strtoupper( (string) $jur );
		$name = static::name_of( $jur );
		$out  = array( 'jur' => $jur, 'name' => $name, 'status' => 'not_read', 'corner' => 'not_read', 'home' => 'not_read', 'corner_ok' => false, 'home_ok' => true, 'wait' => false, 'permit' => false,
			'corner_days' => ZRP_Mkt::sign_days( false ), 'home_days' => ZRP_Mkt::sign_days( true ), 'corner_days_stated' => false, 'home_days_stated' => false,
			'corner_sq_ft' => 0.0, 'home_sq_ft' => 0.0, 'corner_unsourced' => false, 'home_unsourced' => false,
			'section' => '', 'url' => '', 'quote' => '', 'why' => '', 'home_section' => '', 'home_url' => '', 'home_why' => '',
			'by' => '', 'on' => '', 'line' => '', 'home_line' => '', 'conflict' => false, 'person' => null, 'ai' => null, 'error' => '' );
		if ( ! isset( static::jurisdictions()[ $jur ] ) ) {
			/* translators: %s: a place's code on the road map */
			$out['line']      = '' === $jur ? __( 'The road map does not say whose rules hold on this side of the street.', 'zorderz' ) : sprintf( __( 'No place is named for %s yet, so its rules are not known.', 'zorderz' ), $jur );
			$out['home_line'] = $out['line'];
			$out['home_ok']   = false;
			$out['why']       = 'unknown';
			return $out;
		}
		$r = static::row( $jur );
		if ( $r ) {
			$under           = in_array( $r['status'], array( 'queued', 'reading' ), true );
			$out['wait']     = $under && static::may_read();
			$out['status']   = $under && ! $out['wait'] ? 'not_read' : (string) $r['status'];   // nothing reads it while reading is off
			$out['error']    = (string) $r['error'];
			$out['ai']       = static::json( $r['ai'] );
			$out['person']   = static::json( $r['person'] );
			$out['conflict'] = ! empty( $r['conflict'] );
		}
		$use = $out['person'] ?: $out['ai'];
		if ( $use ) {
			$out                           = static::applied( $out, $use );
			list( $out['by'], $out['on'] ) = static::whose( $r, $out['person'] );
			$out['line']                   = static::line( $out );
		} elseif ( $out['wait'] ) {
			/* translators: %s: a place */
			$out['line'] = sprintf( __( 'Reading the sign rules of %s…', 'zorderz' ), $name );
		} elseif ( 'failed' === $out['status'] ) {
			/* translators: 1: a place, 2: why */
			$out['line'] = trim( sprintf( __( '%1$s: its sign rules could not be read. %2$s', 'zorderz' ), $name, $out['error'] ) );
		} else {
			/* translators: %s: a place */
			$out['line'] = sprintf( __( '%s: sign rules not read yet.', 'zorderz' ), $name );
		}
		$out['home_line'] = static::home_line( $out );
		return $out;
	}

	/** effective(), from the word that counts: a person's, else the reading's. */
	private static function applied( array $out, array $use ) {
		foreach ( static::ANSWERS as $k ) {
			$a = is_array( $use[ $k ] ?? null ) ? $use[ $k ] : array();
			$d = (int) ( $a['days'] ?? 0 );
			$out[ $k ]                 = $out['conflict'] ? 'unclear' : (string) ( $a['verdict'] ?? 'unclear' );
			$out[ $k . '_sq_ft' ]      = max( 0.0, (float) ( $a['sq_ft'] ?? 0 ) );
			$out[ $k . '_unsourced' ]  = ( $d > 0 || $out[ $k . '_sq_ft' ] > 0 ) && isset( $a['limits_sourced'] ) && empty( $a['limits_sourced'] );
			if ( $d > 0 ) {
				$out[ $k . '_days' ]        = min( $out[ $k . '_days' ], $d );   // the place's days when fewer, never more than the business's own
				$out[ $k . '_days_stated' ] = true;
			}
			foreach ( array( 'section', 'url', 'why' ) as $f ) {
				$out[ 'home' === $k ? 'home_' . $f : $f ] = (string) ( $a[ $f ] ?? '' );
			}
		}
		$out['quote']     = (string) ( $use['corner']['quote'] ?? '' );
		$out['permit']    = ! empty( $use['corner']['permit'] );
		$out['corner_ok'] = ! $out['permit'] && in_array( $out['corner'], array( 'allowed', 'no_ban_found' ), true );
		// a home is offered unless a word on file says no: either of the two, when a person and a later reading disagree
		$words          = $out['conflict'] ? array( $out['person'], $out['ai'] ) : array( $use );
		$out['home_ok'] = ! in_array( 'not_allowed', array_map( function ( $w ) { return (string) ( $w['home']['verdict'] ?? '' ); }, $words ), true );
		return $out;
	}

	/* ------------------------------------------------------------------ in words */

	/** An area in the units the business uses: "3 sq ft", "0.28 m²". */
	public static function area_words( $sq_ft ) {
		$metric = ZRP_Signs::metric();
		$v      = round( (float) $sq_ft * ( $metric ? 0.09290304 : 1 ), $metric ? 2 : 1 );
		$places = abs( $v - round( $v ) ) < 0.000001 ? 0 : ( $metric ? 2 : 1 );
		$n      = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'number' ) ? ZDZ_Business_Profile::number( $v, $places ) : number_format( $v, $places );
		/* translators: %s: a number */
		return sprintf( $metric ? __( '%s m²', 'zorderz' ) : __( '%s sq ft', 'zorderz' ), $n );
	}

	/** "up to 28 days, up to 4 sq ft": an answer's limits, a size with no source said as such. */
	private static function limits_words( array $e, $k ) {
		$d = (int) $e[ $k . '_days' ];
		/* translators: %d: how many days */
		$w = array( sprintf( _n( 'up to %d day', 'up to %d days', $d, 'zorderz' ), $d ) );
		if ( $e[ $k . '_sq_ft' ] > 0 ) {
			/* translators: %s: an area */
			$w[] = sprintf( $e[ $k . '_unsourced' ] ? __( 'up to %s (no section given)', 'zorderz' ) : __( 'up to %s', 'zorderz' ), static::area_words( $e[ $k . '_sq_ft' ] ) );
		}
		return implode( ', ', $w );
	}

	private static function because( $why ) { return '' !== (string) $why ? ' (' . rtrim( (string) $why, '.' ) . ')' : ''; }

	/** The corner line: what the place's rules say, who read them, when, and the section. Never that anything is legal. */
	public static function line( array $e ) {
		$n = (string) $e['name'];
		if ( ! empty( $e['conflict'] ) ) {
			/* translators: %s: a place */
			return sprintf( __( '%s: a person\'s word and a later reading of its sign rules disagree. An administrator settles it (Zorderz → Route Planner).', 'zorderz' ), $n );
		}
		$who = implode( ', ', array_filter( array( (string) $e['by'], (string) $e['on'] ), 'strlen' ) );
		$src = implode( '', array_map( function ( $x ) { return ' · ' . $x; }, array_filter( array( $who, (string) $e['section'] ), 'strlen' ) ) );
		if ( ! empty( $e['permit'] ) && in_array( $e['corner'], array( 'allowed', 'no_ban_found' ), true ) ) {
			/* translators: %s: a place */
			return sprintf( __( '%s: a sign on a public corner needs a permit', 'zorderz' ), $n ) . $src;
		}
		switch ( $e['corner'] ) {
			case 'allowed':
				/* translators: 1: a place, 2: "up to 14 days, up to 4 sq ft" */
				return sprintf( __( '%1$s: its rules let a small sign stand on a public corner, %2$s', 'zorderz' ), $n, static::limits_words( $e, 'corner' ) ) . $src;
			case 'no_ban_found':
				/* translators: 1: a place, 2: "up to 28 days" */
				return sprintf( __( '%1$s: no rule found against a sign on a public corner, %2$s', 'zorderz' ), $n, static::limits_words( $e, 'corner' ) ) . $src;
			case 'not_allowed':
				/* translators: %s: a place */
				return sprintf( __( '%s: its rules let no such sign stand on a public corner', 'zorderz' ), $n ) . $src;
			default:
				/* translators: %s: a place */
				return sprintf( __( '%s: its rules are not clear on signs on public corners', 'zorderz' ), $n ) . static::because( $e['why'] ) . $src;
		}
	}

	/** The home line: the same sign on private ground, with the owner's OK. */
	public static function home_line( array $e ) {
		$lim = static::limits_words( $e, 'home' );
		switch ( $e['home'] ) {
			case 'allowed':
				/* translators: %s: "up to 14 days" */
				$s = sprintf( __( 'its rules let one stand there, %s', 'zorderz' ), $lim );
				break;
			case 'no_ban_found':
				/* translators: %s: "up to 14 days" */
				$s = sprintf( __( 'no rule found against it, %s', 'zorderz' ), $lim );
				break;
			case 'not_allowed':
				$s = __( 'its rules let none stand there', 'zorderz' ) . static::because( $e['home_why'] );
				break;
			case 'not_read':
				/* translators: %s: "up to 14 days" */
				$s = sprintf( __( 'its rules are not read yet, %s', 'zorderz' ), $lim );
				break;
			default:
				/* translators: %s: "up to 14 days" */
				$s = sprintf( __( 'its rules are not clear on it, %s', 'zorderz' ), $lim );
		}
		/* translators: 1: a place, 2: what its rules say */
		return sprintf( __( '%1$s, on private ground with the owner\'s OK: %2$s', 'zorderz' ), $e['name'], $s ) . ( '' !== (string) $e['home_section'] ? ' · ' . $e['home_section'] : '' );
	}

	/**
	 * Does a sign of this many square feet fit the rule at a corner or a home? The words name the place's limit and the answer;
	 * '' when the place states no size, or the sign's was not entered. The exact area against the limit, with no tolerance.
	 *
	 * @return array{0:bool,1:string}
	 */
	public static function fits( array $e, $sq_ft, $where = 'corner', $measured = true ) {
		$lim = (float) ( $e[ ( 'home' === $where ? 'home' : 'corner' ) . '_sq_ft' ] ?? 0 );
		if ( $lim <= 0 || $sq_ft <= 0 ) {
			return array( true, '' );
		}
		$ok = $sq_ft <= $lim + 1e-9;
		/* translators: 1: a place, 2: an area */
		$w  = sprintf( $ok ? __( '%1$s allows up to %2$s: this sign fits', 'zorderz' ) : __( '%1$s allows up to %2$s: this sign is too big there', 'zorderz' ), $e['name'], static::area_words( $lim ) );
		return array( $ok, $measured ? $w : $w . ' ' . __( '(its size is not measured yet)', 'zorderz' ) );
	}

	/* ------------------------------------------------------------------ REST: the page's look, and Read again */

	public static function routes( $may ) {
		register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . '/sign/rules', array( 'methods' => 'GET', 'callback' => array( static::class, 'rest_get' ), 'permission_callback' => $may ) );
		register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . '/sign/rules/read', array( 'methods' => 'POST', 'callback' => array( static::class, 'rest_read' ), 'permission_callback' => $may ) );
	}

	/** A rule as the page gets it: never the stored reading, nor who set it beyond the line. */
	public static function out( array $e ) {
		$keep = array( 'jur', 'name', 'status', 'corner', 'home', 'corner_ok', 'home_ok', 'wait', 'permit', 'line', 'home_line', 'section', 'url', 'quote', 'corner_days', 'home_days', 'corner_sq_ft', 'home_sq_ft' );
		return array_intersect_key( $e, array_flip( $keep ) );
	}
}
