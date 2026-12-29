<?php
/**
 * ZML_Photo_Look_Pack: what the photo reader is told about this business, from an Identity Pack.
 *
 *   catalog.yml  photo_look.trailers   the business's trailers a reader can tell apart: { key, label, vehicles, words,
 *                                      look, picture }. None: a trailer in a photo is never called ours.
 *                photo_look.words      other names a sign or a trailer of the business carries, a product line's for one.
 *                                      Its own names come from the Business Profile.
 *                photo_look.kinds      the kinds of the business's product a photo can show: { key, label, look, sizes,
 *                                      usual_size }. None: the product look is not offered. `sizes`: those it comes in, width x
 *                                      height ("12 x 36", "18 round"; or { size, … }), the usual one first; left out, none is
 *                                      offered for it.
 *                                      `usual_size: no`: it comes in too many to call the first one usual.
 *                photo_look.size_unit  what a size without a unit is in: in, cm or mm. Left out: the Business Profile's;
 *                          .size_range [ the shortest side a size may have, the longest ];  .round_words  what "round" is
 *                                      called in "18 round", the one to show first
 *                photo_look.questions  what else is asked about the product in a photo: { key, label, ask, person, when,
 *                                      options: { key, label, draft, look, tag } }. `person`: a person answers it too on
 *                                      the labels page (yes unless it says no). `when`: { other question: [ options ] },
 *                                      the answers it applies to; otherwise its answer is `none`.
 *                photo_look.label      the look's name on screen;  .tag  the tag a labelled photo gets;
 *                          .none       the words for "there is none in this photo";  .about  what it looks for
 *                photo_look.names      names for the photos that are in Media already: { until, list: [ { kind, count, also,
 *                                      answers, size, photos } ] }, kept by ZML_Photo_Names and put on by a press.
 *                photo_look.examples   example photos the reader is shown first, and a question's `with_examples`, the words
 *                                      that go with them, and photo_look.measure, how it measures in a photo: read by
 *                                      the reader from its own pack, not here.
 *
 * Every list is closed: ZML_See and ZML_Product_Look keep nothing a reader says that is not on it. Core adds `none` and
 * `not_sure` to every question. An entry that cannot be used is left out and named in the pack's preview, with why; the
 * rest stands. Written to the option zml_photo_look and checked again, the same way, whenever it is read.
 *
 * @package Zorderz\Media
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-zml-photo-size.php';

class ZML_Photo_Look_Pack {

	const OPTION        = 'zml_photo_look';
	const PATH          = 'photo_look';
	const KINDS_MAX     = 40;
	const QUESTIONS_MAX = 6;
	const OPTIONS_MAX   = 8;
	const TRAILERS_MAX  = 12;
	const LABEL_MAX     = 60;
	const TEXT_MAX      = 300;
	const TAG_MAX       = 20;    // the look's tag, and
	const OPT_TAG_MAX   = 32;    // an option's part of one: "tag-option" stays inside Media's 60 characters a tag
	const WORDS_MAX     = 20;
	const SIZES_MAX     = 20;    // offered for a kind
	const WORD_LEN      = 40;

	/** Keys with a meaning of their own in the reader's form. */
	const RESERVED      = array( 'none', 'not_sure', 'neither', 'main_kind', 'kinds_seen', 'count' );
	const KEY           = '/\A[a-z][a-z0-9_]{0,31}\z/';
	const TRAILER_KEY   = '/\A[a-z][a-z0-9_]{0,23}\z/';
	const NAME          = '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/';   // a company vehicle's key, a picture's name

	/** @var array|null [ the option as stored, the business's unit, the option cleaned ] */
	private static $memo = null;

	/** On `zdz_identity_pack_consumers`. */
	public static function register( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['photo-look'] = ZDZ_Identity_Pack::option_consumer( __( 'Photo reader', 'zorderz' ), 'catalog', array( self::PATH ), array( __CLASS__, 'plan' ) );
		}
		return $consumers;
	}

	/** The pack's block as a plan: the one option, and every entry that was left out with why. */
	public static function plan( array $data ): array {
		$plan  = ZDZ_Identity_Pack::plan();
		$raw   = $data[ self::PATH ] ?? null;
		$bad   = array();
		$clean = self::clean( $raw, $bad );
		foreach ( $bad as $b ) {
			$plan['refused'][] = $b;
		}
		if ( is_array( $raw ) && ! empty( $raw['examples'] ) ) {
			$plan['notes'][] = __( 'photo_look.examples is read by the photo reader from its own pack, and is not kept here.', 'zorderz' );
		}
		if ( $clean['trailers'] || $clean['words'] || $clean['kinds'] ) {
			ZDZ_Identity_Pack::plan_option( $plan, self::PATH, self::OPTION, $clean );
		}
		$left  = array();
		$names = ZML_Photo_Names::from_pack( is_array( $raw ) ? ( $raw['names'] ?? null ) : null, $clean, $left );
		foreach ( $left as $b ) {
			$plan['refused'][] = array( 'path' => self::PATH . $b[0], 'why' => $b[1] );
		}
		if ( null !== $names ) {
			$had = count( $plan['changes'] ?? array() );
			ZDZ_Identity_Pack::plan_option( $plan, self::PATH . '.names', ZML_Photo_Names::OPTION, $names );
			if ( count( $plan['changes'] ?? array() ) > $had ) {   // a list can hold thousands: the preview says how many
				$plan['changes'][ $had ]['from'] = ZML_Photo_Names::in_short( get_option( ZML_Photo_Names::OPTION, array() ) );
				$plan['changes'][ $had ]['to']   = ZML_Photo_Names::in_short( $names );
			}
			$plan['notes'][] = __( 'Names for photos in Media are put on by a press on Zorderz → Photo reader.', 'zorderz' );
		}
		return $plan;
	}

	/** The look in use: the stored option, held to the same checks as a pack. */
	public static function stored(): array {
		$raw  = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		$unit = ZML_Photo_Size::unit( array() );
		if ( null === self::$memo || self::$memo[0] !== $raw || self::$memo[1] !== $unit ) {
			self::$memo = array( $raw, $unit, self::clean( $raw ) );
		}
		return self::$memo[2];
	}

	/**
	 * A photo_look block held to its shape. PURE.
	 *
	 * @param mixed $raw
	 * @param array $bad Receives [ path, why ] for every entry left out.
	 * @return array{trailers:array,words:array,label:string,tag:string,none:string,about:string,kinds:array,questions:array}
	 *         and size_unit, size_range and round_words where they are set.
	 */
	public static function clean( $raw, array &$bad = array() ): array {
		$raw = is_array( $raw ) ? $raw : array();
		foreach ( array_keys( $raw ) as $k ) {
			if ( ! in_array( (string) $k, array( 'trailers', 'words', 'label', 'tag', 'none', 'about', 'kinds', 'questions', 'names', 'examples', 'size_unit', 'size_range', 'round_words', 'measure' ), true ) ) {
				self::left_out( $bad, '.' . $k, __( 'Not a setting here.', 'zorderz' ) );
			}
		}
		$sizes = self::clean_measure( $raw, $bad );
		$kinds = self::clean_kinds( $raw['kinds'] ?? null, $sizes, $bad );
		$label = self::text( $raw['label'] ?? '', self::LABEL_MAX );
		$label = '' !== $label ? $label : __( 'Products', 'zorderz' );
		$tag   = self::slug( $raw['tag'] ?? '', self::TAG_MAX );
		if ( '' === $tag && isset( $raw['tag'] ) && '' !== $raw['tag'] ) {
			self::left_out( $bad, '.tag', __( 'A tag is lower-case letters, digits and hyphens, 20 at most. The label is used instead.', 'zorderz' ) );
		}
		$tag  = '' !== $tag ? $tag : self::slug( str_replace( ' ', '-', strtolower( $label ) ), self::TAG_MAX );
		$none = self::text( $raw['none'] ?? '', self::LABEL_MAX );
		return array(
			'trailers'  => self::clean_trailers( $raw['trailers'] ?? null, $bad ),
			'words'     => self::names( $raw['words'] ?? null ),
			'label'     => $label,
			'tag'       => '' !== $tag ? $tag : 'product',
			/* translators: %s: what the business calls its product look, e.g. "Lamps". */
			'none'      => '' !== $none ? $none : sprintf( __( '%s: none in this photo', 'zorderz' ), $label ),
			'about'     => self::text( $raw['about'] ?? '', self::TEXT_MAX ),
			'kinds'     => $kinds,
			'questions' => $kinds ? self::clean_questions( $raw['questions'] ?? null, $bad ) : array(),
		) + $sizes;
	}

	/** How the business measures its product: { size_unit, size_range, round_words }, each only where it is set. */
	private static function clean_measure( array $raw, array &$bad ): array {
		$out  = array();
		$unit = is_string( $raw['size_unit'] ?? null ) ? strtolower( trim( $raw['size_unit'] ) ) : '';
		if ( isset( ZML_Photo_Size::MM[ $unit ] ) ) {
			$out['size_unit'] = $unit;
		} elseif ( isset( $raw['size_unit'] ) && '' !== $raw['size_unit'] ) {
			self::left_out( $bad, '.size_unit', __( 'It is in, cm, or mm. The unit of the Business Profile is used instead.', 'zorderz' ) );
		}
		if ( ! empty( $raw['size_range'] ) ) {
			$two = array_map( static function ( $v ) use ( $out ) { return ZML_Photo_Size::length( $v, $out ); }, self::items( $raw['size_range'] ) );
			if ( 2 === count( $two ) && ! in_array( '', $two, true ) && (float) $two[0] < (float) $two[1] ) {
				$out['size_range'] = $two;
			} else {
				self::left_out( $bad, '.size_range', __( 'It is two lengths, the shortest and the longest side a size may have.', 'zorderz' ) );
			}
		}
		$round = self::names( $raw['round_words'] ?? null );
		return $round ? $out + array( 'round_words' => $round ) : $out;
	}

	/** The trailers: [ { key, label, vehicles, words, look, picture } ]. PURE. */
	public static function clean_trailers( $raw, array &$bad = array() ): array {
		$out = array();
		foreach ( self::entries( $raw, '.trailers', self::TRAILERS_MAX, self::TRAILER_KEY, $bad ) as list( $at, $key, $r ) ) {
			$vehicles = array();
			foreach ( self::items( $r['vehicles'] ?? null ) as $v ) {
				if ( is_scalar( $v ) && preg_match( self::NAME, (string) $v ) && ! in_array( (string) $v, $vehicles, true ) ) {
					$vehicles[] = (string) $v;
				} else {
					self::left_out( $bad, $at . '.vehicles', __( 'A vehicle is named by its key in the company vehicles list, each once.', 'zorderz' ) );
				}
			}
			$out[] = array(
				'key'      => $key,
				'label'    => self::label( $r['label'] ?? '', $key ),
				'vehicles' => $vehicles,
				'words'    => self::names( $r['words'] ?? null ),
				'look'     => self::text( $r['look'] ?? '', self::TEXT_MAX ),
				'picture'  => is_string( $r['picture'] ?? null ) && preg_match( self::NAME, $r['picture'] ) ? $r['picture'] : '',
			);
		}
		return $out;
	}

	private static function clean_kinds( $raw, array $measure, array &$bad ): array {
		$out = array();
		foreach ( self::entries( $raw, '.kinds', self::KINDS_MAX, self::KEY, $bad ) as list( $at, $key, $r ) ) {
			$kind  = array( 'key' => $key, 'label' => self::label( $r['label'] ?? '', $key ), 'look' => self::text( $r['look'] ?? '', self::TEXT_MAX ) );
			$sizes = self::clean_sizes( $r['sizes'] ?? null, $at, $measure, $bad );
			if ( $sizes ) {
				$kind['sizes'] = $sizes;
				if ( ! self::yes( $r['usual_size'] ?? true ) ) {
					$kind['usual_size'] = false;
				}
			}
			$out[] = $kind;
		}
		return $out;
	}

	/** A kind's sizes as they are kept, each once, in the pack's order. */
	private static function clean_sizes( $raw, string $at, array $measure, array &$bad ): array {
		$out = array();
		foreach ( is_array( $raw ) && isset( $raw['size'] ) ? array( $raw ) : self::items( $raw ) as $v ) {
			$v    = is_array( $v ) ? $v['size'] ?? null : $v;   // { size, … }: what else stands there is the reader's
			$size = (string) ZML_Photo_Size::read( $v, $measure );
			if ( '' === $size ) {
				self::left_out( $bad, $at . '.sizes', ( is_scalar( $v ) ? '"' . self::text( $v, self::WORD_LEN ) . '": ' : '' ) . ZML_Photo_Size::say( $measure ) );
			} elseif ( count( $out ) >= self::SIZES_MAX ) {
				/* translators: %d: how many entries a list may have. */
				self::left_out( $bad, $at . '.sizes', sprintf( __( 'Only the first %d are kept.', 'zorderz' ), self::SIZES_MAX ) );
				break;
			} elseif ( ! in_array( $size, $out, true ) ) {
				$out[] = $size;
			}
		}
		return $out;
	}

	private static function clean_questions( $raw, array &$bad ): array {
		$out = array();
		foreach ( self::entries( $raw, '.questions', self::QUESTIONS_MAX, self::KEY, $bad ) as list( $at, $key, $r ) ) {
			$options = array();
			foreach ( self::entries( $r['options'] ?? null, $at . '.options', self::OPTIONS_MAX, self::KEY, $bad ) as list( , $ok, $o ) ) {
				$options[] = array(
					'key'   => $ok,
					'label' => self::label( $o['label'] ?? '', $ok ),
					'draft' => self::text( $o['draft'] ?? '', self::LABEL_MAX ),
					'look'  => self::text( $o['look'] ?? '', self::TEXT_MAX ),
					'tag'   => self::slug( $o['tag'] ?? '', self::OPT_TAG_MAX ),
				);
			}
			if ( ! $options ) {
				self::left_out( $bad, $at, __( 'A question needs at least one answer it can have.', 'zorderz' ) );
				continue;
			}
			$out[] = array(
				'key'     => $key,
				'label'   => self::label( $r['label'] ?? '', $key ),
				'person'  => self::yes( $r['person'] ?? true ),
				'when'    => is_array( $r['when'] ?? null ) ? $r['when'] : ( empty( $r['when'] ) ? array() : null ),
				'options' => $options,
			);
		}
		return self::clean_when( $out, $bad );
	}

	/**
	 * `when` holds only with questions and answers that are listed. A question whose rule cannot be honoured is left out,
	 * and so is one that hung on it: asked without its rule, it would be asked where it does not apply.
	 */
	private static function clean_when( array $qs, array &$bad ): array {
		do {
			$again = false;
			foreach ( $qs as $i => $q ) {
				$when = array();
				$ok   = is_array( $q['when'] );
				foreach ( $ok ? $q['when'] : array() as $other => $answers ) {
					$of = null;
					foreach ( $qs as $x ) {
						$of = $x['key'] === (string) $other && $x['key'] !== $q['key'] ? array_column( $x['options'], 'key' ) : $of;
					}
					$list = array_map( array( __CLASS__, 'key' ), self::items( $answers ) );
					if ( null === $of || ! $list || array_diff( $list, $of ) ) {
						$ok = false;
						break;
					}
					$when[ (string) $other ] = array_values( array_unique( $list ) );
				}
				if ( ! $ok ) {
					self::left_out( $bad, '.questions (' . $q['key'] . ').when', __( 'It names a question or an answer that is not listed, so the question is left out.', 'zorderz' ) );
					unset( $qs[ $i ] );
					$again = true;
					break;
				}
				$qs[ $i ]['when'] = $when;
			}
		} while ( $again );
		return array_values( $qs );
	}

	// ---------------------------------------------------------------- small readers

	private static function left_out( array &$bad, string $path, string $why ): void {
		$bad[] = array( 'path' => self::PATH . $path, 'why' => $why );
	}

	/**
	 * The entries of a list that can be used, each key once, the first $max of them: [ where it stands, its key, the entry ].
	 * One entry written without a list is a list of one. The reader takes its own pack's block by the same rules, so both
	 * hold the same closed lists.
	 */
	private static function entries( $raw, string $path, int $max, string $shape, array &$bad ): array {
		$out  = array();
		$have = array();
		$list = is_array( $raw ) && array_values( $raw ) === $raw ? $raw : ( null === $raw || '' === $raw ? array() : array( $raw ) );
		foreach ( $list as $i => $r ) {
			if ( count( $out ) >= $max ) {
				/* translators: %d: how many entries a list may have. */
				self::left_out( $bad, $path, sprintf( __( 'Only the first %d are kept.', 'zorderz' ), $max ) );
				break;
			}
			$at  = $path . ' #' . ( $i + 1 );
			$key = is_array( $r ) ? self::key( $r['key'] ?? null ) : '';
			$why = is_array( $r ) ? self::key_trouble( $key, $shape, $have ) : __( 'Not an entry: it needs a key and a label.', 'zorderz' );
			if ( '' !== $why ) {
				self::left_out( $bad, $at, $why );
				continue;
			}
			$have[] = $key;
			$out[]  = array( $at, $key, $r );
		}
		return $out;
	}

	/** Names as they read on a sign or a trailer: one line each, each once, the first 20. */
	private static function names( $raw ): array {
		$out = array();
		foreach ( self::items( $raw ) as $w ) {
			$w = self::text( $w, self::WORD_LEN );
			if ( '' !== $w && ! in_array( $w, $out, true ) && count( $out ) < self::WORDS_MAX ) {
				$out[] = $w;
			}
		}
		return $out;
	}

	/** A list, or one value on its own. */
	private static function items( $v ): array {
		return is_array( $v ) ? array_values( $v ) : ( null === $v || '' === $v ? array() : array( $v ) );
	}

	/** Yes, unless it says no. */
	private static function yes( $v ): bool {
		return ! in_array( is_string( $v ) ? strtolower( trim( $v ) ) : $v, array( false, 0, '0', 'no', 'false' ), true );
	}

	/** A key as written. YAML reads a bare yes or no as true or false: it is the word again here. */
	private static function key( $v ): string {
		return is_bool( $v ) ? ( $v ? 'yes' : 'no' ) : ( is_string( $v ) ? trim( $v ) : '' );
	}

	private static function key_trouble( string $key, string $shape, array $have ): string {
		if ( ! preg_match( $shape, $key ) ) {
			return __( 'Its key must be lower-case letters, digits and underscores, starting with a letter.', 'zorderz' );
		}
		if ( in_array( $key, self::RESERVED, true ) ) {
			/* translators: %s: a key. */
			return sprintf( __( 'The key "%s" has a meaning of its own here. Choose another.', 'zorderz' ), $key );
		}
		if ( in_array( $key, $have, true ) ) {
			/* translators: %s: a key. */
			return sprintf( __( 'The key "%s" is used twice.', 'zorderz' ), $key );
		}
		return '';
	}

	/** One line of plain words. */
	private static function text( $v, int $max ): string {
		if ( is_bool( $v ) ) {
			$v = $v ? __( 'Yes', 'zorderz' ) : __( 'No', 'zorderz' );
		}
		if ( ! is_scalar( $v ) ) {
			return '';
		}
		$t = trim( (string) preg_replace( '/\s+/u', ' ', strip_tags( (string) $v ) ) );
		return trim( function_exists( 'mb_substr' ) ? mb_substr( $t, 0, $max ) : substr( $t, 0, $max ) );
	}

	/** Its label, or its key in words. */
	private static function label( $v, string $key ): string {
		$t = self::text( $v, self::LABEL_MAX );
		return '' !== $t ? $t : ucfirst( str_replace( '_', ' ', $key ) );
	}

	/** Part of a tag: lower-case letters, digits and single hyphens. */
	private static function slug( $v, int $max ): string {
		$v = is_string( $v ) ? trim( $v ) : '';
		return strlen( $v ) <= $max && preg_match( '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $v ) ? $v : '';
	}
}
