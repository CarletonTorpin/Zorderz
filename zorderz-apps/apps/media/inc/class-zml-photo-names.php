<?php
/**
 * ZML_Photo_Names: names for the photos that are in Media already, from a list the business has.
 *
 * The reader (ZML_See) reads new photos. A business that has looked through its older ones, or had somebody look, brings
 * what it found as a list: which photo, and which of its own kinds (ZML_Photo_Look_Pack) it shows. The list comes as a CSV
 * on Zorderz -> Photo reader, or in an Identity Pack (catalog.yml photo_look.names). Taking a list changes nothing: one
 * press puts the names on the photos, as labels on the product look's page and as tags in Media, and another press takes
 * them off again.
 *
 * WHICH PHOTO. By the path of its file inside the uploads folder, as WordPress keeps it ("2026/03/porch.jpg"), or by that
 * path's fingerprint: the first 12 letters of its SHA-1. Only fingerprints are kept, because a file's name can hold a
 * customer's. WordPress gives no path to two photos, so a photo added after the list was made is never matched.
 *
 * WHOSE WORD COUNTS. A person's label is never changed, and a name a person took off is never put back: their word takes the
 * photo off the list, and leaves a mark (CLEARED) for the next list. A Save that lands while names are being put on stands.
 * "None in this photo" is said only of a photo whose draft says otherwise: there is nothing to put right in the others.
 *
 * A CORRECTED LIST. A later list that says otherwise of a photo an earlier one named puts its own name there: the old
 * name's tags come off and the new one's go on, in one step. `off` in place of a kind takes the name off and puts none on.
 * A photo a later list does not name keeps the name it has, and what a later list has no column for stays as it was: an empty
 * cell says "not known", a column that is not there says nothing. Only a name that a list wrote is ever changed or taken off so.
 *
 * A PHOTO THAT WAS NEVER READ gets a row of its own in the reader's table, state `named`: the label has to be somewhere it
 * can be seen, set right and cleared. It holds no reading and nobody's id. Nothing that reads, counts, marks or acts on
 * readings looks at it, and ZML_See::queue() takes it over when the photo is to be read after all.
 *
 * A name is ZML_Product_Look's label with `how` = list. Its `tags` are null until they are on the photo, so a run that was
 * cut short is finished by the next press, whatever the list says by then, and also when there is none any more; `own` then says which of them the photo had
 * before, and `off` which tags of an earlier name have yet to come off (tags_put()). The photo's own are never taken off.
 * The list does not have to say how many there are, what size, nor to answer the look's questions: a count of 0 is "not
 * counted", and an answer that was not given is "not sure".
 *
 * @package Zorderz\Media
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZML_Photo_Names {

	/** { until, photos: { what is said of them as JSON (said()), or {"off":true} => fingerprints with a space between } }. Not autoloaded. */
	const OPTION    = 'zml_photo_names';
	const KEY_LEN   = 12;
	const MAX       = 20000;             // photos on a list
	const FILE_MAX  = 3145728;           // a CSV of at most 3 MB
	const NONCE     = 'zml_photo_names';
	const LOCK      = 'zml_photo_names';
	const RUN_S     = 20;                // a press works at most this long; the rest waits for the next press
	const FAILS     = 3;                 // this many photos in a row that could not be tagged: stop, and say so
	const BAD_SHOWN = 8;                 // lines that were left out and are named in the notice

	/** A name a person took off. */
	const CLEARED = '{"how":"cleared"}';

	/** A row with no name on it: none yet, or taken off. The placeholder is CLEARED. */
	const NO_NAME = '( product_label IS NULL OR product_label = %s )';

	/** What the last press did, for its notice (this request only). */
	public static $did = array();

	/** @var array<string,true>|null the list's fingerprints that a photo in Media has, as to_name() found them last; null: not looked for */
	private static $met = null;

	/* ── The list ─────────────────────────────────────────────────────────────────────────────────── */

	/** A stored file's fingerprint, of its path inside the uploads folder. */
	public static function key_of( string $rel ): string {
		return '' === $rel ? '' : substr( sha1( $rel ), 0, self::KEY_LEN );
	}

	/**
	 * The fingerprints a stored file may be listed under: its own path's, and, for one WordPress made smaller or turned
	 * ("porch-scaled.jpg"), that of the file it was made from, which stays beside it under its name. PURE.
	 */
	public static function keys_of( string $rel ): array {
		return array_values( array_unique( array( self::key_of( $rel ), self::key_of( (string) preg_replace( '/-(?:scaled|rotated)(\.[A-Za-z0-9]+)\z/', '$1', $rel ) ) ) ) );
	}

	/** A photo as a list names it: a fingerprint, a path inside uploads, or an address there. '' for none of them. PURE. */
	public static function photo_key( $v ): string {
		$v = is_string( $v ) ? trim( $v ) : '';
		if ( preg_match( '/\A[0-9a-f]{' . self::KEY_LEN . ',40}\z/i', $v ) ) {
			return strtolower( substr( $v, 0, self::KEY_LEN ) );
		}
		if ( preg_match( '#/uploads/(?:sites/\d+/)?(.+)\z#', $v, $m ) ) {
			$v = $m[1];
		}
		$v = ltrim( str_replace( '\\', '/', $v ), '/' );
		return 1 === preg_match( '#\A[^\x00-\x1f]{1,400}\.[A-Za-z0-9]{2,5}\z#u', $v ) ? self::key_of( $v ) : '';
	}

	/** A day or a moment as kept (site time); a day alone counts to its end. '' for anything else. PURE. */
	private static function moment( $v ): string {
		$v = is_scalar( $v ) ? trim( (string) $v ) : '';
		if ( ! preg_match( '/\A(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}:\d{2}:\d{2}))?\z/', $v, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		return "{$m[1]}-{$m[2]}-{$m[3]} " . ( $m[4] ?? '23:59:59' );
	}

	/** An entry of a closed list, by its key or by its label as it is on screen; '' when it is neither. PURE. */
	private static function pick( $v, array $rows ): string {
		$v = is_bool( $v ) ? ( $v ? 'yes' : 'no' ) : ( is_scalar( $v ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $v ) ) : '' );
		if ( '' === $v ) {
			return '';
		}
		foreach ( $rows as $key => $label ) {
			if ( (string) $key === $v ) {
				return (string) $key;
			}
		}
		foreach ( $rows as $key => $label ) {
			if ( mb_strtolower( (string) $label ) === mb_strtolower( $v ) || strtolower( (string) $key ) === strtolower( $v ) ) {
				return (string) $key;
			}
		}
		return '';
	}

	/**
	 * What a list says of one photo, as the label it makes. A sentence instead when it cannot be used. PURE for a given $look.
	 *
	 * @param array $e { kind, count, also: a list, answers: { question => answer }, size }: keys or labels. The kind `off`,
	 *                 where the business has none of that name: the label { off: true }.
	 * @param string $had A size that was kept before, which stands also when the business has narrowed its sizes since.
	 * @return array|string
	 */
	public static function label_of( array $e, array $look, string $had = '' ) {
		$kinds = array_column( $look['kinds'], 'label', 'key' );
		$kind  = self::pick( $e['kind'] ?? '', $kinds + array( 'none' => $look['none'], 'off' => 'off' ) );
		if ( 'off' === $kind && ! isset( $kinds['off'] ) ) {
			return array( 'off' => true );
		}
		if ( '' === $kind ) {
			/* translators: %s: what somebody wrote. */
			return sprintf( __( 'There is no kind called "%s".', 'zorderz' ), is_scalar( $e['kind'] ?? '' ) ? mb_substr( trim( (string) ( $e['kind'] ?? '' ) ), 0, 40 ) : '' );
		}
		$count = $e['count'] ?? '';
		$count = is_scalar( $count ) ? trim( (string) $count ) : 'x';
		if ( '' !== $count && ( ! preg_match( '/\A\d{1,2}\z/', $count ) || (int) $count > ZML_Product_Look::COUNT_MAX ) ) {
			/* translators: %d: the highest count. */
			return sprintf( __( 'A count is a whole number up to %d.', 'zorderz' ), ZML_Product_Look::COUNT_MAX );
		}
		$size = ZML_Photo_Size::read( $e['size'] ?? '', $look, $had );
		if ( null === $size ) {
			return ( is_scalar( $e['size'] ) ? '"' . mb_substr( (string) $e['size'], 0, 40 ) . '": ' : '' ) . ZML_Photo_Size::say( $look );
		}
		$also = array();
		foreach ( (array) ( $e['also'] ?? array() ) as $k ) {
			$x = self::pick( $k, $kinds );
			if ( '' === $x ) {
				/* translators: %s: what somebody wrote. */
				return sprintf( __( 'There is no kind called "%s".', 'zorderz' ), is_scalar( $k ) ? mb_substr( (string) $k, 0, 40 ) : '' );
			}
			$also[ $x ] = $x;
		}
		$answers = array();
		$given   = (array) ( $e['answers'] ?? array() );
		foreach ( $look['questions'] as $q ) {
			if ( ! $q['person'] ) {
				continue;
			}
			$a = $given[ $q['key'] ] ?? '';
			$x = self::answer( $a, $q );
			if ( '' === $x ) {
				/* translators: 1: a question about a photo, 2: what somebody wrote. */
				return sprintf( __( '%1$s: "%2$s" is not one of its answers.', 'zorderz' ), $q['label'], is_scalar( $a ) ? mb_substr( (string) $a, 0, 40 ) : '' );
			}
			$answers[ $q['key'] ] = $x;
		}
		$label = ZML_Product_Look::label_from( array( 'main_kind' => $kind, 'count' => 'none' === $kind ? 0 : max( 1, (int) $count ), 'answers' => $answers, 'kinds_also' => array_slice( array_values( $also ), 0, ZML_Product_Look::SEEN_MAX ), 'size' => $size ), $look, $size );
		if ( null === $label ) {
			return __( 'It is not on the lists.', 'zorderz' );
		}
		$label['count'] = 'none' === $kind ? 0 : (int) $count;
		return $label;
	}

	/** One answer, by its key or its label; `not_sure` for an empty one, '' for one that is off the question's list. PURE. */
	private static function answer( $a, array $q ): string {
		return '' === $a || null === $a ? 'not_sure' : self::pick( $a, array_column( $q['options'], 'label', 'key' ) + array( 'none' => 'none', 'not_sure' => __( 'Not sure', 'zorderz' ) ) );
	}

	/** What a list says of a photo and nothing else: its label without what the entry has no word on. PURE for a given $look. */
	private static function said( array $label, array $e, array $look ): array {
		if ( isset( $label['off'] ) || 'none' === $label['main_kind'] ) {
			return array_intersect_key( $label, array( 'off' => 1, 'main_kind' => 1 ) );
		}
		$out = array( 'main_kind' => $label['main_kind'] );
		if ( array_key_exists( 'count', $e ) ) {
			$out['count'] = $label['count'];
		}
		foreach ( $look['questions'] as $q ) {
			if ( $q['person'] && array_key_exists( $q['key'], (array) ( $e['answers'] ?? array() ) ) ) {
				$out['answers'][ $q['key'] ] = self::answer( $e['answers'][ $q['key'] ], $q );   // as it was said: whether it applies hangs on the others
			}
		}
		if ( array_key_exists( 'also', $e ) ) {
			$out['kinds_also'] = $label['kinds_also'];
		}
		if ( array_key_exists( 'size', $e ) ) {
			$out['size'] = $label['size'] ?? '';
		}
		return $out;
	}

	/** A label, or what a list says of a photo, as an entry again: only what stands in it. */
	private static function entry( array $l ): array {
		if ( ! empty( $l['off'] ) && ! isset( $l['main_kind'] ) ) {
			return array( 'kind' => 'off' );
		}
		return array( 'kind' => $l['main_kind'] ?? '', 'answers' => (array) ( $l['answers'] ?? array() ) )
			+ ( isset( $l['count'] ) ? array( 'count' => $l['count'] > 0 ? (int) $l['count'] : '' ) : array() )
			+ ( isset( $l['kinds_also'] ) ? array( 'also' => (array) $l['kinds_also'] ) : array() )
			+ ( isset( $l['size'] ) ? array( 'size' => $l['size'] ) : array() );
	}

	/** A label as it was kept, held to the kinds, answers and unit as they are now; a sentence when that cannot be. */
	private static function again( ?array $l, array $look ) {
		return self::label_of( self::entry( (array) $l ), $look, (string) ( $l['size'] ?? '' ) );
	}

	/**
	 * What a list says of a photo, as the photo's label: what it has no word on stays as an earlier list's name on the photo has
	 * it. After "none in this photo" nothing is known, so nothing stays; nor does an answer or a kind that has left the lists since.
	 */
	private static function over( array $said, ?array $was, array $look ): array {
		$e = self::entry( $said );
		if ( 'list' === ( $was['how'] ?? '' ) && ! in_array( $was['main_kind'] ?? 'none', array( 'none', '' ), true ) && 'off' !== $e['kind'] ) {
			$old = self::entry( $was );
			$mine = $e['answers'];
			foreach ( $look['questions'] as $q ) {
				if ( $q['person'] && ! isset( $mine[ $q['key'] ] ) && isset( $old['answers'][ $q['key'] ] ) && '' !== self::answer( $old['answers'][ $q['key'] ], $q ) ) {
					$e['answers'][ $q['key'] ] = $old['answers'][ $q['key'] ];
				}
			}
			foreach ( $look['questions'] as $q ) {   // "does not apply" was no answer to a question that does now
				if ( 'none' === ( $e['answers'][ $q['key'] ] ?? '' ) && ! isset( $mine[ $q['key'] ] ) && self::applies( $q, $e['answers'] ) && ! self::applies( $q, $old['answers'] ) ) {
					$e['answers'][ $q['key'] ] = 'not_sure';
				}
			}
			$old['also'] = array_values( array_intersect( $old['also'] ?? array(), array_column( $look['kinds'], 'key' ) ) );
			$old['size'] = (string) ZML_Photo_Size::read( $old['size'] ?? '', $look, (string) ( $old['size'] ?? '' ) );
			$e          += $old;
		}
		$label = self::label_of( $e, $look, (string) ( $e['size'] ?? '' ) );
		return is_array( $label ) ? $label : array( 'off' => true );   // not to be had: kept() has held the list to the same lists
	}

	/** Do the answers beside it make this question one that applies? */
	private static function applies( array $q, array $answers ): bool {
		foreach ( $q['when'] as $other => $list ) {
			if ( isset( $answers[ $other ] ) && ! in_array( $answers[ $other ], $list, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A list from its rows, held to the business's own kinds: { until, photos }, or null when nothing of it can be used. A photo
	 * named twice keeps its first name. PURE for a given $look.
	 *
	 * @param array[] $rows Each: { at: where it stands, photo, kind, count, also, answers, size }, and the last four only where the
	 *                      list has a word on them.
	 * @param array   $bad  Receives [ where, why ] for every row left out.
	 */
	public static function build( array $rows, string $until, array $look, array &$bad = array() ): ?array {
		$by   = array();
		$have = array();
		foreach ( $rows as $r ) {
			$k = self::photo_key( $r['photo'] ?? '' );
			if ( '' === $k ) {
				$bad[] = array( (string) $r['at'], __( 'It names no photo: a path like 2026/03/porch.jpg, or its fingerprint.', 'zorderz' ) );
				continue;
			}
			if ( isset( $have[ $k ] ) ) {
				$bad[] = array( (string) $r['at'], __( 'This photo is on the list already.', 'zorderz' ) );
				continue;
			}
			$label = self::label_of( $r, $look );
			if ( is_string( $label ) ) {
				$bad[] = array( (string) $r['at'], $label );
				continue;
			}
			if ( count( $have ) >= self::MAX ) {
				/* translators: %d: how many photos a list may name. */
				$bad[] = array( (string) $r['at'], sprintf( __( 'Only the first %d photos are taken.', 'zorderz' ), self::MAX ) );
				break;
			}
			$have[ $k ]                                = true;
			$by[ (string) wp_json_encode( self::said( $label, $r, $look ) ) ][] = $k;
		}
		$until = self::moment( $until );
		return $by && '' !== $until ? array( 'until' => $until, 'photos' => array_map( static function ( $l ) { return implode( ' ', $l ); }, $by ) ) : null;
	}

	/**
	 * A CSV: its first line names the columns. `photo` and `kind` are needed; `count`, `also` (other kinds, with ; or | between),
	 * `size`, and one column for each question, by its key or its label, may be there; where a question goes by the name of
	 * size, that column is the question's. Commas, semicolons or tabs.
	 *
	 * @param array $lines Receives where each photo stands: fingerprint => [ "Line 3", as it is written there ]. For the notice of
	 *                     this very press, and kept nowhere.
	 * @return array{list:?array,bad:array,error:string}
	 */
	public static function from_csv( string $text, string $until, ?array $look = null, array &$lines = array() ): array {
		$look = null === $look ? ZML_Product_Look::look() : $look;
		$out  = array( 'list' => null, 'bad' => array(), 'error' => '' );
		$text = (string) preg_replace( '/\A\xEF\xBB\xBF/', '', $text );
		if ( '' === trim( $text ) || ! mb_check_encoding( $text, 'UTF-8' ) ) {
			$out['error'] = __( 'The file is empty, or not a CSV in UTF-8.', 'zorderz' );
			return $out;
		}
		$first = (string) strtok( $text, "\r\n" );
		$sep   = ',';
		foreach ( array( ';', "\t" ) as $s ) {
			$sep = substr_count( $first, $s ) > substr_count( $first, $sep ) ? $s : $sep;
		}
		$fh = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- memory, not a file
		fwrite( $fh, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- as above
		rewind( $fh );
		$known = array( 'photo' => 'photo', 'file' => 'photo', 'path' => 'photo', 'fingerprint' => 'photo', 'kind' => 'kind', 'count' => 'count', 'also' => 'also' );
		$cols  = array();
		foreach ( (array) fgetcsv( $fh, 0, $sep, '"', '' ) as $i => $h ) {
			$h = mb_strtolower( trim( (string) $h ) );
			if ( isset( $known[ $h ] ) ) {
				$cols[ $i ] = $known[ $h ];
				continue;
			}
			foreach ( $look['questions'] as $q ) {
				if ( $q['person'] && ( $h === $q['key'] || mb_strtolower( $q['label'] ) === $h ) ) {
					$cols[ $i ] = 'q:' . $q['key'];
				}
			}
			if ( 'size' === $h && ! isset( $cols[ $i ] ) ) {
				$cols[ $i ] = 'size';
			}
		}
		if ( ! in_array( 'photo', $cols, true ) || ! in_array( 'kind', $cols, true ) ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- as above
			$out['error'] = __( 'The first line has to name the columns, and among them photo and kind.', 'zorderz' );
			return $out;
		}
		$rows = array();
		for ( $n = 2; false !== ( $line = fgetcsv( $fh, 0, $sep, '"', '' ) ); $n++ ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- the usual way to read one
			if ( array( null ) === $line || '' === trim( implode( '', array_map( 'strval', $line ) ) ) ) {
				continue;
			}
			/* translators: %d: a line of a file. */
			$r = array( 'at' => sprintf( __( 'Line %d', 'zorderz' ), $n ), 'photo' => '', 'kind' => '', 'answers' => array() );
			foreach ( $cols as $i => $c ) {
				$v = trim( (string) ( $line[ $i ] ?? '' ) );
				if ( 0 === strpos( $c, 'q:' ) ) {
					$r['answers'][ substr( $c, 2 ) ] = $v;
				} else {
					$r[ $c ] = 'also' === $c ? array_values( array_filter( array_map( 'trim', (array) preg_split( '/[;|]/', $v ) ), 'strlen' ) ) : $v;
				}
			}
			$rows[] = $r;
			$lines += array( self::photo_key( $r['photo'] ) => array( $r['at'], $r['photo'] ) );
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- as above
		$out['list'] = self::build( $rows, $until, $look, $out['bad'] );
		if ( null === $out['list'] ) {
			$out['error'] = __( 'No line of the file could be used.', 'zorderz' );
		}
		return $out;
	}

	/**
	 * A pack's block { until, list: [ { kind, count, also, answers, size, photos: [ … ] } ] } as a list to keep; null when there is
	 * none. PURE for a given $look.
	 *
	 * @param array $bad Receives [ path, why ] for every entry left out.
	 */
	public static function from_pack( $raw, array $look, array &$bad = array() ): ?array {
		if ( null === $raw || '' === $raw || array() === $raw ) {
			return null;
		}
		$until = is_array( $raw ) ? self::moment( $raw['until'] ?? '' ) : '';
		if ( '' === $until || ! is_array( $raw['list'] ?? null ) ) {
			$bad[] = array( '.names', __( 'It needs "until", the day the list was made (2026-03-31), and "list".', 'zorderz' ) );
			return null;
		}
		if ( ! $look['kinds'] ) {
			$bad[] = array( '.names', __( 'Names are the business\'s own kinds, and none are listed.', 'zorderz' ) );
			return null;
		}
		$rows = array();
		foreach ( array_values( $raw['list'] ) as $i => $e ) {
			$at = '.names.list #' . ( $i + 1 );
			$e  = is_array( $e ) ? $e : array();
			if ( ! is_array( $e['photos'] ?? null ) || ! $e['photos'] ) {
				$bad[] = array( $at, __( 'It needs "photos", a list of paths or fingerprints.', 'zorderz' ) );
				continue;
			}
			foreach ( $e['photos'] as $p ) {
				$rows[] = array( 'at' => $at, 'photo' => is_scalar( $p ) ? (string) $p : '', 'kind' => $e['kind'] ?? '', 'answers' => is_array( $e['answers'] ?? null ) ? $e['answers'] : array() ) + ( array_key_exists( 'also', $e ) ? array( 'also' => (array) $e['also'] ) : array() ) + array_map( static function ( $v ) { return $v ?? ''; }, array_intersect_key( $e, array( 'count' => 1, 'size' => 1 ) ) );
			}
		}
		$said = array();
		$list = self::build( $rows, $until, $look, $said );
		foreach ( $said as $s ) {
			$bad[ $s[0] . '|' . $s[1] ] = $s;   // one entry can name a thousand photos: said once
		}
		$bad = array_values( $bad );
		return $list;
	}

	/** The list in use: { until, names: fingerprint => said(), or { off: true } }, held to the kinds as they are now; null when there is none. */
	public static function kept(): ?array {
		static $memo = null;
		$raw  = get_option( self::OPTION, array() );
		$look = ZML_Product_Look::look();
		$unit = ZML_Photo_Size::unit( $look );
		if ( null !== $memo && $memo[0] === $raw && $memo[1] === $look && $memo[2] === $unit ) {
			return $memo[3];
		}
		$out = null;
		if ( is_array( $raw ) && '' !== self::moment( $raw['until'] ?? '' ) && is_array( $raw['photos'] ?? null ) && $look['kinds'] ) {
			$names = array();
			foreach ( $raw['photos'] as $json => $keys ) {
				$l = json_decode( (string) $json, true );
				$x = is_array( $l ) ? self::again( $l, $look ) : '';
				if ( ! is_array( $x ) ) {
					continue;   // a kind that has left the lists since is put on no photo
				}
				$l = self::said( $x, self::entry( $l ), $look );
				foreach ( explode( ' ', (string) $keys ) as $k ) {
					if ( 1 === preg_match( '/\A[0-9a-f]{' . self::KEY_LEN . '}\z/', $k ) ) {
						$names[ $k ] = $l;
					}
				}
			}
			$out = $names ? array( 'until' => self::moment( $raw['until'] ), 'names' => $names ) : null;
		}
		$memo = array( $raw, $look, $unit, $out );
		return $out;
	}

	/** How many photos a kept list names. */
	private static function size( $list ): int {
		return array_sum( array_map( static function ( $k ) { return substr_count( (string) $k, ' ' ) + 1; }, is_array( $list ) && is_array( $list['photos'] ?? null ) ? $list['photos'] : array() ) );
	}

	/** A kept list in a few words, for a pack's preview. */
	public static function in_short( $list ): string {
		$n = self::size( $list );
		/* translators: 1: how many photos, 2: a day. */
		return $n > 0 ? sprintf( __( '%1$d photos, added up to %2$s', 'zorderz' ), $n, substr( (string) $list['until'], 0, 10 ) ) : '(not set)';
	}

	/** A person's word on a photo takes it off the list. @return bool was it on it? */
	public static function drop( int $att_id ): bool {
		$raw = get_option( self::OPTION, array() );
		$rel = is_array( $raw ) && ! empty( $raw['photos'] ) && is_array( $raw['photos'] ) ? (string) get_post_meta( $att_id, '_wp_attached_file', true ) : '';
		if ( '' === $rel ) {
			return false;
		}
		$was = false;
		foreach ( $raw['photos'] as $json => $keys ) {
			$all  = explode( ' ', (string) $keys );
			$left = array_values( array_diff( $all, self::keys_of( $rel ) ) );
			if ( count( $left ) < count( $all ) ) {
				$was                    = true;
				$raw['photos'][ $json ] = implode( ' ', $left );
			}
		}
		if ( $was ) {
			$raw['photos'] = array_filter( $raw['photos'], 'strlen' );
			update_option( self::OPTION, $raw, false );
		}
		return $was;
	}

	/* ── The photos it names ──────────────────────────────────────────────────────────────────────── */

	/**
	 * The photos in Media that wait for the list's name, one row a photo: { att, mid (its Media row), label (the name, or
	 * { off: true }), row (its reading's id, or 0), state, was (the label kept there), fix (does it replace or take off an
	 * earlier list's name?), what (what that changes, in words) }. A name that was not finished waits whatever the list says of
	 * it now, also nothing, and when there is no list: its tags have to be put right. The fingerprints are worked out here.
	 */
	public static function to_name(): array {
		$list = self::kept();
		$look = ZML_Product_Look::look();
		if ( ! $look['kinds'] || ! ZML_See::table_ready() || ! class_exists( 'ZDZ_User_Media' ) ) {
			return array();
		}
		$out       = array();
		self::$met = array();
		foreach ( null === $list ? array() : self::photos( 'p.post_date <= %s', $list['until'] ) as $r ) {
			$said = null;
			foreach ( self::keys_of( (string) $r['rel'] ) as $k ) {
				$said             = $said ?? $list['names'][ $k ] ?? null;
				self::$met[ $k ] = true;
			}
			if ( null === $said ) {
				continue;
			}
			$was   = ZML_Product_Look::decode( $r['product_label'] );
			$half  = self::unfinished( $was );
			$label = self::over( $said, $was, $look );
			$fix   = $half ? isset( $label['off'] ) || ! empty( $was['off'] ) : self::outdated( $was, $label, $look );
			if ( ! $half && ! $fix && ( null !== $was || isset( $label['off'] ) ) ) {
				continue;   // named as the list says, or a person's word is on it, or there is no name to take off
			}
			if ( ! $half && ! $fix && 'none' === $label['main_kind'] ) {
				$drafted = (string) ( ZML_Product_Look::decode( $r['product'] )['form']['main_kind'] ?? '' );
				if ( 'read' !== $r['state'] || '' === $drafted || 'none' === $drafted ) {
					continue;
				}
			}
			$out[ (int) $r['att'] ] = self::waits( $r, $label, $fix, $look );   // two Media rows of one photo: the newest
		}
		foreach ( self::photos( 's.product_label LIKE %s', ZML_Product_Look::like( '"how":"list","tags":null' ) ) as $r ) {
			$was = ZML_Product_Look::decode( $r['product_label'] );
			if ( self::unfinished( $was ) && ! isset( $out[ (int) $r['att'] ] ) ) {
				$label                  = self::again( $was, $look );
				$label                  = is_array( $label ) ? $label : array( 'off' => true );   // its kind has left the lists since
				$out[ (int) $r['att'] ] = self::waits( $r, $label, isset( $label['off'] ) || ! empty( $was['off'] ), $look );
			}
		}
		return array_values( $out );
	}

	/** The fingerprints of the list that no photo in Media had by the list's day, once to_name() looked; none before. @return string[] */
	private static function gone(): array {
		$list = null === self::$met ? null : self::kept();
		return null === $list ? array() : array_map( 'strval', array_keys( array_diff_key( $list['names'], self::$met ) ) );
	}

	/** Photos in Media with their file's path and their reading: those of one condition, which is written in this class. */
	private static function photos( string $cond, string $arg ): array {
		global $wpdb;
		$m = $wpdb->prefix . ZDZ_User_Media::TABLE;
		$t = ZML_See::table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$m} and {$t} are $wpdb->prefix plus a class constant; {$cond} is one of the two to_name() writes, and holds the placeholder; the other two are WordPress' own tables
		return (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT m.id AS mid, m.wp_attachment_id AS att, f.meta_value AS rel, s.id AS row_id, s.state, s.product, s.product_label
			 FROM {$m} m
			 INNER JOIN {$wpdb->posts} p ON p.ID = m.wp_attachment_id
			 INNER JOIN {$wpdb->postmeta} f ON f.post_id = m.wp_attachment_id AND f.meta_key = '_wp_attached_file'
			 LEFT JOIN {$t} s ON s.media_id = m.wp_attachment_id
			 WHERE m.wp_attachment_id > 0 AND m.media_type = 'photo' AND {$cond} ORDER BY m.id ASC",
			$arg
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** One row of to_name(). */
	private static function waits( array $r, array $label, bool $fix, array $look ): array {
		return array( 'att' => (int) $r['att'], 'mid' => (int) $r['mid'], 'label' => $label, 'row' => (int) $r['row_id'], 'state' => (string) $r['state'], 'was' => $r['product_label'], 'fix' => $fix, 'what' => $fix ? self::changes( $label, (array) ZML_Product_Look::decode( $r['product_label'] ), $look ) : array() );
	}

	/** What a corrected name changes, in words, for the page. */
	private static function changes( array $label, array $was, array $look ): array {
		if ( isset( $label['off'] ) ) {
			return array( __( 'names taken off', 'zorderz' ) );
		}
		if ( self::unfinished( $was ) ) {
			return array( __( 'tags to finish', 'zorderz' ) );
		}
		$old  = self::again( $was, $look );
		$old  = is_array( $old ) ? $old : array();
		$kind = ( $old['main_kind'] ?? '' ) !== $label['main_kind'] ? array( __( 'the kind', 'zorderz' ) ) : array();
		if ( ! $old || in_array( 'none', array( $old['main_kind'], $label['main_kind'] ), true ) ) {
			return $kind;
		}
		$out = $kind;
		foreach ( array( 'count' => __( 'how many', 'zorderz' ), 'kinds_also' => __( 'the other kinds', 'zorderz' ), 'size' => __( 'the size', 'zorderz' ) ) as $k => $word ) {
			if ( ( $old[ $k ] ?? '' ) !== ( $label[ $k ] ?? '' ) ) {
				$out[] = $word;
			}
		}
		foreach ( $look['questions'] as $q ) {
			if ( ( $old['answers'][ $q['key'] ] ?? '' ) !== ( $label['answers'][ $q['key'] ] ?? '' ) ) {
				$out[] = $q['label'];
			}
		}
		return $out;
	}

	/**
	 * How many photos wait: { new: for a name, fix: for a corrected one or to lose theirs, what: { what that changes, in words
	 * => on how many } }. $ready: is there a table?
	 */
	public static function waiting( bool $ready = true ): array {
		$all  = $ready && ZML_Product_Look::look()['kinds'] ? self::to_name() : array();
		$fix  = count( array_filter( array_column( $all, 'fix' ) ) );
		$what = array();
		foreach ( array_column( $all, 'what' ) as $words ) {
			foreach ( $words as $w ) {
				$what[ $w ] = ( $what[ $w ] ?? 0 ) + 1;
			}
		}
		return array( 'new' => count( $all ) - $fix, 'fix' => $fix, 'what' => $what );
	}

	/** Does the list say otherwise of a photo than the name an earlier list put on it? Never of a person's word. */
	private static function outdated( ?array $was, array $label, array $look ): bool {
		return 'list' === ( $was['how'] ?? '' ) && isset( $was['main_kind'] ) && ( isset( $label['off'] ) || self::again( $was, $look ) !== $label );
	}

	/** A name whose tags were not finished: the run that put it on was cut short. */
	public static function unfinished( ?array $l ): bool {
		return null !== $l && 'list' === ( $l['how'] ?? '' ) && array_key_exists( 'tags', $l ) && null === $l['tags'];
	}

	/**
	 * The tags a name of a list put on a photo, or may have when its run was cut short, and then those of the name before it
	 * that were to come off: never one the photo had before.
	 */
	public static function tags_put( ?array $l ): array {
		return self::unfinished( $l ) ? array_values( array_unique( array_merge( array_diff( ZML_Product_Look::tags_for( $l ), (array) ( $l['own'] ?? array() ) ), (array) ( $l['off'] ?? array() ) ) ) ) : array_values( (array) ( $l['tags'] ?? array() ) );
	}

	/** Those of these tags that a photo has already, in whatever letters. */
	private static function had( int $mid, array $tags ): array {
		global $wpdb;
		$meta = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT meta_json FROM ' . $wpdb->prefix . ZDZ_User_Media::TABLE . ' WHERE id = %d', $mid ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $wpdb->prefix and a class constant
		$has  = is_array( $meta['tags'] ?? null ) ? array_map( 'strtolower', array_filter( $meta['tags'], 'is_string' ) ) : array();
		return array_values( array_filter( $tags, static function ( $t ) use ( $has ) { return in_array( strtolower( $t ), $has, true ); } ) );
	}

	/** One press at a time over the whole site: the database's own lock, gone by itself when the run ends or dies. */
	private static function lock( bool $take ): bool {
		global $wpdb;
		$n = substr( $wpdb->prefix . self::LOCK . '_' . substr( md5( defined( 'DB_NAME' ) ? DB_NAME : '' ), 0, 8 ), 0, 64 );
		return $take ? 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $n ) ) : (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $n ) );
	}

	/** Tags on and off one photo by the theme's own road. @return string[]|null those it really put on; null: it could not */
	private static function tag( int $mid, array $add, array $off, int $by ): ?array {
		$r = ZDZ_User_Media::apply_tags( $mid, $add, $off, $by, __( 'Name from your photo list (Photo reader)', 'zorderz' ) );
		return is_array( $r ) ? array_values( array_intersect( $add, array_map( 'strval', (array) ( $r['added'] ?? array() ) ) ) ) : null;
	}

	/**
	 * Put the names on: each photo's label, then its tags. Goes on where the last press stopped. In place of an earlier
	 * list's name: its tags come off in the same step, and stand in the unfinished label until they have.
	 *
	 * @return array{did:string,named:int,left:int,failed:bool} did: 'put', or 'busy' when another press is at it
	 */
	public static function put( int $by, float $budget = self::RUN_S ): array {
		$out = array( 'did' => 'put', 'named' => 0, 'left' => 0, 'failed' => false );
		if ( ! ZML_See::table_ready() ) {
			return $out;
		}
		if ( ! self::lock( true ) ) {
			return array( 'did' => 'busy' ) + $out;
		}
		global $wpdb;
		$t    = ZML_See::table();
		$t0   = microtime( true );
		$bad  = 0;
		$todo = self::to_name();
		foreach ( $todo as $i => $c ) {
			if ( $bad >= self::FAILS || ( $i > 0 && microtime( true ) - $t0 > $budget ) ) {
				break;
			}
			if ( isset( $c['label']['off'] ) ) {
				if ( self::take_off( array( 'id' => $c['row'], 'media_id' => $c['att'], 'state' => $c['state'], 'product_label' => $c['was'] ), $by ) ) {
					$bad = 0;
					$out['named']++;
				} else {
					$bad++;
					$out['failed'] = true;
				}
				continue;
			}
			$was   = ZML_Product_Look::decode( $c['was'] );
			$again = self::unfinished( $was );
			$put   = self::tags_put( $was );
			$want  = ZML_Product_Look::tags_for( $c['label'] );
			$own   = array_values( array_diff( self::had( $c['mid'], $want ), $put ) );
			$off   = array_values( array_diff( $put, $want ) );
			$label = $c['label'] + array( 'how' => 'list', 'tags' => null ) + ( $own ? array( 'own' => $own ) : array() ) + ( $off ? array( 'off' => $off ) : array() );
			$first = (string) wp_json_encode( $label );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant ZML_See::TABLE
			if ( $c['row'] > 0 ) {
				$id = $c['row'];
				$n  = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET product_label = %s, product_at = %s WHERE id = %d AND ( product_label IS NULL OR product_label = %s )", $first, ZML_See::stamp(), $id, (string) $c['was'] ) );
				if ( ! $n && ( ! $again || $first !== (string) $wpdb->get_var( $wpdb->prepare( "SELECT product_label FROM {$t} WHERE id = %d", $id ) ) ) ) {
					continue;   // a person's word came in between
				}
			} else {
				$n  = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$t} ( media_id, user_id, source, queued_at, tries, state, product_label, product_at ) VALUES ( %d, 0, 'list', %s, 0, 'named', %s, %s )", $c['att'], ZML_See::stamp(), $first, ZML_See::stamp() ) );
				$id = $n ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE media_id = %d", $c['att'] ) ) : 0;
				if ( $id <= 0 ) {
					continue;   // queued this very moment: the next press names it
				}
			}
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$add = $again ? $want : array_values( array_diff( $want, $put ) );
			$got = $add || $off ? self::tag( $c['mid'], $add, $off, $by ) : array();
			if ( null === $got ) {
				$bad++;   // its label stays unfinished, so the next press tries this photo again
				$out['failed'] = true;
				continue;
			}
			$bad           = 0;
			$label['tags'] = array_values( $again ? array_diff( $want, $own ) : array_merge( array_intersect( $put, $want ), $got ) );   // a run that was cut short here had put them on itself
			unset( $label['own'], $label['off'] );
			if ( ! $wpdb->update( $t, array( 'product_label' => wp_json_encode( $label ) ), array( 'id' => $id, 'product_label' => $first ) ) ) {
				// Never over a person's word: it came while the tags went on. So those it does not ask for go again.
				$theirs = ZML_Product_Look::decode( $wpdb->get_var( $wpdb->prepare( "SELECT product_label FROM {$t} WHERE id = %d", $id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
				$over   = array_values( array_diff( $label['tags'], ZML_Product_Look::tags_for( (array) $theirs ) ) );
				if ( $over ) {
					self::tag( $c['mid'], array(), $over, $by );
				}
				continue;
			}
			$out['named']++;
		}
		$out['left'] = count( $todo ) - $out['named'];
		self::lock( false );
		if ( $out['named'] > 0 ) {
			ZML_See::ensure_daily();   // the rows made here go after 13 months too
		}
		return $out;
	}

	/**
	 * Take the names off again: their tags off the photos, their labels away, and with them the rows made only for a name.
	 * Never a label a person saved.
	 *
	 * @return array{did:string,named:int,left:int,failed:bool}
	 */
	public static function off( int $by, float $budget = self::RUN_S ): array {
		$out = array( 'did' => 'off', 'named' => 0, 'left' => 0, 'failed' => false );
		if ( ! ZML_See::table_ready() ) {
			return $out;
		}
		if ( ! self::lock( true ) ) {
			return array( 'did' => 'busy' ) + $out;
		}
		global $wpdb;
		$t    = ZML_See::table();
		$t0   = microtime( true );
		$bad  = 0;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, media_id, state, product_label FROM {$t} WHERE product_label LIKE %s ORDER BY id ASC", ZML_Product_Look::like( '"how":"list"' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant ZML_See::TABLE
		foreach ( $rows as $i => $r ) {
			if ( $bad >= self::FAILS || ( $i > 0 && microtime( true ) - $t0 > $budget ) ) {
				break;
			}
			if ( ! self::take_off( $r, $by ) ) {
				$bad++;
				$out['failed'] = true;
				continue;
			}
			$bad = 0;
			$out['named']++;
		}
		$out['left'] = count( $rows ) - $out['named'];
		self::lock( false );
		return $out;
	}

	/** One name of a list off again: its tags, then its label, or the row made only for it. @return bool false: the photo could not be changed */
	private static function take_off( array $r, int $by ): bool {
		global $wpdb;
		$t   = ZML_See::table();
		$off = self::tags_put( ZML_Product_Look::decode( $r['product_label'] ) );
		$mid = $off ? ZML_See::media_row( (int) $r['media_id'] ) : 0;   // gone from Media: nothing to take off
		if ( $mid > 0 && null === self::tag( $mid, array(), $off, $by ) ) {
			return false;
		}
		if ( 'named' === $r['state'] ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE id = %d AND state = 'named' AND product_label = %s", (int) $r['id'], $r['product_label'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant ZML_See::TABLE
		} else {
			$wpdb->update( $t, array( 'product_label' => null, 'product_at' => null ), array( 'id' => (int) $r['id'], 'product_label' => $r['product_label'] ) );
		}
		return true;
	}

	/* ── The page ─────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * A press: a list taken, a list thrown away, the names on, or off. Its nonce and the capability are checked here.
	 *
	 * @param array $p     The request's fields.
	 * @param array $files Its files ($_FILES).
	 * @return string the notice
	 */
	public static function handle_post( array $p, array $files = array() ): string {
		$nonce = is_string( $p['_zml_names'] ?? null ) ? $p['_zml_names'] : '';
		$do    = $p['zml_names'] ?? null;
		if ( ! current_user_can( ZML_See::CAP ) || '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE ) || ! in_array( $do, array( 'take', 'forget', 'put', 'off' ), true ) || ! ZML_Product_Look::look()['kinds'] ) {
			return 'refused';
		}
		if ( 'put' === $do || 'off' === $do ) {
			self::$did = 'put' === $do ? self::put( get_current_user_id() ) : self::off( get_current_user_id() );
			return 'names';
		}
		if ( 'forget' === $do ) {
			delete_option( self::OPTION );
			self::$did = array( 'did' => 'forgot' );
			return 'names';
		}
		$f = $files['names_file'] ?? null;
		$n = is_array( $f ) && is_string( $f['tmp_name'] ?? null ) ? $f['tmp_name'] : '';
		if ( '' === $n || UPLOAD_ERR_OK !== (int) ( $f['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_uploaded_file( $n ) || (int) filesize( $n ) > self::FILE_MAX ) {
			self::$did = array( 'did' => 'took', 'error' => __( 'Choose a CSV file of at most 3 MB.', 'zorderz' ) );
			return 'names';
		}
		self::take( (string) file_get_contents( $n ), is_string( $p['until'] ?? null ) ? sanitize_text_field( wp_unslash( $p['until'] ) ) : '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the file of this request
		return 'names';
	}

	/** Keep a CSV's list. $until: the day it was made; today when that is left out or lies ahead. */
	public static function take( string $csv, string $until = '' ): void {
		$now       = (string) current_time( 'mysql' );
		$until     = self::moment( $until );
		$lines     = array();
		$got       = self::from_csv( $csv, '' === $until || $until > $now ? $now : $until, null, $lines );
		self::$did = array( 'did' => 'took', 'error' => $got['error'], 'bad' => $got['bad'], 'photos' => 0 );
		if ( null !== $got['list'] ) {
			update_option( self::OPTION, $got['list'], false );
			self::$did['photos'] = self::size( $got['list'] );
			self::$did['todo']   = count( self::to_name() );
			self::$did['until']  = substr( $got['list']['until'], 0, 10 );
			self::$did['gone']   = array_values( array_intersect_key( $lines, array_flip( self::gone() ) ) );
		}
	}

	public static function notice_html(): string {
		$d    = self::$did + array( 'did' => '', 'named' => 0, 'left' => 0, 'failed' => false, 'error' => '', 'bad' => array(), 'photos' => 0, 'todo' => 0, 'until' => '', 'gone' => array() );
		$some = static function ( array $rows ): string {   // where in the file, and what: the first few
			$h = '';
			foreach ( array_slice( $rows, 0, self::BAD_SHOWN ) as $b ) {
				$h .= '<li>' . esc_html( $b[0] . ': ' . $b[1] ) . '</li>';
			}
			$n = count( $rows ) - self::BAD_SHOWN;
			/* translators: %d: how many more. */
			return $n > 0 ? $h . '<li>' . esc_html( sprintf( __( 'and %d more', 'zorderz' ), $n ) ) . '</li>' : $h;
		};
		$kind = 'success';
		$more = '';
		if ( 'busy' === $d['did'] ) {
			$kind = 'warning';
			$say  = __( 'The names are being put on or taken off right now, from another press. Look again in a minute.', 'zorderz' );
		} elseif ( 'forgot' === $d['did'] ) {
			$say = __( 'The list is gone. Names that are on photos stay there.', 'zorderz' );
		} elseif ( 'took' === $d['did'] ) {
			$kind = '' !== $d['error'] ? 'error' : ( $d['bad'] || $d['gone'] ? 'warning' : 'success' );
			/* translators: %d: how many photos. */
			$say = '' !== $d['error'] ? $d['error'] . ' ' . __( 'Nothing was changed.', 'zorderz' ) : sprintf( _n( 'The list was taken: it names %d photo.', 'The list was taken: it names %d photos.', $d['photos'], 'zorderz' ), $d['photos'] )
				. ' ' . ( $d['todo'] > 0 ? __( 'Nothing is on a photo yet: press "Put the names on".', 'zorderz' ) : __( 'None of them waits for its name.', 'zorderz' ) );   // the button is there only for one that waits
			if ( $d['gone'] ) {
				/* translators: 1: a day, 2: how many photos. */
				$say  .= ' ' . sprintf( __( 'Not in Media by %1$s: %2$d.', 'zorderz' ), $d['until'], count( $d['gone'] ) );
				$more .= $some( $d['gone'] );
			}
			if ( $d['bad'] ) {
				/* translators: %d: how many lines. */
				$say  .= ' ' . sprintf( __( 'Left out: %d.', 'zorderz' ), count( $d['bad'] ) );
				$more .= $some( $d['bad'] );
			}
		} else {
			/* translators: %d: how many photos. */
			$say  = sprintf( 'put' === $d['did'] ? __( 'Names put on: %d.', 'zorderz' ) : __( 'Names taken off: %d.', 'zorderz' ), (int) $d['named'] );
			$kind = $d['failed'] ? 'error' : ( $d['left'] > 0 ? 'warning' : 'success' );
			$say .= $d['failed'] ? ' ' . __( 'Some photos could not be tagged.', 'zorderz' ) : '';
			/* translators: %d: how many photos. */
			$say .= $d['left'] > 0 ? ' ' . sprintf( __( 'Left: %d. Press the button again to go on.', 'zorderz' ), (int) $d['left'] ) : '';
		}
		return '<div class="notice notice-' . esc_attr( $kind ) . '"><p>' . esc_html( $say ) . '</p>' . ( '' !== $more ? '<ul style="list-style:disc;margin-left:1.5em">' . $more . '</ul>' : '' ) . '</div>';
	}

	/** At the top of the page, while photos wait for a name of the list: how many, and where to go. '' when none do. @param array $wait waiting() */
	public static function waiting_html( array $wait ): string {
		$n   = $wait['new'] + $wait['fix'];
		/* translators: %d: how many photos. */
		$say = $wait['fix'] > 0 ? _n( '%d photo in Media can get its name, or a corrected one, from your list now.', '%d photos in Media can get their name, or a corrected one, from your list now.', $n, 'zorderz' )
			/* translators: %d: how many photos. */
			: _n( '%d photo in Media can get its name from your list now.', '%d photos in Media can get their name from your list now.', $n, 'zorderz' );
		return $n > 0 ? '<div class="notice notice-info"><p>' . esc_html( sprintf( $say, $n ) ) . ' <a href="#names">' . esc_html__( 'Go to the names', 'zorderz' ) . '</a></p></div>' : '';
	}

	/**
	 * The part of the product look's section about photos that are in Media already.
	 *
	 * @param array $wait Photos waiting for a name, and for a corrected one: waiting().
	 * @param int   $on   Names of a list that are on photos.
	 */
	public static function html( array $look, array $wait, int $on ): string {
		$todo = $wait['new'] + $wait['fix'];
		$list = self::kept();
		$form = '<form method="post"%s>' . wp_nonce_field( self::NONCE, '_zml_names', true, false );
		$h    = '<h3 id="names">' . esc_html__( 'Names for the photos already in Media', 'zorderz' ) . '</h3><p>' . esc_html__( 'If somebody has looked through your older photos, their list can name them here. A name is the label below and the photo\'s tags in Media. A label a person saved or cleared is left as it is.', 'zorderz' ) . '</p>';
		if ( null !== $list || $on > 0 ) {
			$h .= sprintf( $form, '' ) . '<p>';
			if ( null !== $list ) {
				/* translators: 1: how many photos, 2: a day. */
				$h .= esc_html( sprintf( __( 'Your list names %1$d photos, added up to %2$s.', 'zorderz' ), count( $list['names'] ), substr( $list['until'], 0, 10 ) ) ) . ' ';
				$gone = count( self::gone() );
				/* translators: %d: how many photos. */
				$h .= $gone > 0 ? esc_html( sprintf( __( 'Not in Media by that day: %d.', 'zorderz' ), $gone ) ) . ' ' : '';
				$h .= $todo > 0 ? '' : esc_html__( 'None of them waits for its name.', 'zorderz' ) . ' ';
			}
			if ( $todo > 0 ) {
				/* translators: %d: how many photos. */
				$h .= $wait['new'] > 0 ? esc_html( sprintf( __( 'Photos in Media waiting for their name: %d.', 'zorderz' ), $wait['new'] ) ) . ' ' : '';
				/* translators: %d: how many photos. */
				$h .= $wait['fix'] > 0 ? esc_html( sprintf( __( 'Names from an earlier list to correct: %d.', 'zorderz' ), $wait['fix'] ) ) . ' ' : '';
				if ( $wait['what'] ) {
					$what = array();
					foreach ( $wait['what'] as $w => $n ) {
						$what[] = "{$w} ({$n})";
					}
					/* translators: %s: a list with how many photos each: "the kind (2), the size (5)". */
					$h .= esc_html( sprintf( __( 'What changes: %s.', 'zorderz' ), implode( ', ', $what ) ) ) . ' ';
				}
				$h .= '<button class="button button-primary" name="zml_names" value="put">' . esc_html__( 'Put the names on', 'zorderz' ) . '</button> ';
			}
			if ( $on > 0 ) {
				/* translators: %d: how many photos. */
				$h .= esc_html( sprintf( __( 'Named from a list: %d.', 'zorderz' ), $on ) ) . ' <button class="button" name="zml_names" value="off">' . esc_html__( 'Take those names off again', 'zorderz' ) . '</button> ';
			}
			$h .= ( null !== $list ? '<button class="button" name="zml_names" value="forget">' . esc_html__( 'Throw the list away', 'zorderz' ) . '</button>' : '' ) . '</p></form>';
		}
		$cols = array( 'photo', 'kind', 'count', 'also' );
		$row  = array( '2026/03/porch.jpg', $look['kinds'][0]['key'], '1', $look['kinds'][1]['key'] ?? '' );
		$size = ZML_Photo_Size::typed( ZML_Photo_Size::offered( $look )[0] ?? '', $look );
		if ( '' !== $size && ! array_filter( $look['questions'], static function ( $q ) { return $q['person'] && in_array( 'size', array( $q['key'], mb_strtolower( $q['label'] ) ), true ); } ) ) {
			$cols[] = 'size';
			$row[]  = false !== strpos( $size, ',' ) ? '"' . $size . '"' : $size;   // a decimal comma
		}
		foreach ( $look['questions'] as $q ) {
			if ( $q['person'] ) {
				$cols[] = $q['key'];
				$row[]  = $q['options'][0]['key'];
			}
		}
		$h .= '<details' . ( null === $list ? '' : ' style="margin-bottom:1em"' ) . '><summary>' . esc_html( null === $list ? __( 'Bring a list', 'zorderz' ) : __( 'Bring another list in its place', 'zorderz' ) ) . '</summary>';
		$h .= sprintf( $form, ' enctype="multipart/form-data"' ) . '<p><label>' . esc_html__( 'A CSV file', 'zorderz' ) . ' <input type="file" name="names_file" accept=".csv,text/csv,text/plain" required></label></p>';
		$h .= '<p><label>' . esc_html__( 'Made on', 'zorderz' ) . ' <input type="date" name="until"></label> ' . esc_html__( '(photos added later are never matched; today when left out)', 'zorderz' ) . '</p>';
		$h .= '<p><button class="button" name="zml_names" value="take">' . esc_html__( 'Take this list', 'zorderz' ) . '</button> ' . esc_html__( 'Nothing changes on a photo until you press "Put the names on".', 'zorderz' ) . '</p></form>';
		$h .= '<p>' . esc_html__( 'The first line names the columns. Only photo and kind are needed. A photo is the path of its file in the uploads folder, or that path\'s fingerprint (the first 12 letters of its SHA-1); only fingerprints are kept here. For example:', 'zorderz' ) . '</p><pre>' . esc_html( implode( ',', $cols ) . "\n" . implode( ',', $row ) ) . '</pre>';
		$h .= '<p>' . esc_html__( 'Kinds:', 'zorderz' ) . ' ' . esc_html( implode( ', ', array_column( $look['kinds'], 'key' ) ) ) . ', none. ' . esc_html__( 'A kind can be written as it is called on this page too.', 'zorderz' ) . ( isset( array_column( $look['kinds'], 'key', 'key' )['off'] ) ? '' : ' ' . esc_html__( '"off" in place of a kind takes the name of an earlier list off again.', 'zorderz' ) ) . '</p><p>' . esc_html__( 'A later list corrects the names an earlier one put on. A column that is not in it changes nothing. An empty cell in a column that is there means "not known", and takes away what was said. A photo it does not name keeps the name it has.', 'zorderz' ) . '</p></details>';
		return $h;
	}
}
