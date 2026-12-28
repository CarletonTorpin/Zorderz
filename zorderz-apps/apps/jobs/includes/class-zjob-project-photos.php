<?php
/**
 * ZJOB_Project_Photos — the photos and documents a Project can show without anyone filing them.
 *
 *   near_project()            photos taken at its address (within the platform's same-property radius of its point)
 *   named_project()           photos tagged with its customer's name, or whose note or title names them
 *   documents_near_project()  documents recorded at its address
 *
 * It only reads and reports. It never files a photo on a Project (ZJOB_Project_Media does that when a person says so),
 * and it never looks an address up: a point comes from the kept ones (ZJOB_Project_Locate), or the panel says the
 * address is not located yet.
 *
 * WHO SEES WHICH PHOTO. Two rules, both on the server:
 *   1. The Media library's own privacy rule (privacy_sql()): a person's own photos, photos shared with the team, and for
 *      someone who may see others' photos, all of them. One widening, for photos taken at work: a private photo from an
 *      app that takes work photos (shared_sources()) shows on a Project the person may open. Not on a logged repair.
 *   2. A photo shows only where it is relevant to the person (ZJOB_Photo_Relevance), asked of every row found.
 *
 * A PHOTO'S ADDRESS is always the photo server's (urls_for()), never the file's own: the server checks who is asking each
 * time. A private photo a panel shows to someone else carries a short grant for that one person and that one photo,
 * which the photo server checks through `zdz_media_viewer_can_view` (allow_granted()); it stops working after GRANT_TTL.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Project_Photos {

	const LIMIT      = 12;    // photos in a panel
	const DOC_LIMIT  = 8;     // documents in a panel
	const SCAN_CAP   = 300;   // rows one panel reads
	const GRANT_TTL  = 43200; // seconds a grant works at most
	const GRANT_STEP = 3600;  // grants end on the hour, so one photo keeps one address for a while
	const AT_M       = 15;    // this close is "at the address"

	const COLS = 'm.id, m.file_url, m.thumbnail_url, m.title, m.description, m.captured_at, m.created_at, m.gps_lat, m.gps_lng, m.user_id AS photographer_id, m.privacy, m.source_app, m.source_ref, m.media_type, m.filename, m.share_token, m.updated_at, m.wp_attachment_id, m.meta_json';

	/** Media types that are documents, not photos. */
	const DOC_TYPES = array( 'estimate_transcript', 'transcript', 'document', 'note', 'notes', 'pdf', 'doc' );

	/** Words that are not part of a person's name, and words that say a name is a business's. */
	const NAME_NOISE     = array( 'mr', 'mrs', 'ms', 'miss', 'dr', 'jr', 'sr', 'ii', 'iii', 'iv', 'and', 'the', 'test' );
	const BUSINESS_WORDS = array( 'llc', 'inc', 'corp', 'co', 'company', 'trust', 'family', 'construction', 'properties',
		'property', 'hoa', 'association', 'apartments', 'homes', 'group', 'church', 'school', 'management', 'realty', 'builders' );

	/** First names, and words in no list, that make a color with the word behind them ("hunter green"). */
	const SHADES = '/^(?:hunter|kelly|forest|navy|royal|olive|sage|mint|lime|sierra|sandy|dusty|ruby|hazel|amber|ivory|ebony|heather|jade|teal|cherry|baby|sky|midnight) (?:green|blue|red|brown|black|white|gr[ae]y|gold|pink|purple|yellow|beige|tan|orange|silver)$/';

	public static function init(): void {
		add_filter( 'zdz_media_viewer_can_view', array( __CLASS__, 'allow_granted' ), 10, 3 );
	}

	/** How near an address a photo counts as taken there, in metres (the platform's own same-property radius). */
	public static function radius_m(): float {
		if ( class_exists( 'ZDZ_Geocoder' ) && method_exists( 'ZDZ_Geocoder', 'same_property_m' ) ) {
			return (float) ZDZ_Geocoder::same_property_m();
		}
		return 120.0;
	}

	/** A distance in the business's own units: "18 m", "1.2 km", "60 ft", "0.4 mi". */
	public static function distance_words( float $m ): string {
		$m = max( 0.0, $m );
		$n = static function ( float $v, int $d ): string {
			return function_exists( 'number_format_i18n' ) ? (string) number_format_i18n( $v, $d ) : number_format( $v, $d );
		};
		if ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'metric' ) && ZDZ_Business_Profile::metric() ) {
			if ( $m < 1000 ) {
				/* translators: %s: a distance in metres. */
				return sprintf( __( '%s m', 'zorderz' ), $n( round( $m ), 0 ) );
			}
			/* translators: %s: a distance in kilometres. */
			return sprintf( __( '%s km', 'zorderz' ), $n( $m / 1000, 1 ) );
		}
		$ft = $m * 3.28084;
		if ( $ft < 1000 ) {
			/* translators: %s: a distance in feet. */
			return sprintf( __( '%s ft', 'zorderz' ), $n( $ft < 100 ? round( $ft / 5 ) * 5 : round( $ft / 10 ) * 10, 0 ) );
		}
		/* translators: %s: a distance in miles. */
		return sprintf( __( '%s mi', 'zorderz' ), $n( $ft / 5280, 1 ) );
	}

	/** How near a photo was taken, in words. */
	public static function why( float $m ): string {
		/* translators: %s: a distance, e.g. "60 ft". */
		return $m <= self::AT_M ? __( 'At the address', 'zorderz' ) : sprintf( __( '%s from the address', 'zorderz' ), self::distance_words( $m ) );
	}

	/* ── At the address ──────────────────────────────────────────────────────────────────────────────────── */

	/** Photos taken at this Project's address: { located, address, radius_m, items, scanned, more, reason, unchecked? }. */
	public static function near_project( array $project, int $viewer, int $limit = self::LIMIT ): array {
		return self::at_address( $project, $viewer, $limit, false );
	}

	/** Documents recorded at this Project's address, in the same shape. */
	public static function documents_near_project( array $project, int $viewer, int $limit = self::DOC_LIMIT ): array {
		return self::at_address( $project, $viewer, $limit, true );
	}

	private static function at_address( array $project, int $viewer, int $limit, bool $docs ): array {
		$address = trim( (string) ( $project['customer_address'] ?? '' ) );
		if ( $viewer <= 0 || '' === $address ) {
			return array();
		}
		$radius = self::radius_m();
		$out    = array( 'located' => false, 'address' => $address, 'radius_m' => $radius, 'items' => array(), 'scanned' => 0, 'more' => 0, 'reason' => '' );
		if ( ! ZJOB_Project_Locate::available() ) {
			$out['reason'] = __( 'Address matching is not available on this site.', 'zorderz' );
			return $out;
		}
		$pt = ZJOB_Project_Locate::points_for( array( $address ) )[ $address ] ?? null;
		if ( ! $pt ) {
			$out['reason'] = $docs
				? __( 'This address has not been located yet, so documents cannot be matched to it.', 'zorderz' )
				: __( 'This address has not been located yet, so photos cannot be matched to it.', 'zorderz' );
			return $out;
		}
		$out['located'] = true;
		$rows           = self::rows_near( $pt['lat'], $pt['lng'], $radius, self::privacy_sql( $viewer, ! $docs, $project, ! $docs && ZJOB_Photo_Relevance::widen( $project, $viewer ) ? array( ZJOB_Photo_Relevance::PLANNER ) : array() ) );
		if ( null === $rows ) {
			$out['reason'] = __( 'This could not be loaded just now.', 'zorderz' );
			return $out;
		}
		list( $rows, $unread, $some ) = ZJOB_Photo_Relevance::for_project( $rows, $project, $viewer );
		$hits = array();
		foreach ( $rows as $r ) {
			if ( self::is_document( $r ) !== $docs ) {
				continue;
			}
			$out['scanned']++;
			$r['_m'] = ZJOB_Project_Locate::dist_m( (float) $r['gps_lat'], (float) $r['gps_lng'], $pt['lat'], $pt['lng'] );
			if ( $r['_m'] <= $radius ) {
				$hits[] = $r;
			}
		}
		usort( $hits, static function ( $a, $b ) {
			return $a['_m'] <=> $b['_m'];
		} );
		$limit       = max( 1, min( 60, $limit ) );
		$out['more'] = max( 0, count( $hits ) - $limit );
		$hits        = array_slice( $hits, 0, $limit );
		$no_add      = $docs ? array() : self::not_addable( $hits, $project );
		foreach ( $hits as $r ) {
			$item = self::item( $r, $viewer ) + array( 'distance_m' => (int) round( $r['_m'] ), 'why' => self::why( $r['_m'] ) );
			if ( $docs ) {
				$item['kind'] = self::doc_kind( $r );
			} elseif ( isset( $no_add[ (int) $r['id'] ] ) ) {
				$item['can_add'] = false;
			}
			$out['items'][] = $item;
		}
		$why = ZJOB_Photo_Relevance::unchecked_reason( $unread, $some, $docs ? 'document' : 'photo' );
		if ( '' !== $why ) {
			$out['unchecked'] = true;
			$out['reason']    = $why;
		} elseif ( ! $out['items'] ) {
			if ( ZJOB_Photo_Relevance::is_admin( $viewer ) ) {
				/* translators: %s: a distance, e.g. "400 ft". */
				$out['reason'] = sprintf( $docs ? __( 'No documents have been recorded within %s of this address.', 'zorderz' ) : __( 'No photos have been taken within %s of this address.', 'zorderz' ), self::distance_words( $radius ) );
			} else { // held back or not there: the same words, so a photo that is not theirs is never hinted at
				$out['reason'] = $docs ? __( 'No documents at this address to show you.', 'zorderz' ) : __( 'No photos at this address to show you.', 'zorderz' );
			}
		}
		return $out;
	}

	/** Media rows around a point, newest first, under a privacy clause made by privacy_sql(). Null when unread. */
	private static function rows_near( float $lat, float $lng, float $radius, string $privacy ): ?array {
		global $wpdb;
		list( $dy, $dx ) = ZJOB_Project_Locate::reach( $lat, $radius * 1.2 );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed columns and table; the privacy clause is prepared by privacy_sql().
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::COLS . " FROM {$wpdb->prefix}zdz_user_media m WHERE m.gps_lat BETWEEN %f AND %f AND m.gps_lng BETWEEN %f AND %f", $lat - $dy, $lat + $dy, $lng - $dx, $lng + $dx ) . $privacy . $wpdb->prepare( ' ORDER BY COALESCE( m.captured_at, m.created_at ) DESC LIMIT %d', self::SCAN_CAP ), ARRAY_A );
		return is_array( $rows ) && '' === (string) $wpdb->last_error ? $rows : null;
	}

	/** One photo as a panel hands it out (no file address, no coordinates). */
	public static function item( array $r, int $viewer ): array {
		list( $url, $thumb ) = self::urls_for( $r, $viewer );
		$pv = class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on();
		return array(
			'media_id'     => (int) $r['id'],
			'url'          => self::clean_url( $url ),
			'thumb_url'    => self::clean_url( $thumb ),
			'title'        => $pv ? '' : self::quotable( (string) ( $r['title'] ?? '' ), 120 ),
			'captured_at'  => (string) ( ( $r['captured_at'] ?? '' ) ?: ( $r['created_at'] ?? '' ) ),
			'photographer' => self::person( (int) ( $r['photographer_id'] ?? 0 ) ),
			'source'       => (string) ( $r['source_app'] ?? '' ),
			'bucket'       => self::photo_bucket( (string) ( $r['source_app'] ?? '' ) ),
			'type'         => 'video' === strtolower( (string) ( $r['media_type'] ?? '' ) ) ? 'video' : 'photo',
		) + ( ! $pv && self::may_move( $viewer ) ? array( 'owner_id' => (int) ( $r['photographer_id'] ?? 0 ) ) : array() ); // whose it is, for whoever may give it to somebody else
	}

	/** May this person give a photo to its rightful owner? The platform decides (administrators), and asks again as it is moved. */
	private static function may_move( int $viewer ): bool {
		return class_exists( 'ZDZ_User_Media' ) && method_exists( 'ZDZ_User_Media', 'actor_may_reassign' ) && ZDZ_User_Media::actor_may_reassign( $viewer );
	}

	private static function clean_url( string $u ): string {
		return function_exists( 'esc_url_raw' ) ? (string) esc_url_raw( $u ) : $u;
	}

	/** A person's name as this screen shows it (a pseudonym in Privacy View), '' for nobody. */
	public static function person( int $uid ): string {
		if ( $uid <= 0 ) {
			return '';
		}
		if ( class_exists( 'ZJOB_Projects_Ajax' ) ) {
			return ZJOB_Projects_Ajax::person( $uid );
		}
		$u = function_exists( 'get_userdata' ) ? get_userdata( $uid ) : false;
		return $u ? (string) $u->display_name : '';
	}

	/* ── Named after the customer ────────────────────────────────────────────────────────────────────────── */

	/**
	 * A customer's name taken apart for matching: { first, last, shown, needle, json_needle, business }. "Doe, Jane" and
	 * "Jane Doe" read alike; a number, a town or a remark after the name is left off. `needle` is the longest plain part
	 * of the surname, for the database's own search; json_needle is how it is written inside stored JSON. PURE.
	 */
	public static function name_parts( string $name ): array {
		$name = trim( (string) preg_replace( '/\s+[-\x{2013}\x{2014}]\s+\d.*$/u', '', $name ) );
		$name = trim( (string) preg_replace( '/\s+\d+\s+\p{L}.*$/u', '', $name ) );
		$name = trim( (string) preg_replace( '/\([^)]*\)/', ' ', $name ) );
		$word = "/\p{L}[\p{L}'\x{2019}-]*/u";
		if ( false !== strpos( $name, ',' ) && ! preg_match( '/\d/', $name ) ) {
			$bits = array_map( 'trim', explode( ',', $name, 2 ) );
			$name = 1 === preg_match_all( $word, $bits[0] ) && 1 === preg_match_all( $word, $bits[1] ) ? $bits[1] . ' ' . $bits[0] : $bits[0];
		}
		$words = array();
		$raw   = array();
		$biz   = false;
		preg_match_all( $word, $name, $m );
		foreach ( $m[0] as $w ) {
			$k   = self::norm( $w );
			$biz = $biz || in_array( $k, self::BUSINESS_WORDS, true );
			if ( ( mb_strlen( $k ) >= 2 || self::is_sign( $k ) ) && ! in_array( $k, self::NAME_NOISE, true ) ) {
				$words[] = $k;
				$raw[]   = $w;
			}
		}
		$last  = $words ? (string) end( $words ) : '';
		$first = count( $words ) >= 2 ? (string) $words[0] : '';
		if ( mb_strlen( $last ) < ( '' !== $first ? 2 : 3 ) && ! self::is_sign( $last ) ) {
			$last = '';
		}
		$needle = '';
		$json   = '';
		if ( '' !== $last ) {
			$rl = (string) end( $raw );
			if ( preg_match( '/[^\x00-\x7F]/', $rl ) ) {
				$needle = (string) preg_replace( "/['\x{2019}].*$/u", '', $rl );
				$enc    = json_encode( $needle );
				$json   = is_string( $enc ) ? substr( $enc, 1, -1 ) : '';
			} else {
				preg_match_all( '/[A-Za-z]+/', $rl, $runs );
				foreach ( (array) $runs[0] as $run ) {
					$needle = strlen( $run ) > strlen( $needle ) ? $run : $needle;
				}
			}
			$needle = mb_strlen( $needle ) < 2 ? $rl : $needle;
		}
		return array( 'first' => $first, 'last' => $last, 'shown' => trim( $name ), 'needle' => $needle, 'json_needle' => $json !== $needle ? $json : '', 'business' => $biz );
	}

	/** Lower case, no accents, no apostrophes, one space between words. */
	public static function norm( string $s ): string {
		$s = function_exists( 'remove_accents' ) ? remove_accents( $s ) : $s;
		$s = mb_strtolower( $s, 'UTF-8' );
		$s = (string) preg_replace( "/['\x{2019}]/u", '', $s );
		return trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s ) );
	}

	/** The same text without its "'s": "Ann Sample's gate" is Ann Sample's. A 0 stands where one was, so that "Ann's white door" is not Ann White's. PURE. */
	private static function without_s( string $text ): string {
		return (string) preg_replace( "/(\p{L})['\x{2019}]s(?!\p{L})/iu", '$1 0 ', $text );
	}

	/** A word in signs or syllables ("王"), where one or two of them are a whole name. */
	private static function is_sign( string $word ): bool {
		return 1 === preg_match( '/^[\p{Han}\p{Hangul}\p{Hiragana}\p{Katakana}]+$/u', $word );
	}

	private static function has_word( string $text, string $word ): bool {
		return '' !== $word && false !== strpos( ' ' . $text . ' ', ' ' . $word . ' ' );
	}

	/**
	 * Does this text name the customer? 'full' (first and last name), 'surname' (a tag that is the surname alone, only
	 * when $surname_ok says no other customer has it), or ''. A note or a title needs both names side by side, or the name as
	 * the Project writes it ("Nora & Owen Baker", "Maria De La Cruz"). PURE.
	 */
	public static function name_match( string $text, array $parts, string $kind, bool $surname_ok ): string {
		$own = self::without_s( $text );
		if ( $own !== $text && 'full' === self::name_match( $own, $parts, 'note', false ) ) {   // both names side by side, in a tag too
			return 'full';
		}
		$t = self::norm( $text );
		$f = (string) $parts['first'];
		$l = (string) $parts['last'];
		if ( '' === $t || '' === $l ) {
			return '';
		}
		if ( 'tag' === $kind ) {
			if ( '' !== $f && self::has_word( $t, $f ) && self::has_word( $t, $l ) ) {
				return 'full';
			}
			return $surname_ok && $t === $l && empty( $parts['business'] ) && mb_strlen( $l ) >= 3 ? 'surname' : '';
		}
		$as = str_replace( ' and ', ' ', self::norm( (string) ( $parts['shown'] ?? '' ) ) );   // "&" is gone already
		return '' !== $f && ( self::has_word( $t, $f . ' ' . $l ) || self::has_word( $t, $l . ' ' . $f ) || ( false !== strpos( $as, ' ' ) && self::has_word( str_replace( ' and ', ' ', $t ), $as ) ) ) ? 'full' : '';
	}

	/** What a photo says: { tags: string[], texts: its note and its title }. */
	private static function said( array $r ): array {
		$meta = json_decode( (string) ( $r['meta_json'] ?? '' ), true );
		$tags = array_filter( is_array( $meta['tags'] ?? null ) ? $meta['tags'] : array(), 'is_scalar' );
		return array( 'tags' => array_map( 'strval', array_values( $tags ) ), 'texts' => array( (string) ( $r['description'] ?? '' ), (string) ( $r['title'] ?? '' ) ) );
	}

	/** Does a tag, the note, or the title of this photo say the customer's first and last name? */
	private static function says_whole_name( array $said, array $parts ): bool {
		foreach ( array( 'tag' => $said['tags'], 'note' => $said['texts'] ) as $kind => $texts ) {
			foreach ( $texts as $text ) {
				if ( 'full' === self::name_match( $text, $parts, $kind, false ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** An everyday word, by the platform's lists; without them, none is. */
	private static function is_everyday( string $word ): bool {
		return class_exists( 'ZDZ_Plain_Words' ) && ZDZ_Plain_Words::is_listed( $word );
	}

	/**
	 * Which of these photos say the whole name of another customer, and nobody's of this home: a tag, a note, or a title, in
	 * any letters ("Panels for Alex Rivera", "alex rivera front"). A name made of everyday words ("Kitchen & Bath") or that is a
	 * color ("Hunter Green") needs its capitals, and so does a tag that is just the one word a customer goes by. Every word of
	 * every photo is looked at. Null when it could not be read.
	 *
	 * @param int[] $ids
	 * @param array $project whose photos they are thought to be: id ('' for none), customer_name, customer_address
	 * @return int[]|null
	 */
	public static function named_after_others( array $ids, array $project ): ?array {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( ! $ids || ! ZJOB_Project_Locate::ready() ) {
			return array();
		}
		$rows = $wpdb->get_results( "SELECT id, title, description, meta_json FROM {$wpdb->prefix}zdz_user_media WHERE id IN (" . implode( ',', $ids ) . ')', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the platform's own table; the ids are whole numbers.
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$words = array();   // to look up: a name has at least one word that is no everyday word, or that has a capital
		$left  = array();
		foreach ( $rows as $r ) {
			$said = self::said( $r );
			$text = implode( ' | ', array_merge( $said['tags'], $said['texts'] ) );
			preg_match_all( "/\p{L}[\p{L}'\x{2019}]*/u", $text . ' | ' . self::without_s( $text ), $all );
			$has     = array();
			$capital = array();
			foreach ( $all[0] as $w ) {
				$k         = self::norm( $w );
				$has[ $k ] = true;
				if ( preg_match( '/^[\p{Lu}\p{Lt}\p{Lo}]/u', $w ) ) {
					$capital[ $k ] = true;
				}
				if ( ( mb_strlen( $k ) > 1 || self::is_sign( $k ) ) && ! in_array( $k, self::NAME_NOISE, true ) && ( isset( $capital[ $k ] ) || ! self::is_everyday( $k ) ) ) {
					$words[ mb_strtolower( $w ) ] = $w;
				}
			}
			if ( $has ) {
				$left[ (int) $r['id'] ] = $said + array( 'has' => $has, 'capital' => $capital );
			}
		}
		$found = $words ? ZJOB_Project_Locate::with_names( array_values( $words ) ) : array();
		if ( null === $found ) {
			return null;
		}
		$own   = (string) ( $project['customer_name'] ?? '' );
		$home  = array( $own => self::name_parts( $own ) );
		$other = array();
		foreach ( self::at_home( $found, $project ) as $name => $here ) {
			if ( $here ) {
				$home[ $name ] = self::name_parts( (string) $name );
			} else {
				$other[ $name ] = self::name_parts( (string) $name );
			}
		}
		$out = array();
		foreach ( $other as $p ) {
			$name = array_filter( explode( ' ', $p['first'] . ' ' . $p['last'] ), 'strlen' );
			$one  = '' === $p['first'];
			$caps = $one || preg_match( self::SHADES, implode( ' ', $name ) ) || ! array_filter( $name, static function ( $w ) { return ! self::is_everyday( $w ); } );
			if ( ! $name || ! array_diff( $name, explode( ' ', self::norm( $own ) ) ) ) {
				continue;   // "Nora Baker", of Owen & Nora Baker
			}
			foreach ( $left as $id => $said ) {
				if ( isset( $out[ $id ] ) || array_diff_key( array_flip( $name ), $caps ? $said['capital'] : $said['has'] ) ) {
					continue;
				}
				$is = ! $one ? self::says_whole_name( $said, $p ) : class_exists( 'ZDZ_Plain_Words' ) && ! self::is_everyday( $p['last'] ) && in_array( $p['last'], array_map( array( __CLASS__, 'norm' ), $said['tags'] ), true );
				if ( $is && ! array_filter( $home, static function ( $h ) use ( $said ) { return self::says_whole_name( $said, $h ); } ) ) {
					$out[ $id ] = $id;
				}
			}
		}
		return array_values( $out );
	}

	/** The customers of these rows of the address index: [ name => do they have a Project at this one's home? ]. */
	private static function at_home( array $rows, array $project ): array {
		$own = '' !== (string) ( $project['id'] ?? '' ) ? ZJOB_Photo_Relevance::own_ids( $project ) : array();
		$job = array( 'customer_address' => (string) ( $project['customer_address'] ?? '' ), 'job_lat' => $project['lat'] ?? null, 'job_lng' => $project['lng'] ?? null );
		$out = array();
		foreach ( $rows as $r ) {
			$name         = (string) $r['name'];
			$out[ $name ] = ( $out[ $name ] ?? false ) || in_array( (string) $r['project_id'], $own, true )
				|| ZJOB_Photo_Match::same_house( $job, array( 'customer_address' => (string) $r['address'], 'job_lat' => $r['lat'], 'job_lng' => $r['lng'] ) );
		}
		return $out;
	}

	/** Is this customer the only one with this surname? No, whenever it cannot be told. */
	public static function surname_is_unique( string $last, string $project_id, string $needle = '' ): bool {
		global $wpdb;
		if ( '' === $last || ! ZJOB_Project_Locate::ready() ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the owning class's table; values are placeholders.
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT customer_name FROM `' . ZJOB_Project_Locate::table() . '` WHERE project_id <> %s AND is_test = 0 AND customer_name LIKE %s LIMIT 201', $project_id, '%' . $wpdb->esc_like( '' !== $needle ? $needle : $last ) . '%' ) );
		if ( ! is_array( $names ) || '' !== (string) $wpdb->last_error || count( $names ) > 200 ) {
			return false;
		}
		// a Project that the hourly pass has not listed yet counts too; while not all of those can be read, nobody knows
		$new = ZJOB_Unlisted::in( ZJOB_Project_Locate::table() );
		if ( null === $new || ! $new['all'] ) {
			return false;
		}
		foreach ( array_merge( $names, array_column( array_diff_key( $new['rows'], array( $project_id => 1 ) ), 'customer_name' ) ) as $n ) {
			if ( self::name_parts( (string) $n )['last'] === $last ) {
				return false;
			}
		}
		return true;
	}

	/** Photos tagged with, or whose note or title says, this Project's customer: { searched, name, items, scanned, more, reason, capped, unchecked? }. */
	public static function named_project( array $project, int $viewer, int $limit = self::LIMIT ): array {
		global $wpdb;
		$parts = self::name_parts( (string) ( $project['customer_name'] ?? '' ) );
		if ( $viewer <= 0 || '' === $parts['last'] ) {
			return array();
		}
		$out   = array( 'searched' => true, 'name' => $parts['shown'], 'items' => array(), 'scanned' => 0, 'more' => 0, 'reason' => '', 'capped' => false );
		$like  = '%' . $wpdb->esc_like( $parts['needle'] ) . '%';
		$jlike = '' !== $parts['json_needle'] ? '%' . $wpdb->esc_like( $parts['json_needle'] ) . '%' : $like;
		$short = '';
		if ( mb_strlen( $parts['needle'] ) < 3 && '' !== $parts['first'] ) { // a very short surname: the first name must be there too
			$f     = '%' . $wpdb->esc_like( $parts['first'] ) . '%';
			$short = $wpdb->prepare( ' AND ( m.description LIKE %s OR m.title LIKE %s OR m.meta_json LIKE %s )', $f, $f, $f );
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed columns and table; the added clauses are prepared above and by privacy_sql().
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT ' . self::COLS . " FROM {$wpdb->prefix}zdz_user_media m
			  WHERE ( m.description LIKE %s OR m.title LIKE %s OR ( m.meta_json LIKE %s AND ( m.meta_json LIKE %s OR m.meta_json LIKE %s ) ) )
			    AND m.media_type NOT IN ('sketch','document','estimate_transcript','transcript','note','notes','pdf','doc')",
			$like,
			$like,
			'%' . $wpdb->esc_like( '"tags":[' ) . '%',
			$like,
			$jlike
		) . $short . self::privacy_sql( $viewer, false, $project ) . $wpdb->prepare( ' ORDER BY m.id DESC LIMIT %d', self::SCAN_CAP ), ARRAY_A );
		// phpcs:enable
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			$out['reason'] = __( 'This could not be loaded just now.', 'zorderz' );
			return $out;
		}
		$out['capped'] = count( $rows ) >= self::SCAN_CAP;
		$named = array();
		foreach ( $rows as $r ) {
			if ( self::says_whole_name( self::said( $r ), $parts ) ) {
				$named[ (int) $r['id'] ] = true;
			}
		}
		list( $rows, $unread, $some ) = ZJOB_Photo_Relevance::for_project( $rows, $project, $viewer, array(), $named );
		$out['scanned'] = count( $rows );
		$unique         = null;
		$hits           = array();
		foreach ( $rows as $r ) {
			if ( self::is_document( $r ) ) {
				continue;
			}
			$meta  = json_decode( (string) ( $r['meta_json'] ?? '' ), true );
			$match = '';
			$why   = '';
			foreach ( is_array( $meta['tags'] ?? null ) ? $meta['tags'] : array() as $tag ) {
				$tag = trim( is_scalar( $tag ) ? (string) $tag : '' );
				$hit = self::name_match( $tag, $parts, 'tag', false );
				if ( '' === $hit && self::norm( $tag ) === $parts['last'] ) {
					$unique = null === $unique ? self::surname_is_unique( $parts['last'], (string) ( $project['id'] ?? '' ), $parts['needle'] ) : $unique;
					$hit    = self::name_match( $tag, $parts, 'tag', $unique );
				}
				if ( 'full' === $hit || ( 'surname' === $hit && '' === $match ) ) {
					$match = $hit;
					/* translators: %s: a photo's tag. */
					$why = sprintf( __( 'Tagged "%s"', 'zorderz' ), self::quotable( $tag ) );
					if ( 'full' === $hit ) {
						break;
					}
				}
			}
			if ( 'full' !== $match ) {
				foreach ( array( 'description', 'title' ) as $col ) {
					$text = trim( (string) ( $r[ $col ] ?? '' ) );
					if ( 'full' !== self::name_match( $text, $parts, 'note', false ) ) {
						continue;
					}
					$match = 'full';
					$note  = 'description' === $col;
					if ( mb_strlen( $text ) <= 40 ) {
						/* translators: %s: a photo's note or title. */
						$why = sprintf( $note ? __( 'Note: "%s"', 'zorderz' ) : __( 'Title: "%s"', 'zorderz' ), self::quotable( $text ) );
					} else {
						$why = $note ? __( 'The note names this customer', 'zorderz' ) : __( 'The title names this customer', 'zorderz' );
					}
					break;
				}
			}
			if ( '' !== $match ) {
				$hits[] = array( '_match' => $match, '_why' => $why ) + $r;
			}
		}
		$limit       = max( 1, min( 60, $limit ) );
		$out['more'] = max( 0, count( $hits ) - $limit );
		$hits        = array_slice( $hits, 0, $limit );
		$no_add      = self::not_addable( $hits, $project );
		$pv          = class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on();
		foreach ( $hits as $r ) {
			$out['items'][] = self::item( $r, $viewer ) + array( 'why' => $pv ? '' : (string) $r['_why'], 'match' => (string) $r['_match'] )
				+ ( isset( $no_add[ (int) $r['id'] ] ) ? array( 'can_add' => false ) : array() );
		}
		$why = ZJOB_Photo_Relevance::unchecked_reason( $unread, $some );
		if ( '' !== $why ) {
			$out['unchecked'] = true;
			$out['reason']    = $why;
		} elseif ( ! $out['items'] ) {
			if ( ! ZJOB_Photo_Relevance::is_admin( $viewer ) ) {
				$out['reason'] = __( 'No photos tagged with this customer\'s name to show you.', 'zorderz' );
			} elseif ( $out['capped'] ) {
				/* translators: %d: how many photos were looked at. */
				$out['reason'] = sprintf( __( 'None of the newest %d photos mentioning this name is labeled with it.', 'zorderz' ), self::SCAN_CAP );
			} else {
				$out['reason'] = __( 'No photos are tagged with this customer\'s name.', 'zorderz' );
			}
		}
		return $out;
	}

	/** Someone's own words as a photo's caption: no amounts, at most $max characters. */
	public static function quotable( string $s, int $max = 60 ): string {
		$s = trim( $s );
		if ( class_exists( 'Zjob_Project_Resolver' ) && method_exists( 'Zjob_Project_Resolver', 'without_amounts' ) ) {
			$s = trim( (string) Zjob_Project_Resolver::without_amounts( $s ) );
		}
		return mb_substr( $s, 0, $max );
	}

	/* ── What a row is ───────────────────────────────────────────────────────────────────────────────────── */

	/** Is this row a document rather than a photo (by its type, else its file name)? PURE. */
	public static function is_document( array $r ): bool {
		return in_array( strtolower( (string) ( $r['media_type'] ?? '' ) ), self::DOC_TYPES, true )
			|| 1 === preg_match( '/\.(txt|pdf|doc|docx|rtf|md|csv|xls|xlsx|odt|pages)$/', self::file_name( $r ) );
	}

	private static function file_name( array $r ): string {
		$name = strtolower( (string) ( $r['filename'] ?? '' ) );
		$name = '' !== $name ? $name : strtolower( (string) ( $r['file_url'] ?? '' ) );
		return (string) preg_replace( '/[?#].*$/', '', $name );
	}

	private static function doc_kind( array $r ): string {
		if ( in_array( strtolower( (string) ( $r['media_type'] ?? '' ) ), array( 'estimate_transcript', 'transcript' ), true ) ) {
			return __( 'Transcript', 'zorderz' );
		}
		return preg_match( '/\.([a-z0-9]{1,5})$/', self::file_name( $r ), $m ) ? strtoupper( $m[1] ) : __( 'Document', 'zorderz' );
	}

	/** Which group a photo is shown in: 'measurement' (added to an estimate) or 'onsite'. PURE. */
	public static function photo_bucket( string $source_app ): string {
		return 'estimate-creator' === strtolower( trim( $source_app ) ) ? 'measurement' : 'onsite';
	}

	/* ── A photo's address ───────────────────────────────────────────────────────────────────────────────── */

	/**
	 * The addresses of one photo for one person: [ full, thumb ], always the photo server's. Both '' when it has none to
	 * give: a file outside this site's uploads, or, for the Privacy View account, a photo no one has opened yet (making
	 * its token is a write, and that account writes nothing).
	 *
	 * @param array $r a media row (id, user_id or photographer_id, privacy, share_token, updated_at, wp_attachment_id, file_url)
	 */
	public static function urls_for( array $r, int $viewer ): array {
		$id = (int) ( $r['id'] ?? 0 );
		if ( $id <= 0 || $viewer <= 0 || ! class_exists( 'ZDZ_User_Media' ) || ! method_exists( 'ZDZ_User_Media', 'secure_url' ) || ! self::photo_server_sends( $r ) ) {
			return array( '', '' );
		}
		$pv  = class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on();
		$tok = self::stored_token( $id, (string) ( $r['share_token'] ?? '' ), ! $pv );
		if ( '' === $tok ) {
			return array( '', '' );
		}
		// The file's own address is left out of what the photo server is handed, so it can never come back.
		$row  = array( 'id' => $id, 'share_token' => $tok, 'updated_at' => (string) ( $r['updated_at'] ?? '' ), 'file_url' => '' );
		$urls = array( (string) ZDZ_User_Media::secure_url( $row, 'full' ), (string) ZDZ_User_Media::secure_url( $row, 'thumb' ) );
		$own  = (int) ( $r['photographer_id'] ?? ( $r['user_id'] ?? 0 ) ) === $viewer;
		if ( ! $pv && ! $own && 'private' === (string) ( $r['privacy'] ?? '' ) && ! self::sees_others( $viewer ) ) {
			$grant = self::grant_args( $id, $viewer );
			foreach ( $urls as $k => $u ) {
				$urls[ $k ] = '' !== $u ? (string) add_query_arg( $grant, $u ) : '';
			}
		}
		return $urls;
	}

	/**
	 * A photo's token: the one its row carries, else the stored one, made first when it has none and $make is true. Made
	 * by one conditional write and read back, so two people opening it at once are handed the same one.
	 */
	public static function stored_token( int $id, string $have = '', bool $make = true ): string {
		global $wpdb;
		if ( strlen( $have ) >= 24 ) {
			return $have;
		}
		$t = $wpdb->prefix . 'zdz_user_media';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a fixed table name; values are placeholders.
		if ( $make ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET share_token = %s WHERE id = %d AND ( share_token IS NULL OR LENGTH( share_token ) < 24 )", bin2hex( random_bytes( 16 ) ), $id ) );
		}
		$tok = (string) $wpdb->get_var( $wpdb->prepare( "SELECT share_token FROM {$t} WHERE id = %d", $id ) );
		// phpcs:enable
		return strlen( $tok ) >= 24 ? $tok : '';
	}

	/** Can the photo server send this row's file (an attachment, or a file in this site's uploads)? */
	public static function photo_server_sends( array $r ): bool {
		if ( (int) ( $r['wp_attachment_id'] ?? 0 ) > 0 ) {
			return true;
		}
		$url = (string) ( $r['file_url'] ?? '' );
		if ( '' === $url ) {
			return false;
		}
		$up   = function_exists( 'wp_get_upload_dir' ) ? wp_get_upload_dir() : array();
		$base = is_array( $up ) ? (string) ( $up['baseurl'] ?? '' ) : '';
		return '' === $base || 0 === strpos( $url, $base );
	}

	/**
	 * The query arguments that let one person open one private photo, for GRANT_TTL seconds at most. The end is rounded down
	 * to the hour, so a list drawn again on the same page has the same addresses and the browser keeps the pictures it has
	 * (nobody else's private photo is kept between pages).
	 */
	public static function grant_args( int $media_id, int $viewer, int $now = 0 ): array {
		$exp = intdiv( ( $now > 0 ? $now : time() ) + self::GRANT_TTL, self::GRANT_STEP ) * self::GRANT_STEP;
		return array( 'zprj_g' => self::grant_sig( $media_id, $viewer, $exp ), 'zprj_e' => $exp );
	}

	private static function grant_sig( int $media_id, int $viewer, int $exp ): string {
		return substr( hash_hmac( 'sha256', $media_id . '|' . $viewer . '|' . $exp, 'zprj-photo|' . wp_salt( 'auth' ) ), 0, 32 );
	}

	/** The photo server's question about a private photo: does this request carry a good grant for this person and photo? */
	public static function allow_granted( $allowed, $viewer_id, $row ) {
		if ( $allowed ) {
			return $allowed;
		}
		$viewer = (int) $viewer_id;
		$id     = (int) ( is_array( $row ) ? ( $row['id'] ?? 0 ) : 0 );
		$sig    = isset( $_GET['zprj_g'] ) && is_string( $_GET['zprj_g'] ) ? sanitize_text_field( wp_unslash( $_GET['zprj_g'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a signed grant, not a form
		$exp    = isset( $_GET['zprj_e'] ) ? (int) $_GET['zprj_e'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $viewer <= 0 || $id <= 0 || '' === $sig || $exp < time() || $exp > time() + self::GRANT_TTL + 60 ) {
			return false;
		}
		return hash_equals( self::grant_sig( $id, $viewer, $exp ), $sig );
	}

	/* ── The Media library's privacy rule ────────────────────────────────────────────────────────────────── */

	/** May this person see other people's private photos (the platform's own rule)? */
	public static function sees_others( int $viewer ): bool {
		if ( $viewer <= 0 ) {
			return false;
		}
		return class_exists( 'ZDZ_User_Media' ) && method_exists( 'ZDZ_User_Media', 'viewer_can_view_others' )
			? (bool) ZDZ_User_Media::viewer_can_view_others( $viewer )
			: function_exists( 'user_can' ) && user_can( $viewer, 'manage_options' );
	}

	/** The apps whose private photos are work photos: shown on a Project to the people who may open it. */
	public static function shared_sources(): array {
		$s = array( 'zdz-camera', 'estimate-creator', 'jobs' );
		$s = function_exists( 'apply_filters' ) ? (array) apply_filters( 'zjob_project_photo_shared_sources', $s ) : $s;
		return array_values( array_unique( array_filter( array_map( 'strval', $s ), 'strlen' ) ) );
	}

	/** Are private work photos shared on this Project at all? Never on a logged repair; a business may say no. */
	private static function shares( array $project, int $viewer ): bool {
		$pid = (string) ( $project['id'] ?? '' );
		if ( '' !== $pid && ZJOB_Photo_Relevance::is_repair( $pid ) ) {
			return false;
		}
		return (bool) ( function_exists( 'apply_filters' ) ? apply_filters( 'zjob_project_photos_share_private', true, $project, $viewer ) : true );
	}

	/**
	 * The rule as a clause for a query over the media table (alias m): '' for someone who may see everyone's photos.
	 *
	 * @param bool     $work  also the private photos of the work apps (shared_sources()) and of $also
	 * @param string[] $also  more source apps, for this question only
	 */
	public static function privacy_sql( int $viewer, bool $work, array $project = array(), array $also = array() ): string {
		global $wpdb;
		if ( self::sees_others( $viewer ) ) {
			return '';
		}
		$src = $work && self::shares( $project, $viewer ) ? array_values( array_unique( array_merge( self::shared_sources(), array_filter( array_map( 'strval', $also ), 'strlen' ) ) ) ) : array();
		if ( $src ) {
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %s per source app.
			return $wpdb->prepare( " AND ( m.user_id = %d OR m.privacy IN ('team','public') OR m.source_app IN (" . implode( ',', array_fill( 0, count( $src ), '%s' ) ) . ') )', array_merge( array( $viewer ), $src ) );
		}
		return $wpdb->prepare( " AND ( m.user_id = %d OR m.privacy IN ('team','public') )", $viewer );
	}

	/** The same rule for one row already read. */
	public static function may_read( array $r, int $viewer, array $project = array() ): bool {
		if ( $viewer <= 0 ) {
			return false;
		}
		if ( self::sees_others( $viewer ) || (int) ( $r['photographer_id'] ?? ( $r['user_id'] ?? 0 ) ) === $viewer
			|| in_array( (string) ( $r['privacy'] ?? '' ), array( 'team', 'public' ), true ) ) {
			return true;
		}
		return in_array( (string) ( $r['source_app'] ?? '' ), self::shared_sources(), true ) && self::shares( $project, $viewer );
	}

	/** Which of these photos may not be added to this Project (so no Add button is drawn): [ media id => true ]. */
	private static function not_addable( array $rows, array $project ): array {
		$no  = array();
		$ask = array();
		foreach ( $rows as $r ) {
			if ( ZJOB_Photo_Relevance::pickup( $r ) ) {
				$no[ (int) $r['id'] ] = true;
			} elseif ( ZJOB_Photo_Relevance::from_planner( $r ) ) {
				$ask[ (int) $r['id'] ] = $r;
			}
		}
		if ( $ask ) {
			ZJOB_Photo_Relevance::links( array_keys( $ask ) ); // read together, then judged one by one
			foreach ( $ask as $id => $r ) {
				if ( ! ZJOB_Photo_Relevance::may_add( $r, $project ) ) {
					$no[ $id ] = true;
				}
			}
		}
		return $no;
	}
}
