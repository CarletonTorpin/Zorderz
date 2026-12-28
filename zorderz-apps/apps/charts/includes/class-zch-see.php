<?php
/**
 * The door from Media's photo reader to the hub's (op see_read): what one photo shows, worked out on the business's own
 * computer.
 *
 *   filter  zdz_see_read( null, $request ) -> answer | null | WP_Error
 *           $request: image_b64  one JPEG that Media redrew (upright, small, no metadata)
 *                     mime       'image/jpeg'
 *                     words      the names that make a sign or a trailer the business's own, up to 20 (Media has the list)
 *                     kinds      the uses that are not off: sign, trailer, paper, product
 *
 * The sealed block is see_only: see_read and health, nothing of the business's records. Media decides which photos are
 * read and keeps the reading; nothing here keeps the picture, and the audit line never holds a picture or what was read.
 * A read is filed under the user 'wp_see': it is Media's own pass, never a person's.
 *
 * Media reads the three answers as follows:
 *   null      nobody answers now: the photo keeps its tries and waits, and the pass stops. For: no hub here; a hub that
 *             is asleep or silent for the whole wait, or whose model or text reader is not answering (not asked again for
 *             5 minutes: the hub's own trouble never costs a photo its tries); a hub that does not read photos, has it
 *             switched off, or has no text reader (an hour); a busy hub; an account in Privacy View signed in here.
 *   WP_Error  this photo could not be read: one try is spent. For: a request that is not one, a picture the hub refused
 *             or over 2 MB, one its readers could not make sense of. When the hub itself failed (an answer off the form, a
 *             code this door does not know) a try is spent as well, so one photo can never hold the queue, and the hub is
 *             left alone for 5 minutes, so its fault cannot run through every photo.
 *   array     { form, words_found, reader_ver, model, ms }, held to the closed FORM here; words_found holds only words
 *             the request held. which_trailer is a trailer's key in the business's catalog, or neither or not_sure: its
 *             shape is checked here, and Media knows which trailers there are.
 *
 * THE PRODUCT LOOK. When the use 'product' is asked, the hub gives a photo it did not place (not a sign, a trailer or
 * paperwork) a second look at the business's own products, and the answer also carries product, product_why and
 * product_ver. What the products are and what is asked of them is the business's, in its catalog (photo_look), which the
 * hub and Media each read for themselves; so this door checks the SHAPE of a look (product()) and Media holds it to its
 * own closed lists. One off its shape is dropped (product null, why 'shape') and never costs the photo its reading.
 * 'product' goes only to a hub whose health answer says it takes the look. The photo is otherwise read without it, why
 * 'off' (the hub's catalog names no products) or 'hub_old' (it does not know the use). A request without 'product' gets
 * an answer without those three fields.
 *
 * Never an account in Privacy View: if one is signed in where the pass runs, nothing is sent.
 *
 * @package Zorderz\Charts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCH_See {
	const CALLER          = 'app:zml';
	const USER            = 'wp_see';
	const SKIP_AFTER_FAIL = 300;       // nobody waits for a read: a sleeping hub is asked again in 5 minutes.
	const HEALTH_WAIT     = 6;
	const WAIT            = 20;        // the call waits this long ...
	const HUB_SECONDS     = 15;        // ... and the hub is told it has this long, so its answer has time to come back.
	const MAX_B64         = 2796204;   // 2 MB decoded, the hub's own cap.
	const WORDS_MAX       = 20;
	const WORD_LEN        = 40;
	const TAG_LEN         = 64;
	const MS_MAX          = 600000;
	const KINDS           = array( 'sign', 'trailer', 'paper', 'product' );
	const BUSY            = array( 'see_busy', 'rate_limited' );
	const HUB_DOWN        = array( 'see_unavailable' );
	/** The hub does not know the op, has it off or not ready, or was given too few seconds: never this photo's fault. */
	const HUBS_FAULT      = array( 'bad_request', 'forbidden', 'see_off', 'see_not_ready', 'see_time' );
	/** The photo's own: a try spent, and no rest. */
	const THIS_PHOTO      = array( 'see_bad', 'see_too_big', 'see_model', 'see_vision' );

	/** The closed form: what a photo shows. Media checks the same lists again. */
	const FORM = array(
		'what'      => array( 'yard_sign', 'trailer', 'paperwork', 'none_of_these', 'not_sure' ),
		'standing'  => array( 'in_the_ground', 'not_in_the_ground', 'not_a_sign', 'not_sure' ),
		'paper_is'  => array( 'handwritten_notes', 'printed_form_filled_by_hand', 'printed_form', 'receipt_or_invoice', 'not_paperwork', 'other' ),
		'has_sizes' => array( 'yes', 'no' ),
	);
	/** ... and which_trailer: a trailer's key in the business's catalog, or 'neither' or 'not_sure', which read the same way. */
	const TRAILER = '/^[a-z][a-z0-9_]{0,23}$/D';

	/** The product look: its three fixed keys, then one key for each question of the business's catalog. */
	const LOOK_FIXED    = array( 'main_kind', 'kinds_seen', 'count' );
	const LOOK_RESERVED = array( 'none', 'not_sure', 'neither', 'main_kind', 'kinds_seen', 'count' );   // never a kind's or a question's key.
	const LOOK_NO_KIND  = array( 'none', 'not_sure' );                                                  // what main_kind may say instead of a kind.
	const LOOK_FIRST    = array( 'none_of_these', 'not_sure' );                                         // the first look's answers that get the second look.
	const LOOK_WHY      = array( 'read', 'skipped', 'time', 'shrink', 'busy', 'call', 'form', 'off', 'hub_old', 'shape' );
	const LOOK_SLUG     = '/^[a-z][a-z0-9_]{0,31}$/D';
	const LOOK_ASKS     = 6;
	const LOOK_COUNT    = 20;
	const LOOK_SEEN     = 6;

	/** The access block for the hub: see_read and health only. */
	public static function block(): array {
		return ZCH_Door::block( self::CALLER, 'see_only', array( 'see_read' ) );
	}

	/* ── the request ────────────────────────────────────────────────────── */

	/** The words as sent: strings, spaces made one, at most 20 of 40 characters, each once. Null when it is not such a list. */
	private static function words( $raw ): ?array {
		if ( ! is_array( $raw ) || count( $raw ) > self::WORDS_MAX ) {
			return null;
		}
		$out = array();
		foreach ( $raw as $w ) {
			if ( ! is_string( $w ) ) {
				return null;
			}
			$w = trim( (string) preg_replace( '/\s+/u', ' ', $w ) );
			if ( '' === $w || mb_strlen( $w ) > self::WORD_LEN || preg_match( '/[\x00-\x1F\x7F]/', $w ) ) {
				return null;
			}
			if ( ! in_array( $w, $out, true ) ) {
				$out[] = $w;
			}
		}
		return $out;
	}

	/** The request as it is sent: known keys only. Null when it is not a request; 'too_big' over 2 MB. */
	public static function clean( $req ) {
		if ( ! is_array( $req ) || 'image/jpeg' !== ( $req['mime'] ?? 'image/jpeg' ) ) {
			return null;
		}
		$b64 = $req['image_b64'] ?? null;
		if ( ! is_string( $b64 ) || '' === $b64 ) {
			return null;
		}
		if ( strlen( $b64 ) > self::MAX_B64 ) {
			return 'too_big';
		}
		$bytes = base64_decode( $b64, true );
		if ( false === $bytes || "\xff\xd8\xff" !== substr( $bytes, 0, 3 ) ) {
			return null;
		}
		unset( $bytes );
		$words = self::words( $req['words'] ?? array() );
		$kinds = $req['kinds'] ?? array();
		if ( null === $words || ! is_array( $kinds ) || array_diff( array_filter( $kinds, 'is_string' ), self::KINDS ) || count( array_filter( $kinds, 'is_string' ) ) !== count( $kinds ) ) {
			return null;
		}
		return array(
			'image' => 'data:image/jpeg;base64,' . $b64,
			'words' => $words,
			'kinds' => array_values( array_unique( $kinds ) ),
		);
	}

	/* ── the answer ─────────────────────────────────────────────────────── */

	private static function fold( string $s ): string {
		return mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $s ) ) );
	}

	/** A version or a model's name: letters, digits and . _ : / @ + - only. Never free text. */
	private static function tag( $v ): string {
		return is_string( $v ) || is_int( $v ) || is_float( $v ) ? substr( (string) preg_replace( '/[^A-Za-z0-9._:\/@+\-]/', '', (string) $v ), 0, self::TAG_LEN ) : '';
	}

	/**
	 * The product form, its shape checked: main_kind (a kind's key, 'none' or 'not_sure'), kinds_seen (up to 6 kinds' keys,
	 * each kept once), count (a whole number, 0 to 20) and up to 6 questions, each with one word for its answer. Null when it
	 * is not one. Whether the kinds and the questions are the business's is for Media to say.
	 */
	public static function product( $v ): ?array {
		if ( ! is_array( $v ) || count( $v ) < count( self::LOOK_FIXED ) || count( $v ) > count( self::LOOK_FIXED ) + self::LOOK_ASKS ) {
			return null;
		}
		$slug = function ( $x ): bool {
			return is_string( $x ) && 1 === preg_match( self::LOOK_SLUG, $x );
		};
		$kind = function ( $x ) use ( $slug ): bool {
			return $slug( $x ) && ! in_array( $x, self::LOOK_RESERVED, true );
		};
		$main = $v['main_kind'] ?? null;
		$n    = $v['count'] ?? null;
		$seen = $v['kinds_seen'] ?? null;
		if ( ( ! $kind( $main ) && ! in_array( $main, self::LOOK_NO_KIND, true ) ) || ! is_int( $n ) || $n < 0 || $n > self::LOOK_COUNT ) {
			return null;
		}
		if ( ! is_array( $seen ) || count( $seen ) > self::LOOK_SEEN || array_values( $seen ) !== $seen || count( array_filter( $seen, $kind ) ) !== count( $seen ) ) {
			return null;
		}
		$out = array( 'main_kind' => $main, 'kinds_seen' => array_values( array_unique( $seen ) ), 'count' => $n );
		foreach ( array_diff_key( $v, $out ) as $k => $a ) {
			if ( ! $kind( $k ) || ! $slug( $a ) ) {
				return null;
			}
			$out[ $k ] = $a;
		}
		return $out;
	}

	/**
	 * The hub's answer, held to the closed form. Null when it is off the form. $asked: did Media ask for the product use?
	 * $why: why it was then not sent to the hub ('' = it was sent).
	 */
	public static function answer( $d, array $words, bool $asked = false, string $why = '' ): ?array {
		if ( ! is_array( $d ) || ! is_array( $d['form'] ?? null ) || ! is_array( $d['words_found'] ?? null ) ) {
			return null;
		}
		$form = array();
		foreach ( self::FORM as $k => $allowed ) {
			$v = $d['form'][ $k ] ?? null;
			if ( ! is_string( $v ) || ! in_array( $v, $allowed, true ) ) {
				return null;
			}
			$form[ $k ] = $v;
		}
		$trailer = $d['form']['which_trailer'] ?? null;
		if ( ! is_string( $trailer ) || ! preg_match( self::TRAILER, $trailer ) ) {
			return null;
		}
		$form['which_trailer'] = $trailer;
		$by                    = array();
		foreach ( $words as $w ) {
			$by[ self::fold( $w ) ] = $w;
		}
		$found = array();
		foreach ( $d['words_found'] as $w ) {
			if ( ! is_string( $w ) || ! isset( $by[ self::fold( $w ) ] ) ) {
				return null;                                     // a word the request did not hold.
			}
			$found[ $by[ self::fold( $w ) ] ] = $by[ self::fold( $w ) ];
		}
		$ms = $d['ms'] ?? 0;
		if ( ! is_int( $ms ) || $ms < 0 ) {
			return null;
		}
		$out = array(
			'form'        => $form,
			'words_found' => array_values( $found ),
			'reader_ver'  => self::tag( $d['reader_ver'] ?? '' ),
			'model'       => self::tag( $d['model'] ?? '' ),
			'ms'          => min( self::MS_MAX, $ms ),
		);
		if ( ! $asked ) {
			return $out;
		}
		// The reading never fails for its product part.
		$p = null;
		if ( '' !== $why ) {
			if ( ! in_array( $form['what'], self::LOOK_FIRST, true ) ) {
				$why = 'skipped';                                    // as the hub's own first look would have said.
			}
		} else {
			$why = is_string( $d['product_why'] ?? null ) && in_array( $d['product_why'], self::LOOK_WHY, true ) ? $d['product_why'] : 'shape';
			$p   = self::product( $d['product'] ?? null );
			if ( ( null === $p ) === ( 'read' === $why ) || ( null === $p && null !== ( $d['product'] ?? null ) ) ) {
				$p   = null;                                         // "read" without a look, a look without "read", or one off its shape.
				$why = 'shape';
			}
		}
		return $out + array( 'product' => $p, 'product_why' => $why, 'product_ver' => null === $p ? '' : self::tag( $d['product_ver'] ?? '' ) );
	}

	/* ── can the hub read? ──────────────────────────────────────────────── */

	/** Null when this hub reads what photos show, else 'busy', 'asleep' or 'old'. What it says of the product look is kept too. */
	private static function ready( $client ): ?string {
		return ZCH_Door::ready(
			$client,
			'see',
			'see',
			self::block(),
			self::USER,
			self::HEALTH_WAIT,
			function ( array $row ): bool {
				$says = $row['product'] ?? null;
				update_option( 'zch_see_look', in_array( $says, array( 'on', 'off' ), true ) ? $says : 'hub_old', false );
				return 'ready' === ( $row['vision'] ?? '' );
			}
		);
	}

	/** Does the hub, as last seen, take the product look? 'on'; 'off': its catalog names no products; 'hub_old': it does not know it. */
	public static function hub_look(): string {
		$l = get_option( 'zch_see_look', '' );
		return in_array( $l, array( 'on', 'off' ), true ) ? $l : 'hub_old';
	}

	/** The hub was found not to read: what it said before no longer counts. */
	private static function forget(): void {
		ZCH_Door::wake( 'zch_see_ready' );
		delete_option( 'zch_see_look' );
	}

	/** The filter. */
	public static function read( $prev, $req = array() ) {
		if ( null !== $prev ) {
			return $prev;
		}
		if ( ZCH_Door::privacy_view() ) {
			return null;
		}
		$r = self::clean( $req );
		if ( 'too_big' === $r ) {
			return new WP_Error( 'zch_see_too_big', __( 'The photo copy is over 2 MB.', 'zorderz' ) );
		}
		if ( null === $r ) {
			return new WP_Error( 'zch_see_bad', __( 'Not a photo the reader can be sent.', 'zorderz' ) );
		}
		if ( ZCH_Door::resting( 'zch_see_fail', self::SKIP_AFTER_FAIL ) || ZCH_Door::resting( 'zch_see_off', ZCH_Door::OFF_FOR ) ) {
			return null;
		}
		$client = ZCH_Door::client();
		if ( ! $client || null !== self::ready( $client ) ) {
			return null;
		}
		$kinds = $r['kinds'];
		$asked = in_array( 'product', $kinds, true );
		$why   = $asked && 'on' !== self::hub_look() ? self::hub_look() : '';
		if ( '' !== $why ) {
			$kinds = array_values( array_diff( $kinds, array( 'product' ) ) );
		}
		$body  = array( 'image' => $r['image'], 'words' => $r['words'], 'kinds' => $kinds, 'seconds' => self::HUB_SECONDS, 'access' => self::block() );
		$reply = $client->call( 'see_read', $body, self::USER, wp_date( 'Y-m-d' ), self::WAIT );
		unset( $body, $r['image'] );
		$code = $reply['error']['code'] ?? null;
		ZCH_Store::audit( 'see_read', ! empty( $reply['ok'] ), $code, null, $client->last_ms, null, self::CALLER );
		if ( 'hub_unavailable' === $code || in_array( $code, self::HUB_DOWN, true ) ) {
			// Asleep, no answer in the whole wait (the hub stops itself 5 seconds before that), or its model or text reader
			// not answering: the hub's trouble, never this photo's.
			self::forget();
			ZCH_Door::rest( 'zch_see_fail' );
			return null;
		}
		if ( in_array( $code, self::HUBS_FAULT, true ) ) {
			self::forget();
			ZCH_Door::rest( 'zch_see_off' );
			return null;
		}
		if ( in_array( $code, self::BUSY, true ) ) {
			return null;
		}
		if ( 'see_bad' === $code && $asked && '' === $why ) {
			// The hub may have been put back to one without the product look since its last health answer: it then refuses
			// the use as a bad request, which would cost this photo a try. It is asked again now; if it no longer has the
			// look, the try is given back, and the next photo is sent without it.
			self::forget();
			if ( null !== self::ready( $client ) || 'on' !== self::hub_look() ) {
				return null;
			}
		}
		if ( empty( $reply['ok'] ) ) {
			if ( ! in_array( $code, self::THIS_PHOTO, true ) ) {
				ZCH_Door::rest( 'zch_see_fail' );
			}
			return new WP_Error( 'zch_see_' . ( is_string( $code ) ? substr( (string) preg_replace( '/[^a-z_]/', '', $code ), 0, 40 ) : 'failed' ), __( 'The photo was not read.', 'zorderz' ) );
		}
		$out = self::answer( $reply['data'] ?? null, $r['words'], $asked, $why );
		if ( null === $out ) {
			ZCH_Door::rest( 'zch_see_fail' );
			return new WP_Error( 'zch_see_shape', __( 'The reading was not on the form.', 'zorderz' ) );
		}
		return $out;
	}
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'zdz_see_read', array( 'ZCH_See', 'read' ), 10, 2 );
}
