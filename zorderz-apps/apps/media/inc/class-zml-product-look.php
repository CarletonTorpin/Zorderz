<?php
/**
 * ZML_Product_Look: the photo reader's look at the business's own product. The reader drafts, a person confirms.
 *
 * What it looks for is the business's: the kinds, the questions and their answers come from the Identity Pack
 * (catalog.yml photo_look; ZML_Photo_Look_Pack). With no kinds the use is not offered. It is Off or Watch only, never On:
 * nothing is done with a draft but show it to administrators.
 *
 * THE DRAFT. A photo the reader did not place as a sign, a trailer or paperwork gets a second look, and the answer comes
 * back beside the reading: `product` (the form, or null), `product_why` and `product_ver`. The form is flat: `main_kind`
 * (a kind, none, not_sure), `kinds_seen` (at most 6), `count` (0 to 20), and one key per question (one of its answers,
 * none, not_sure). check() holds it to the business's own closed lists, and is the only place that does: a form that is
 * off them in any way is dropped (why `shape`), and never fails the reading it came with.
 *
 * THE LABEL. On Zorderz -> Photo reader an administrator presses Right (the draft as it is) or sets the kind, the count
 * and the answers and presses Save. The label is kept on the reading and becomes tags on the photo in Media: the look's
 * tag, tag-kind for each kind, tag-answer for an answer that has a tag, and tag-size. Only tags this page put on are ever
 * taken off.
 *
 * A SIZE (ZML_Photo_Size) is a suggestion until a person saves it: "about", when the reader measured it in the photo;
 * "usually", when only the kind says so. Right keeps a measured one, never a usual one. Any other may be typed.
 *
 * NAMES. Photos that are in Media already can get their label from a list the business has (ZML_Photo_Names), read or not.
 *
 * ASK. Readings taken before the look was on, or while the reader had no look of its own (its pack is not this one), never
 * got a draft; and a draft from before the reader's words for the look changed (its kinds, its examples) may be a worse one than
 * it would make now. An administrator can send those that nobody named back through the reader, at its own pace; a reading taken again this way
 * never leads to anything but a draft.
 *
 * Kept on ZML_See's row: `product` { form, why, ver }, `product_label` { main_kind, count, answers, kinds_also, size
 * where one was said, how, tags } and `product_at`. Never a picture, a place, free text, or who labelled it.
 *
 * @package Zorderz\Media
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-zml-photo-names.php';
require_once __DIR__ . '/class-zml-photo-size.php';
require_once __DIR__ . '/class-zml-photo-look-pack.php';

class ZML_Product_Look {

	const PAGE_N    = 25;
	const COUNT_MAX = 20;
	const SEEN_MAX  = 6;
	const ASK_MAX   = 100;               // readings sent back a press
	const NONCE     = 'zml_look_label';
	const ASK_NONCE = 'zml_look_ask';

	/** Core's own answers, on every question and beside every kind. */
	const MORE = array( 'none', 'not_sure' );

	/** Why there is a draft, or none. */
	const WHY = array( 'read', 'skipped', 'time', 'shrink', 'busy', 'call', 'form', 'hub_old', 'shape', 'off' );

	/**
	 * A reading the look was meant for and never took, or took from an older reader, and that has no name. The placeholders are
	 * askable_args(). Never one the first look placed, nor one that led to something.
	 */
	const ASKABLE = "state = 'read' AND label IN ( 'other', 'not_sure' ) AND acted = '' AND ( product_label IS NULL OR product_label = %s ) AND ( product IS NULL OR product LIKE %s OR product LIKE %s OR ( read_at < %s AND product NOT LIKE %s ) )";

	/** Drafts looked at to know which words the reader asks with now: now and then it has no time for its examples. */
	const NEWEST_N = 20;

	/**
	 * The photos the look was for, and every photo with a name, read or not: never one the first look placed as a sign, a
	 * trailer or paperwork, unless it has a label. The placeholders are listed_args().
	 */
	const LISTED = "( ( state = 'read' AND product IS NOT NULL AND product NOT LIKE %s ) OR product_label LIKE %s )";

	/** How many readings the last Ask sent back, for its notice. */
	public static $asked = 0;

	/* ── The business's look ──────────────────────────────────────────────────────────────────────── */

	/** { label, tag, none, about, kinds, questions }: ZML_Photo_Look_Pack::clean(). */
	public static function look(): array {
		return ZML_Photo_Look_Pack::stored();
	}

	/** What the look is called on screen. */
	public static function name(): string {
		return self::look()['label'];
	}

	/** Is the look offered here? Only with kinds, and a reader that knows the look. */
	public static function ok(): bool {
		return array() !== self::look()['kinds'] && self::door();
	}

	/**
	 * Does the reader know the look? Charts' door says so (ZCH_See::KINDS); one that does not would refuse the request, and
	 * that would spend every photo's tries. A site whose reader is another service answers `zml_product_look_door`.
	 */
	public static function door(): bool {
		$kinds = defined( 'ZCH_See::KINDS' ) ? constant( 'ZCH_See::KINDS' ) : array();
		return true === apply_filters( 'zml_product_look_door', is_array( $kinds ) && in_array( 'product', $kinds, true ) );
	}

	/** Why the look is not offered, in a sentence; '' when it is. */
	public static function why_not(): string {
		if ( ! self::look()['kinds'] ) {
			return __( 'Off: no product look is set up. The kinds of product a photo can show, and what is asked about them, come from the Identity Pack (catalog.yml, photo_look).', 'zorderz' );
		}
		return self::door() ? '' : __( 'Off: the photo reader here does not know the product look yet. Update the Zorderz apps and the Charts hub.', 'zorderz' );
	}

	private static function keys( array $rows ): array {
		return array_column( $rows, 'key' );
	}

	/** key => label. */
	private static function labels( array $rows ): array {
		return array_column( $rows, 'label', 'key' );
	}

	/** The questions a person answers too. */
	private static function person_questions( array $look ): array {
		return array_values( array_filter( $look['questions'], static function ( $q ) { return $q['person']; } ) );
	}

	/* ── The closed lists ─────────────────────────────────────────────────────────────────────────── */

	/**
	 * A reader's draft held to the business's own closed lists: exactly the form's keys, every value on its list, the count
	 * a whole number from 0 to 20, at most 6 kinds seen. Anything off them, and there is no draft. PURE for a given $look.
	 */
	public static function check( $v, ?array $look = null ): ?array {
		$look  = null === $look ? self::look() : $look;
		$kinds = self::keys( $look['kinds'] );
		$want  = array_merge( array( 'main_kind', 'kinds_seen', 'count' ), self::keys( $look['questions'] ) );
		if ( ! $kinds || ! is_array( $v ) || count( $v ) !== count( $want ) || array_diff( $want, array_map( 'strval', array_keys( $v ) ) ) ) {
			return null;
		}
		if ( ! is_string( $v['main_kind'] ) || ! in_array( $v['main_kind'], array_merge( $kinds, self::MORE ), true ) ) {
			return null;
		}
		if ( ! is_int( $v['count'] ) || $v['count'] < 0 || $v['count'] > self::COUNT_MAX ) {
			return null;
		}
		$seen = self::kind_list( $v['kinds_seen'], $kinds );
		if ( null === $seen ) {
			return null;
		}
		$out = array( 'main_kind' => $v['main_kind'], 'kinds_seen' => $seen, 'count' => $v['count'] );
		foreach ( $look['questions'] as $q ) {
			$a = $v[ $q['key'] ];
			if ( ! is_string( $a ) || ! in_array( $a, array_merge( self::keys( $q['options'] ), self::MORE ), true ) ) {
				return null;
			}
			$out[ $q['key'] ] = $a;
		}
		return $out;
	}

	/** A plain list of at most 6 known kinds, each once; null when it is anything else. */
	private static function kind_list( $v, array $kinds ): ?array {
		if ( ! is_array( $v ) || count( $v ) > self::SEEN_MAX || array_values( $v ) !== $v ) {
			return null;
		}
		foreach ( $v as $k ) {
			if ( ! is_string( $k ) || ! in_array( $k, $kinds, true ) ) {
				return null;
			}
		}
		return array_values( array_unique( $v ) );
	}

	/**
	 * The look's part of a reader's answer, as kept: null when the look was not asked (no `product_why`); else { form, why,
	 * ver }, the form null unless it was read and is on the lists. Never fails the reading.
	 */
	public static function from_answer( array $ans, ?array $look = null ): ?array {
		if ( ! array_key_exists( 'product_why', $ans ) ) {
			return null;
		}
		$why  = is_string( $ans['product_why'] ) && in_array( $ans['product_why'], self::WHY, true ) ? $ans['product_why'] : 'shape';
		$form = 'read' === $why ? self::check( $ans['product'] ?? null, $look ) : null;
		if ( 'read' === $why && null === $form ) {
			$why = 'shape';
		}
		return array( 'form' => $form, 'why' => $why, 'ver' => null !== $form ? ZML_See::tag( $ans['product_ver'] ?? '' ) : '' );
	}

	/** A kept draft's version tag; '' when it has none. */
	private static function ver_of( ?array $draft ): string {
		return is_string( $draft['ver'] ?? null ) ? $draft['ver'] : '';
	}

	/** A kept draft or label, decoded; null when there is none or it does not read. */
	public static function decode( $json ): ?array {
		$d = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : null;
		return is_array( $d ) ? $d : null;
	}

	/**
	 * A person's label from the page's fields { main_kind, count, answers: { question => answer }, kinds_also, size }; null
	 * when any of it is off the lists, or the size does not read as one. `none` in the photo has a count of 0 and nothing
	 * else; a kind has at least 1, and `size` only where one was said. PURE for a given $look.
	 *
	 * @param string $had The size on the label now, which may be saved again: ZML_Photo_Size::read().
	 */
	public static function label_from( array $p, ?array $look = null, string $had = '' ): ?array {
		$look  = null === $look ? self::look() : $look;
		$kinds = self::keys( $look['kinds'] );
		$qs    = self::person_questions( $look );
		$main  = $p['main_kind'] ?? null;
		$count = $p['count'] ?? null;
		$given = $p['answers'] ?? array();
		$also  = self::kind_list( $p['kinds_also'] ?? array(), $kinds );
		$size  = ZML_Photo_Size::read( $p['size'] ?? '', $look, $had );
		if ( is_string( $count ) && preg_match( '/\A\d{1,2}\z/', $count ) ) {
			$count = (int) $count;
		}
		if ( ! $kinds || ! is_string( $main ) || ! ( 'none' === $main || in_array( $main, $kinds, true ) )
			|| ! is_int( $count ) || $count < 0 || $count > self::COUNT_MAX
			|| null === $also || null === $size || ! is_array( $given ) || array_diff( array_map( 'strval', array_keys( $given ) ), self::keys( $qs ) ) ) {
			return null;
		}
		$answers = array();
		foreach ( $qs as $q ) {
			$a = $given[ $q['key'] ] ?? null;
			if ( ! is_string( $a ) || ! in_array( $a, array_merge( self::keys( $q['options'] ), self::MORE ), true ) ) {
				return null;
			}
			$answers[ $q['key'] ] = $a;
		}
		if ( 'none' === $main ) {
			return array( 'main_kind' => 'none', 'count' => 0, 'answers' => array_fill_keys( array_keys( $answers ), 'none' ), 'kinds_also' => array() );
		}
		if ( 0 === $count ) {
			return null;   // a kind, and none of it: say there is none in the photo instead
		}
		return array( 'main_kind' => $main, 'count' => $count, 'answers' => self::settle( $answers, $qs ), 'kinds_also' => array_values( array_diff( array_intersect( $kinds, $also ), array( $main ) ) ) ) + ( '' !== $size ? array( 'size' => $size ) : array() );
	}

	/**
	 * An answer that does not apply (the question's `when`) is none, unless it is not sure. Settled again until nothing
	 * changes, because one question can hang on another that hangs on a third.
	 */
	private static function settle( array $answers, array $qs ): array {
		for ( $i = 0; $i < count( $qs ); $i++ ) {
			$was = $answers;
			foreach ( $qs as $q ) {
				foreach ( $q['when'] as $other => $list ) {
					if ( isset( $answers[ $other ] ) && ! in_array( $answers[ $other ], $list, true ) && 'not_sure' !== $answers[ $q['key'] ] ) {
						$answers[ $q['key'] ] = 'none';
					}
				}
			}
			if ( $was === $answers ) {
				break;
			}
		}
		return $answers;
	}

	/**
	 * The draft as a label a person may save as it is, with the size its reader measured, which $ver says. null when there is
	 * none, it is not sure, or the lists have changed.
	 */
	public static function label_of_draft( $form, ?array $look = null, string $ver = '' ): ?array {
		$look = null === $look ? self::look() : $look;
		$main = is_array( $form ) ? ( $form['main_kind'] ?? '' ) : '';
		if ( ! is_string( $main ) || '' === $main || 'not_sure' === $main ) {
			return null;
		}
		$answers = array();
		foreach ( self::person_questions( $look ) as $q ) {
			$answers[ $q['key'] ] = $form[ $q['key'] ] ?? 'not_sure';
		}
		return self::label_from( array(
			'main_kind'  => $main,
			'count'      => 'none' === $main ? 0 : max( 1, (int) ( $form['count'] ?? 0 ) ),
			'answers'    => $answers,
			'kinds_also' => array_values( array_diff( (array) ( $form['kinds_seen'] ?? array() ), array( $main ) ) ),
			'size'       => ZML_Photo_Size::measured( $ver, $look ),
		), $look );
	}

	/** The tags a label puts on its photo: tag, tag-kind for each kind, tag-answer for an answer that has one, tag-size. */
	public static function tags_for( array $label, ?array $look = null ): array {
		$look  = null === $look ? self::look() : $look;
		$kinds = self::keys( $look['kinds'] );
		$main  = (string) ( $label['main_kind'] ?? '' );
		if ( ! in_array( $main, $kinds, true ) ) {
			return array();
		}
		$t = array( $look['tag'] );
		foreach ( array_merge( array( $main ), (array) ( $label['kinds_also'] ?? array() ) ) as $k ) {
			if ( in_array( $k, $kinds, true ) ) {
				$t[] = $look['tag'] . '-' . str_replace( '_', '-', $k );
			}
		}
		foreach ( self::person_questions( $look ) as $q ) {
			$tag = array_column( $q['options'], 'tag', 'key' )[ (string) ( $label['answers'][ $q['key'] ] ?? '' ) ] ?? '';
			if ( '' !== $tag ) {
				$t[] = $look['tag'] . '-' . $tag;
			}
		}
		$size = ZML_Photo_Size::tag( (string) ( $label['size'] ?? '' ), $look );
		if ( '' !== $size ) {
			$t[] = $look['tag'] . '-' . $size;
		}
		return array_values( array_unique( $t ) );
	}

	/* ── Older readings ───────────────────────────────────────────────────────────────────────────── */

	/** May Ask run now? Only while the look is on. */
	public static function can_ask(): bool {
		return 'watch' === ZML_See::uses()['product'] && ZML_See::table_ready();
	}

	/** How many readings Ask would send back, all told. */
	public static function askable(): int {
		if ( ! ZML_See::table_ready() ) {
			return 0;
		}
		global $wpdb;
		$t   = ZML_See::table();
		$old = self::ASKABLE;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE {$old}", self::askable_args() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant ZML_See::TABLE; {$old} is the class constant ASKABLE, which holds the placeholders
	}

	/**
	 * Send the newest of them back through the reader, 100 at most: queued again with no use On, so the new reading never
	 * leads to anything, and their Right or Wrong cleared, because it was a mark on a reading that is no longer there.
	 *
	 * @return int how many
	 */
	public static function ask(): int {
		if ( ! self::can_ask() ) {
			return 0;
		}
		global $wpdb;
		$t   = ZML_See::table();
		$old = self::ASKABLE;
		$of  = self::askable_args();   // once: what is asked for does not move while they are sent back
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE {$old} ORDER BY id DESC LIMIT %d", array_merge( $of, array( self::ASK_MAX ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant ZML_See::TABLE; {$old} is the class constant ASKABLE, which holds the first placeholders
		$n   = 0;
		foreach ( (array) $ids as $id ) {
			$n += (int) $wpdb->query( $wpdb->prepare(
				"UPDATE {$t} SET state = 'queued', tries = 0, queued_at = %s, on_uses = '', verdict = '', verdict_at = NULL, product = NULL WHERE id = %d AND {$old}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above; {$old} holds the last placeholders here
				array_merge( array( ZML_See::stamp(), (int) $id ), $of )
			) );
		}
		if ( $n > 0 ) {
			ZML_See::ensure_cron();
		}
		return $n;
	}

	/* ── A person's label ─────────────────────────────────────────────────────────────────────────── */

	/**
	 * A press on one reading: 'right' (the draft as it is), 'save' (the fields) or 'clear'. The label is kept and its tags
	 * put on the photo, the old label's taken off. Only tags this page put on are its own: one the photo already had is
	 * neither claimed nor ever taken off, and a label whose tags could not be taken off is kept, so they still can be.
	 *
	 * @return string the notice
	 */
	public static function press( int $row_id, string $do, array $fields, int $by ): string {
		if ( $row_id <= 0 || ! ZML_See::table_ready() || ! in_array( $do, array( 'right', 'save', 'clear' ), true ) ) {
			return 'refused';
		}
		global $wpdb;
		$t   = ZML_See::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, media_id, product, product_label FROM {$t} WHERE id = %d AND ( ( state = 'read' AND product IS NOT NULL ) OR product_label LIKE %s )", $row_id, self::like( '"main_kind":"' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant ZML_See::TABLE
		if ( ! is_array( $row ) ) {
			return 'refused';
		}
		$draft   = self::decode( $row['product'] );
		$drafted = self::label_of_draft( $draft['form'] ?? null, null, self::ver_of( $draft ) );
		$old     = self::decode( $row['product_label'] );
		$had     = (string) ( $old['size'] ?? '' );
		$label   = 'right' === $do ? $drafted : ( 'save' === $do ? self::label_from( $fields, null, $had ) : null );
		if ( null === $label && 'clear' !== $do ) {
			return 'right' === $do ? 'refused' : ( null === ZML_Photo_Size::read( $fields['size'] ?? '', self::look(), $had ) ? 'look_size' : 'look_refused' );
		}
		$was  = ZML_Photo_Names::tags_put( $old );
		$want = null === $label ? array() : self::tags_for( $label );
		$add  = ZML_Photo_Names::unfinished( $old ) ? $want : array_values( array_diff( $want, $was ) );   // an unfinished name's tags may never have got there
		$off  = array_values( array_diff( $was, $want ) );
		$own  = array_values( array_intersect( $was, $want ) );
		$bad  = false;
		if ( $add || $off ) {
			$mid = ZML_See::media_row( (int) $row['media_id'] );
			if ( $mid <= 0 ) {
				$own = array();   // the photo's Media row is gone: no tags to put on or take off
			} else {
				$r = ZDZ_User_Media::apply_tags( $mid, $add, $off, $by, __( 'Label on the Photo reader page', 'zorderz' ) );
				if ( is_array( $r ) ) {
					$own = array_values( array_unique( array_merge( $own, array_intersect( $add, array_map( 'strval', (array) ( $r['added'] ?? array() ) ) ) ) ) );
				} else {
					$bad = true;
					$own = $was;   // nothing changed on the photo
				}
			}
		}
		if ( null === $label ) {
			if ( $bad ) {
				return 'look_clear_failed';
			}
			ZML_Photo_Names::drop( (int) $row['media_id'] );
			$wpdb->update( $t, array( 'product_label' => ZML_Photo_Names::CLEARED, 'product_at' => null ), array( 'id' => $row_id ) );   // no name, and no list puts one back
			return 'look_cleared';
		}
		ZML_Photo_Names::drop( (int) $row['media_id'] );
		$label['how']  = $drafted === $label ? 'right' : 'changed';
		$label['tags'] = $own;
		$wpdb->update( $t, array( 'product_label' => wp_json_encode( $label ), 'product_at' => ZML_See::stamp() ), array( 'id' => $row_id ) );
		return $bad ? 'look_no_tags' : 'look_saved';
	}

	/** The LIKE pattern for a kept look with no draft, by why: exactly how from_answer()'s array is written down. */
	private static function why_like( string $why ): string {
		global $wpdb;
		return $wpdb->esc_like( '{"form":null,"why":"' . $why . '"' ) . '%';
	}

	/** A LIKE pattern for a piece of the kept JSON, wherever it stands. */
	public static function like( string $piece ): string {
		global $wpdb;
		return '%' . $wpdb->esc_like( $piece ) . '%';
	}

	/**
	 * ASKABLE's five: a name a person took off; the reader had no look of its own, or did not know the use at all; when the
	 * reader began to ask as it does now; and a photo the first look placed.
	 */
	private static function askable_args(): array {
		return array( ZML_Photo_Names::CLEARED, self::why_like( 'off' ), self::why_like( 'hub_old' ), self::better_since(), self::why_like( 'skipped' ) );
	}

	/**
	 * Since when the reader asks with the words it uses now (UTC); a draft from before that is an older one. Each draft says
	 * which words it was asked with, and "+ex4" when the business's example photos went first (hub photo_look.py ver()).
	 * "+m…" says that the photo was compared with the business's own first, and what was learned from those. Among the newest
	 * drafts the one that was compared counts, then the one with most examples, because now and then there is no time for
	 * them. The first day there is, when there is no draft: then none is older. What the reader says of one photo is not one
	 * of its words: words_ver().
	 */
	public static function better_since(): string {
		global $wpdb;
		$t    = ZML_See::table();
		$best = '';
		$most = -1;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant ZML_See::TABLE
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT product FROM {$t} WHERE state = 'read' AND product LIKE %s ORDER BY read_at DESC, id DESC LIMIT %d", $wpdb->esc_like( '{"form":{' ) . '%', self::NEWEST_N ) ) as $json ) {
			$ver = self::words_ver( self::ver_of( self::decode( $json ) ) );
			$n   = ( preg_match( '/\+ex(\d{1,3})(?=\+|\z)/', $ver, $m ) ? (int) $m[1] : 0 ) + ( preg_match( '/\+m[0-9a-z]+(?=\+|\z)/', $ver ) ? 1000 : 0 );
			if ( '' !== $ver && $n > $most ) {
				$most = $n;
				$best = $ver;
			}
		}
		$said = '%' . $wpdb->esc_like( '"ver":' . substr( (string) wp_json_encode( $best ), 0, -1 ) );   // then what it said of that photo, if anything
		$at   = '' !== $best ? (string) $wpdb->get_var( $wpdb->prepare( "SELECT MIN( read_at ) FROM {$t} WHERE state = 'read' AND ( product LIKE %s OR product LIKE %s OR product LIKE %s OR product LIKE %s )", $said . '"}', $said . '+u_"}', $said . '+s%', $said . '+u_+s%' ) ) : '';
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return '' !== $at ? $at : '1970-01-01 00:00:00';
	}

	/**
	 * Which words a draft was asked with: its version, without the parts that speak of its own photo: how far that was
	 * turned to stand upright ("+u2"), and the size measured in it ("+s10x20"). PURE.
	 */
	public static function words_ver( string $ver ): string {
		return (string) preg_replace( '/\+(?:u[1-3]|s\d[\d.]*x\d[\d.]*(?:in|cm|mm)?)(?=\+|\z)/', '', $ver );
	}

	/** LISTED's two: a photo the first look placed, and a label that says a kind. */
	private static function listed_args(): array {
		return array( self::why_like( 'skipped' ), self::like( '"main_kind":"' ) );
	}

	/** What the list can be cut down to: '' for all, 'unnamed' for what has no name yet, a kind, 'none', or 'not_sure'. */
	public static function shows( string $show, ?array $look = null ): string {
		$look = null === $look ? self::look() : $look;
		return in_array( $show, array_merge( array( 'unnamed' ), self::keys( $look['kinds'] ), self::MORE ), true ) ? $show : '';
	}

	/**
	 * The photos the look was for or that have a name, the newest photo first.
	 *
	 * @param string $show shows(): a kind is the photo's name, or its draft's where it has no name.
	 */
	public static function rows( int $page = 1, string $show = '' ): array {
		global $wpdb;
		$t    = ZML_See::table();
		$cond = self::LISTED;
		$args = self::listed_args();
		if ( 'unnamed' === $show ) {
			$cond  .= ' AND ' . ZML_Photo_Names::NO_NAME;
			$args[] = ZML_Photo_Names::CLEARED;
		} elseif ( '' !== $show ) {
			$kind  = self::like( '"main_kind":"' . $show . '"' );
			$cond .= ' AND ( product_label LIKE %s OR ( ' . ZML_Photo_Names::NO_NAME . ' AND product LIKE %s ) )';
			array_push( $args, $kind, ZML_Photo_Names::CLEARED, $kind );
		}
		array_push( $args, self::PAGE_N, ( max( 1, $page ) - 1 ) * self::PAGE_N );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, media_id, state, read_at, product, product_label FROM {$t} WHERE {$cond} ORDER BY media_id DESC, id DESC LIMIT %d OFFSET %d", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant ZML_See::TABLE; {$cond} is made of class constants and the fixed words above, and holds the placeholders
	}

	/**
	 * How many were asked, drafted and labelled, and how many labels were the draft as it was, another one, or a list's; how
	 * many are listed and have no name; and, for each kind, how many photos show it by their name or else by their draft.
	 */
	public static function counts(): array {
		global $wpdb;
		$t      = ZML_See::table();
		$listed = self::LISTED;
		$out    = array( 'asked' => 0, 'drafted' => 0, 'labelled' => 0, 'right' => 0, 'changed' => 0, 'list' => 0, 'all' => 0, 'unnamed' => 0, 'kinds' => array() );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT state, product, product_label FROM {$t} WHERE {$listed}", self::listed_args() ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant ZML_See::TABLE; {$listed} is the class constant LISTED, which holds the placeholders
		foreach ( (array) $rows as $r ) {
			$d = self::decode( $r['product'] );
			$k = (string) ( $d['form']['main_kind'] ?? '' );
			$l = self::decode( $r['product_label'] );
			$out['all']++;
			$out['asked']   += 'read' === $r['state'] && null !== $d ? 1 : 0;
			$out['drafted'] += is_array( $d['form'] ?? null ) ? 1 : 0;
			if ( isset( $l['main_kind'] ) ) {
				$out['labelled']++;
				$out[ array( 'right' => 'right', 'list' => 'list' )[ $l['how'] ?? '' ] ?? 'changed' ]++;
				$k = (string) $l['main_kind'];
			} else {
				$out['unnamed']++;
			}
			if ( '' !== $k ) {
				$out['kinds'][ $k ] = ( $out['kinds'][ $k ] ?? 0 ) + 1;
			}
		}
		return $out;
	}

	/* ── In words ─────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * What the latest readings say of a photo the first look did not place: "Planters: Porch planter, 12 x 36 in" by its name,
	 * "Planters: Porch planter?" by the reader's draft. '' when it shows none of the business's kinds: then it is Something else, or Not
	 * sure, as the first look says.
	 *
	 * @param string $first The first look's label.
	 */
	public static function seen( string $first, $product, $product_label, ?array $look = null ): string {
		$look  = null === $look ? self::look() : $look;
		$kinds = self::labels( $look['kinds'] );
		if ( ! $kinds || ! in_array( $first, array( 'other', 'not_sure' ), true ) ) {
			return '';
		}
		$label = self::decode( $product_label );
		$named = isset( $label['main_kind'] );
		$form  = self::decode( $product )['form'] ?? null;
		$kind  = (string) ( $named ? $label['main_kind'] : ( $form['main_kind'] ?? '' ) );
		if ( ! $named && 'not_sure' === $kind && (int) ( $form['count'] ?? 0 ) > 0 ) {
			/* translators: %s: what the business calls its product look, e.g. "Planters". */
			return sprintf( __( '%s: not sure which kind', 'zorderz' ), $look['label'] );
		}
		/* translators: 1: what the business calls its product look, e.g. "Planters", 2: a kind of it. */
		return isset( $kinds[ $kind ] ) ? sprintf( __( '%1$s: %2$s', 'zorderz' ), $look['label'], $kinds[ $kind ] ) . ( $named ? self::size_part( (string) ( $label['size'] ?? '' ), '', $look ) : '?' ) : '';
	}

	/**
	 * One draft: "Porch planter x2, about 12 x 36 in · looks fitted? · also: Step planter". About: the reader measured it in
	 * the photo ($ver, the draft's version, says so). Usually: the size its kind comes in.
	 */
	public static function draft_words( ?array $form, ?array $look = null, string $ver = '' ): string {
		$look = null === $look ? self::look() : $look;
		if ( ! is_array( $form ) ) {
			return '';
		}
		$main = (string) ( $form['main_kind'] ?? '' );
		$also = array_diff( (array) ( $form['kinds_seen'] ?? array() ), array( $main ) );
		if ( in_array( $main, array( '', 'none', 'not_sure' ), true ) ) {
			return self::with_also( 'none' === $main ? $look['none'] : __( 'Not sure', 'zorderz' ), $also, $look );
		}
		$bits = array();
		foreach ( $look['questions'] as $q ) {
			$a = (string) ( $form[ $q['key'] ] ?? '' );
			if ( 'not_sure' === $a && $q['person'] ) {
				/* translators: %s: a question about a photo, e.g. "Filled". */
				$bits[] = sprintf( __( '%s: not sure', 'zorderz' ), $q['label'] );
			}
			foreach ( $q['options'] as $o ) {
				if ( $o['key'] === $a && ( '' !== $o['draft'] || $q['person'] ) ) {
					$bits[] = '' !== $o['draft'] ? $o['draft'] : $o['label'];
				}
			}
		}
		$size = ZML_Photo_Size::of_draft( $form, $ver, $look );
		return self::with_also( self::kind_words( $main, (int) ( $form['count'] ?? 0 ), $look ) . self::size_part( $size['size'], $size['how'], $look ) . ( $bits ? ' · ' . implode( ', ', $bits ) . '?' : '' ), $also, $look );
	}

	/**
	 * One label: "Porch planter x2, 12 x 36 in · Fitted · also: Step planter". A list's name without a size says the usual
	 * one of its kind; a person who left it out meant to.
	 */
	public static function label_words( ?array $l, ?array $look = null ): string {
		$look = null === $look ? self::look() : $look;
		if ( ! isset( $l['main_kind'] ) ) {
			return '';
		}
		if ( 'none' === $l['main_kind'] ) {
			return $look['none'];
		}
		$bits = array();
		foreach ( self::person_questions( $look ) as $q ) {
			$a = (string) ( $l['answers'][ $q['key'] ] ?? '' );
			if ( 'not_sure' === $a ) {
				/* translators: %s: a question about a photo, e.g. "Filled". */
				$bits[] = sprintf( __( '%s: not sure', 'zorderz' ), $q['label'] );
			} elseif ( isset( self::labels( $q['options'] )[ $a ] ) ) {
				$bits[] = self::labels( $q['options'] )[ $a ];
			}
		}
		$size = (string) ( $l['size'] ?? '' );
		$how  = '' === $size && 'list' === ( $l['how'] ?? '' ) ? 'usual' : '';
		$size = 'usual' === $how ? ZML_Photo_Size::usual( (string) $l['main_kind'], $look ) : $size;
		return self::with_also( self::kind_words( (string) $l['main_kind'], (int) ( $l['count'] ?? 0 ), $look ) . self::size_part( $size, $how, $look ) . ( $bits ? ' · ' . implode( ', ', $bits ) : '' ), (array) ( $l['kinds_also'] ?? array() ), $look );
	}

	/** A kind that has left the lists since is shown by its key. A count of 0 was not counted: a list need not say it. */
	private static function kind_words( string $kind, int $count, array $look ): string {
		return ( self::labels( $look['kinds'] )[ $kind ] ?? $kind ) . ( $count > 0 ? ' x' . $count : '' );
	}

	/** ", 12 x 36 in", ", about 12 x 36 in" (how: photo), ", usually 12 x 36 in" (usual); '' for no size. */
	private static function size_part( string $size, string $how, array $look ): string {
		$w = ZML_Photo_Size::words( $size, $look );
		if ( '' === $w ) {
			return '';
		}
		/* translators: %s: a size measured in a photo, e.g. "12 x 36 in". */
		$about = __( 'about %s', 'zorderz' );
		/* translators: %s: the size a kind of product usually has, e.g. "12 x 36 in". */
		$usual = __( 'usually %s', 'zorderz' );
		return ', ' . ( 'photo' === $how ? sprintf( $about, $w ) : ( 'usual' === $how ? sprintf( $usual, $w ) : $w ) );
	}

	private static function with_also( string $words, array $also, array $look ): string {
		$names = array();
		foreach ( $also as $k ) {
			$names[] = self::labels( $look['kinds'] )[ (string) $k ] ?? (string) $k;
		}
		/* translators: %s: other kinds of product in the photo. */
		return $words . ( $names ? ' · ' . sprintf( __( 'also: %s', 'zorderz' ), implode( ', ', $names ) ) : '' );
	}

	private static function why_words( string $why ): string {
		$w = array(
			'skipped' => __( 'Not looked at: the first look placed the photo', 'zorderz' ),
			'time'    => __( 'No draft: no time left', 'zorderz' ),
			'shrink'  => __( 'No draft: the copy could not be made', 'zorderz' ),
			'busy'    => __( 'No draft: the reader was busy', 'zorderz' ),
			'call'    => __( 'No draft: the model did not answer', 'zorderz' ),
			'form'    => __( 'No draft: the answer was off the form', 'zorderz' ),
			'hub_old' => __( 'No draft: the Charts hub needs an update', 'zorderz' ),
			'shape'   => __( 'No draft: the answer was not on the lists', 'zorderz' ),
			'off'     => __( 'No draft: the reader has no product look of its own yet', 'zorderz' ),
		);
		return $w[ $why ] ?? __( 'No draft', 'zorderz' );
	}

	/* ── The page's section ───────────────────────────────────────────────────────────────────────── */

	/** A press (POST), each with its own nonce, checked here. @return string the notice, '' when nothing was asked */
	public static function handle_post( array $p, array $files = array() ): string {
		if ( isset( $p['zml_names'] ) ) {
			return ZML_Photo_Names::handle_post( $p, $files );
		}
		if ( ! isset( $p['zml_look'] ) && ! isset( $p['zml_look_ask'] ) ) {
			return '';
		}
		$nonce = is_string( $p['_zml_look'] ?? null ) ? $p['_zml_look'] : '';
		if ( ! current_user_can( ZML_See::CAP ) || '' === $nonce ) {
			return 'refused';
		}
		if ( isset( $p['zml_look_ask'] ) ) {
			if ( ! wp_verify_nonce( $nonce, self::ASK_NONCE ) || ! self::can_ask() ) {
				return 'refused';
			}
			self::$asked = self::ask();
			return 'look_asked';
		}
		$row  = $p['row'] ?? null;
		$do   = $p['look_do'] ?? null;
		$ans  = $p['q'] ?? array();
		$also = $p['kinds_also'] ?? array();
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) || ! is_string( $do ) || ! ( is_string( $row ) || is_int( $row ) ) || ! preg_match( '/\A\d{1,18}\z/', (string) $row )
			|| ! is_array( $ans ) || ! is_array( $also ) || ! is_string( $p['main_kind'] ?? '' ) || ! is_string( $p['count'] ?? '' ) || ! is_string( $p['size'] ?? '' ) ) {
			return 'refused';   // an array where a word goes is refused, never cast
		}
		return self::press( (int) $row, $do, array(
			'main_kind'  => wp_unslash( $p['main_kind'] ?? '' ),
			'count'      => wp_unslash( $p['count'] ?? '' ),
			'answers'    => wp_unslash( $ans ),
			'kinds_also' => array_values( wp_unslash( $also ) ),
			'size'       => wp_unslash( $p['size'] ?? '' ),
		), get_current_user_id() );
	}

	public static function notice_html( string $notice ): string {
		if ( 'names' === $notice ) {
			return ZML_Photo_Names::notice_html();
		}
		$w = array(
			'look_saved'        => array( 'success', __( 'Label saved, and the photo tagged.', 'zorderz' ) ),
			'look_no_tags'      => array( 'warning', __( 'Label saved, but the photo could not be tagged. Try Save again.', 'zorderz' ) ),
			'look_cleared'      => array( 'success', __( 'Label cleared, and its tags taken off the photo.', 'zorderz' ) ),
			'look_clear_failed' => array( 'error', __( 'The tags could not be taken off the photo, so the label was kept. Try Clear again.', 'zorderz' ) ),
			/* translators: 1: the highest count, 2: how many other kinds. */
			'look_refused'      => array( 'error', sprintf( __( 'That label was not saved. Pick a kind (or that there is none), a count of 1 to %1$d, an answer to each question, and at most %2$d other kinds.', 'zorderz' ), self::COUNT_MAX, self::SEEN_MAX ) ),
			'look_size'         => array( 'error', __( 'That label was not saved.', 'zorderz' ) . ' ' . ZML_Photo_Size::say( self::look() ) ),
			/* translators: 1: how many readings, 2: photos a run, 3: minutes between runs. */
			'look_asked'        => array( 'success', sprintf( __( 'Sent back to the reader: %1$d. They are read at its own pace (%2$d every %3$d minutes), newest first, after any new photo, and each draft shows up here when it is read. Any Right or Wrong on their old readings was cleared.', 'zorderz' ), (int) self::$asked, ZML_See::PER_RUN, (int) ( ZML_See::EVERY_S / 60 ) ) ),
		);
		return isset( $w[ $notice ] ) ? '<div class="notice notice-' . esc_attr( $w[ $notice ][0] ) . '"><p>' . esc_html( $w[ $notice ][1] ) . '</p></div>' : '';
	}

	private static function options( array $words, string $sel, bool $choose = false ): string {
		$h = $choose ? '<option value="" selected>' . esc_html__( 'Choose…', 'zorderz' ) . '</option>' : '';
		foreach ( $words as $k => $w ) {
			$h .= '<option value="' . esc_attr( $k ) . '"' . ( ! $choose && (string) $k === $sel ? ' selected' : '' ) . '>' . esc_html( $w ) . '</option>';
		}
		return $h;
	}

	/** The section on the Photo reader page. Nothing at all while no look is set up. Kinds and counts: no person is named. */
	public static function render( int $page, bool $ready, string $show = '', ?array $wait = null ): string {
		$look = self::look();
		if ( ! $look['kinds'] ) {
			return '';
		}
		$show = self::shows( $show, $look );
		$wait = $wait ?? ZML_Photo_Names::waiting( $ready );
		$h    = '<h2 id="look">' . esc_html( $look['label'] ) . '</h2>';
		if ( ! self::door() ) {
			$h .= '<p>' . esc_html( self::why_not() ) . '</p>';
			if ( ! $ready ) {
				return $h;
			}
			$c  = self::counts();   // a list can name photos without a reader
			$h .= ZML_Photo_Names::html( $look, $wait, $c['list'] );
			return $c['all'] > 0 ? $h . self::list_html( $page, $show, $c, $look ) : $h;
		}
		/* translators: 1: what the look is called, e.g. "Planters", 2: what it looks for, e.g. "planters on porches and steps". */
		$h .= '<p>' . esc_html( sprintf( __( 'While %1$s is on Watch only, a photo that shows no sign, trailer, or paperwork gets a second look, about %2$s only. The reader\'s draft is shown here, and nothing else is done with it. Press Right when the draft is right. If it is not, set what the photo shows and press Save. The label is kept, and the photo is tagged in Media. Clear takes a label and its tags off. A question mark is the reader\'s own guess: look at the photo before you press Right.', 'zorderz' ), $look['label'], '' !== $look['about'] ? $look['about'] : $look['label'] )
			. ( ZML_Photo_Size::on( $look ) ? ' ' . __( '"About" is a size measured in the photo; "usually" is the one that kind comes in.', 'zorderz' ) : '' ) ) . '</p>';
		if ( ! $ready ) {
			return $h;
		}
		$c = self::counts();
		/* translators: 1: asked, 2: drafted, 3: labelled, 4: labelled as drafted, 5: labelled differently. */
		$h .= '<p>' . esc_html( sprintf( __( 'Asked: %1$d. Drafted: %2$d. Labelled: %3$d (right as drafted: %4$d; changed: %5$d).', 'zorderz' ), $c['asked'], $c['drafted'], $c['labelled'], $c['right'], $c['changed'] )
			/* translators: %d: how many photos. */
			. ( $c['list'] > 0 ? ' ' . sprintf( __( 'Named from a list: %d.', 'zorderz' ), $c['list'] ) : '' ) ) . '</p>';
		$h .= ZML_Photo_Names::html( $look, $wait, $c['list'] );
		$h .= self::ask_html( $look );
		return $h . self::list_html( $page, $show, $c, $look );
	}

	/** The list's kinds with how many photos each has, as links; what has no name yet among them. */
	private static function show_html( array $c, string $show, array $look ): string {
		/* translators: %d: how many photos. */
		$all = array( '' => sprintf( __( 'All: %d', 'zorderz' ), $c['all'] ), 'unnamed' => sprintf( __( 'No name yet: %d', 'zorderz' ), $c['unnamed'] ) );
		foreach ( self::labels( $look['kinds'] ) + array( 'none' => $look['none'], 'not_sure' => __( 'Not sure', 'zorderz' ) ) as $k => $w ) {
			if ( ( $c['kinds'][ $k ] ?? 0 ) > 0 || $k === $show ) {
				$all[ $k ] = $w . ': ' . (int) ( $c['kinds'][ $k ] ?? 0 );
			}
		}
		$a = array();
		foreach ( $all as $k => $w ) {
			$a[] = (string) $k === $show ? '<strong aria-current="true">' . esc_html( $w ) . '</strong>' : '<a href="' . esc_url( self::show_url( (string) $k ) . '#look-list' ) . '">' . esc_html( $w ) . '</a>';
		}
		return '<p id="look-list">' . esc_html__( 'Show:', 'zorderz' ) . ' ' . implode( ' &middot; ', $a ) . '</p>';
	}

	private static function show_url( string $show ): string {
		return '' === $show ? ZML_See::page_url() : add_query_arg( 'look_show', $show, ZML_See::page_url() );
	}

	/** The photos, each with its draft, its label and the form that sets it. */
	private static function list_html( int $page, string $show, array $c, array $look ): string {
		$h      = self::guide_html( $look ) . self::show_html( $c, $show, $look );
		$rows   = self::rows( $page, $show );
		$thumbs = ZML_See::thumbs( array_column( $rows, 'media_id' ) );
		$nonce  = wp_create_nonce( self::NONCE );
		$sizes  = '';
		foreach ( ZML_Photo_Size::offered( $look ) as $z ) {
			$sizes .= '<option value="' . esc_attr( ZML_Photo_Size::typed( $z, $look ) ) . '">';
		}
		$h     .= '' !== $sizes ? '<datalist id="zml-look-sizes">' . $sizes . '</datalist>' : '';   // to pick from; any other may be typed
		$h     .= '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Photo', 'zorderz' ), __( 'The reader\'s draft', 'zorderz' ), __( 'The label', 'zorderz' ), __( 'Right, or set it', 'zorderz' ) ) as $w ) {
			$h .= '<th>' . esc_html( $w ) . '</th>';
		}
		$h .= '</tr></thead><tbody>';
		if ( ! $rows ) {
			$h .= '<tr><td colspan="4">' . ( '' === $show ? esc_html__( 'No drafts yet.', 'zorderz' ) : esc_html__( 'None.', 'zorderz' ) ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			$d     = self::decode( $r['product'] );
			$form  = is_array( $d['form'] ?? null ) ? $d['form'] : null;
			$l     = self::decode( $r['product_label'] );
			$l     = isset( $l['main_kind'] ) ? $l : null;
			$how   = array( 'right' => ' ' . __( '(as drafted)', 'zorderz' ), 'list' => ' ' . __( '(named from your list)', 'zorderz' ) );
			$label = null !== $l ? self::label_words( $l, $look ) . ( $how[ $l['how'] ?? '' ] ?? '' ) : '-';
			$said  = null !== $form ? self::draft_words( $form, $look, self::ver_of( $d ) ) : ( 'named' === $r['state'] ? __( 'Not read', 'zorderz' ) : self::why_words( (string) ( $d['why'] ?? '' ) ) );
			$h    .= '<tr><td>' . ZML_See::thumb_html( $thumbs[ (int) $r['media_id'] ] ?? '', 160, 120 ) . '</td>';
			$h    .= '<td>' . esc_html( $said ) . '</td>';
			$h    .= '<td>' . esc_html( $label ) . '</td><td>' . self::form_html( (int) $r['id'], $nonce, $form, $l, $look, self::ver_of( $d ) ) . '</td></tr>';
		}
		return $h . '</tbody></table>' . ZML_See::pager( 'look_page', $page, count( $rows ) >= self::PAGE_N, '#look', self::show_url( $show ) );
	}

	/** One reading's form. Save is its first button, so Enter in a field keeps what was typed. */
	private static function form_html( int $id, string $nonce, ?array $form, ?array $label, array $look, string $ver = '' ): string {
		$draft = self::label_of_draft( $form, $look, $ver );
		$base  = null !== $label ? $label : $draft;
		$pick  = null === $base;   // no draft and no label: the person chooses, and nothing is set for them
		$kinds = self::labels( $look['kinds'] );
		$h     = '<form method="post"><input type="hidden" name="_zml_look" value="' . esc_attr( $nonce ) . '"><input type="hidden" name="row" value="' . $id . '"><input type="hidden" name="zml_look" value="1">';
		$h    .= '<select name="main_kind" aria-label="' . esc_attr__( 'Main kind', 'zorderz' ) . '">' . self::options( $kinds + array( 'none' => $look['none'] ), (string) ( $base['main_kind'] ?? '' ), $pick ) . '</select> ';
		$h    .= '<input type="number" name="count" min="0" max="' . (int) self::COUNT_MAX . '" value="' . ( 'none' === ( $base['main_kind'] ?? '' ) ? 0 : max( 1, (int) ( $base['count'] ?? 1 ) ) ) . '" style="width:4em" aria-label="' . esc_attr__( 'How many', 'zorderz' ) . '"> ';
		if ( ZML_Photo_Size::on( $look ) || isset( $base['size'] ) ) {
			/* translators: %s: a unit, in full, e.g. "inches". */
			$say = sprintf( __( 'Size, width x height in %s', 'zorderz' ), ZML_Photo_Size::unit_words( $look ) );
			$its = ZML_Photo_Size::typed( (string) ( $base['size'] ?? '' ), $look );   // the box is as wide as what stands in it, with room for the list's arrow
			$h  .= '<input type="text" name="size" list="zml-look-sizes" maxlength="' . (int) ZML_Photo_Size::TYPED_MAX . '" placeholder="' . esc_attr__( 'Size', 'zorderz' ) . '" value="' . esc_attr( $its ) . '" style="width:' . ( 5 + max( 12, mb_strlen( $its ) ) ) . 'ch" aria-label="' . esc_attr( $say ) . '" title="' . esc_attr( $say ) . '"> ';
		}
		foreach ( self::person_questions( $look ) as $q ) {
			$h .= '<select name="q[' . esc_attr( $q['key'] ) . ']" aria-label="' . esc_attr( $q['label'] ) . '">';
			/* translators: %s: a question about a photo, e.g. "Filled". */
			$h .= self::options( self::labels( $q['options'] ) + array( 'none' => sprintf( __( '%s: does not apply', 'zorderz' ), $q['label'] ), 'not_sure' => sprintf( __( '%s: not sure', 'zorderz' ), $q['label'] ) ), (string) ( $base['answers'][ $q['key'] ] ?? 'not_sure' ) ) . '</select> ';
		}
		$h .= '<br><select name="kinds_also[]" multiple size="3" aria-label="' . esc_attr__( 'Other kinds in the photo', 'zorderz' ) . '">';
		foreach ( $kinds as $k => $w ) {
			$h .= '<option value="' . esc_attr( $k ) . '"' . ( in_array( $k, (array) ( $base['kinds_also'] ?? array() ), true ) ? ' selected' : '' ) . '>' . esc_html( $w ) . '</option>';
		}
		$h .= '</select><br><button class="button" name="look_do" value="save">' . esc_html__( 'Save', 'zorderz' ) . '</button>';
		if ( null !== $draft ) {
			$h .= ' <button class="button button-primary" name="look_do" value="right">' . esc_html__( 'Right (as drafted)', 'zorderz' ) . '</button>';
		}
		if ( null !== $label ) {
			$h .= ' <button class="button" name="look_do" value="clear">' . esc_html__( 'Clear', 'zorderz' ) . '</button>';
		}
		return $h . '</form>';
	}

	/** The readings that never got the look, and the button that sends them back. */
	private static function ask_html( array $look ): string {
		$n = self::askable();
		if ( $n <= 0 ) {
			return '';
		}
		/* translators: %d: how many readings. */
		$h = '<form method="post"><p>' . esc_html( sprintf( self::older()
			? __( 'Readings without a name that never got this look, or got it before the reader\'s words for it were changed: %d.', 'zorderz' )
			: __( 'Readings that never got this look, because it was not on yet or the reader had none of its own (it called them something else, or was not sure): %d.', 'zorderz' ), $n ) ) . ' ';
		if ( ! self::can_ask() ) {
			/* translators: %s: what the look is called, e.g. "Planters". */
			return $h . esc_html( sprintf( __( 'Set %s to Watch only to ask about them.', 'zorderz' ), $look['label'] ) ) . '</p></form>';
		}
		$h .= '<input type="hidden" name="zml_look_ask" value="1">' . wp_nonce_field( self::ASK_NONCE, '_zml_look', true, false );
		$h .= '<button class="button">' . esc_html__( 'Ask about them', 'zorderz' ) . '</button> ';
		/* translators: %d: how many readings. */
		return $h . esc_html( sprintf( __( '(the newest %d a press, read at the reader\'s own pace; nothing is done with them but the draft)', 'zorderz' ), self::ASK_MAX ) ) . '</p></form>';
	}

	/** Is one of them a draft from an older reader? */
	private static function older(): bool {
		global $wpdb;
		$t = ZML_See::table();
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE state = 'read' AND product LIKE %s AND read_at < %s LIMIT 1", $wpdb->esc_like( '{"form":{' ) . '%', self::better_since() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant ZML_See::TABLE
	}

	/** What each kind looks like, in the business's own words, for whoever labels. */
	private static function guide_html( array $look ): string {
		$li = '';
		foreach ( $look['kinds'] as $k ) {
			$li .= '' !== $k['look'] ? '<li><strong>' . esc_html( $k['label'] ) . '</strong>: ' . esc_html( $k['look'] ) . '</li>' : '';
		}
		return '' !== $li ? '<details><summary>' . esc_html__( 'What each kind looks like', 'zorderz' ) . '</summary><ul style="list-style:disc;margin-left:1.5em">' . $li . '</ul></details>' : '';
	}
}
