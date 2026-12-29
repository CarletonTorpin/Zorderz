<?php
/**
 * The door from Prep to the hub's photo reader (op photo_read): a photo of handwritten measurements that the Ai could
 * not read is read on the business's own computer.
 *
 *   filter  zdz_charts_photo_read( null, $user_id, $request ) -> answer | { sent: false, why } | null
 *           $request: kind      'order' (a handwritten list of pieces: a count and a size under a heading) or 'run' (a
 *                               measurement sheet of one long run divided into parts)
 *                     images    one to three data: URLs, already shrunk and redrawn by Prep
 *                     areas     order only, optional: the headings the business writes such lists under, lower case; a
 *                               row's area is one of them, or 'other'. None sent: every row says 'other'.
 *                     context   run only: run_height_in, run_length_in, hint
 *                     seconds   how long Prep can still wait
 *
 * The sealed block is photos_only: photo_read and health, nothing of the business's records, whatever Charts access the
 * person has or lacks. Prep decides who may send a photo and what is done with the answer. The pictures go to the hub
 * and nowhere else, nothing here keeps them, and the audit line never holds a picture or what was read.
 *
 * WHAT COMES BACK IS NUMBERS AND SET CHOICES, checked again here: an order's rows are a count, two sizes, an area from
 * the list that was sent and a tick; a run's panels are two sizes and a count, a size nobody could read being null in its
 * own place. A row or a panel the hub was not sure of says 'uncertain'. A page can show a customer's name,
 * address or phone, so no words from it are let through: a note that asks for a piece keeps its count and size under
 * this door's own words, any other note goes, and the line that says what was read is written here from the numbers.
 *
 * Two kinds of "no answer", with a reason Prep can say in a few words:
 *   { sent: false, why }  the hub was not asked, or not reached: setup (none connected here), asleep (no answer; not
 *                         asked again for 2 minutes), old (a hub that does not read photos; an hour), busy (another photo
 *                         first), too_big, time (too little of Prep's time was left, or the read took all of it).
 *   null                  the hub read it and could not answer (its model failed, the photo was refused).
 *
 * Never an account in Privacy View, named or signed in: null, and the hub is not asked.
 *
 * @package Zorderz\Charts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCH_Photos {
	const CALLER          = 'app:zprep';
	const SKIP_AFTER_FAIL = 120;       // a person is waiting: a sleeping hub is tried again soon, but not on every photo.
	const HEALTH_WAIT     = 6;
	const KINDS           = array( 'order', 'run' );
	const OTHER           = 'other';
	const MAX_AREAS       = 20;
	const AREA_LEN        = 40;
	const MAX_IMAGES      = 3;
	const MAX_URL         = 2900000;   // a 2 MB picture as base64, with its header (the hub's own cap is 2 MB decoded).
	const MAX_IN          = 1200;      // no piece or part is longer: anything bigger is a misread.
	const MAX_QTY         = 999;
	const MAX_ROWS        = 60;
	const MAX_NOTES       = 10;
	const MAX_PANELS      = 200;
	const MIN_SECONDS     = 8;         // less than this left, and the hub is not asked at all.
	const BUSY            = array( 'photos_busy', 'rate_limited' );
	const HUBS_FAULT      = array( 'bad_request', 'forbidden', 'photos_off' );

	/** The access block for the hub: photo_read and health only. */
	public static function block(): array {
		return ZCH_Door::block( self::CALLER, 'photos_only', array( 'photo_read' ) );
	}

	private static function not_sent( string $why ): array {
		return array( 'sent' => false, 'why' => $why );
	}

	/** A positive number no bigger than $top, to two places; else null. */
	private static function num( $v, float $top ): ?float {
		if ( is_bool( $v ) || ! is_numeric( $v ) ) {
			return null;
		}
		$f = (float) $v;
		return $f > 0 && $f <= $top && is_finite( $f ) ? round( $f, 2 ) : null;
	}

	/** A number as it is said back: "14", "6.5", or "?" when it was not read. */
	private static function said( ?float $v ): string {
		return null === $v ? '?' : (string) ( $v + 0 );
	}

	/** The headings the business uses: short lower-case words, each once. */
	public static function areas( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $a ) {
			$a = is_string( $a ) ? mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $a ) ) ) : '';
			if ( '' !== $a && self::OTHER !== $a && mb_strlen( $a ) <= self::AREA_LEN && ! preg_match( '/[\x00-\x1F\x7F<>]/', $a ) ) {
				$out[ $a ] = $a;
			}
		}
		return array_slice( array_values( $out ), 0, self::MAX_AREAS );
	}

	/** The request as it is sent: known keys only. Null when there is nothing to send; { too_big } past the hub's cap. */
	public static function clean( $req ): ?array {
		if ( ! is_array( $req ) || ! is_string( $req['kind'] ?? null ) ) {
			return null;
		}
		$kind = $req['kind'];
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return null;
		}
		$imgs = array();
		foreach ( is_array( $req['images'] ?? null ) ? $req['images'] : array() as $u ) {
			if ( ! is_string( $u ) || ! preg_match( '#^data:image/(jpeg|png|webp);base64,#', substr( $u, 0, 30 ) ) ) {
				return null;
			}
			if ( strlen( $u ) > self::MAX_URL ) {
				return array( 'too_big' => true );
			}
			$imgs[] = $u;
		}
		if ( ! $imgs || count( $imgs ) > self::MAX_IMAGES ) {
			return null;
		}
		$out = array( 'kind' => $kind, 'images' => $imgs );
		if ( 'order' === $kind ) {
			$out['areas'] = self::areas( $req['areas'] ?? array() );
			return $out;
		}
		$c              = is_array( $req['context'] ?? null ) ? $req['context'] : array();
		$out['context'] = array(
			'run_height_in' => self::num( $c['run_height_in'] ?? null, self::MAX_IN ),
			'run_length_in' => self::num( $c['run_length_in'] ?? null, 100000 ),
			'hint'          => is_string( $c['hint'] ?? null ) ? mb_substr( trim( $c['hint'] ), 0, 500 ) : '',
		);
		return $out;
	}

	/** An order's answer: rows of numbers and set choices, and the notes that ask for a piece. Null when neither came. */
	private static function order( array $d, array $areas ): ?array {
		$rows = array();
		foreach ( is_array( $d['rows'] ?? null ) ? $d['rows'] : array() as $r ) {
			if ( ! is_array( $r ) || count( $rows ) >= self::MAX_ROWS ) {
				continue;
			}
			$q = self::num( $r['qty'] ?? null, self::MAX_QTY );
			$w = self::num( $r['width'] ?? null, self::MAX_IN );
			$h = self::num( $r['height'] ?? null, self::MAX_IN );
			if ( null === $q && null === $w && null === $h ) {
				continue;
			}
			$cut  = true === ( $r['cut_mark'] ?? null );
			$read = sprintf( '(%s) %s x %s', self::said( $q ), self::said( $w ), self::said( $h ) );
			$rows[] = array(
				'area'      => is_string( $r['area'] ?? null ) && in_array( $r['area'], $areas, true ) ? $r['area'] : self::OTHER,
				'area_text' => '',
				'qty'       => $q,
				'width'     => $w,
				'height'    => $h,
				'cut_mark'  => $cut,
				'uncertain' => true === ( $r['uncertain'] ?? null ) || null === $q || null === $w || null === $h,
				/* translators: %s: a count and a size as read from a page, e.g. "(12) 12 x 24" */
				'read_as'   => $cut ? sprintf( __( '%s with a tick', 'zorderz' ), $read ) : $read,
			);
		}
		$notes = array();
		foreach ( is_array( $d['notes'] ?? null ) ? $d['notes'] : array() as $n ) {
			if ( ! is_array( $n ) || count( $notes ) >= self::MAX_NOTES || true !== ( $n['asks_for_a_piece'] ?? null ) ) {
				continue;
			}
			$notes[] = array(
				'text'             => __( 'the piece a note on the page asks for', 'zorderz' ),
				'asks_for_a_piece' => true,
				'qty'              => self::num( $n['qty'] ?? null, self::MAX_QTY ),
				'width'            => self::num( $n['width'] ?? null, self::MAX_IN ),
				'height'           => self::num( $n['height'] ?? null, self::MAX_IN ),
			);
		}
		return $rows || $notes ? array( 'names_a_customer' => true === ( $d['names_a_customer'] ?? null ), 'rows' => $rows, 'notes' => $notes ) : null;
	}

	/** A run's answer: its panels in the order they stand, and the line that says them. Null when none came. */
	private static function run( array $d ): ?array {
		$panels = array();
		$said   = array();
		foreach ( is_array( $d['panels'] ?? null ) ? $d['panels'] : array() as $p ) {
			if ( ! is_array( $p ) || count( $panels ) >= self::MAX_PANELS ) {
				continue;
			}
			$h      = self::num( $p['h'] ?? null, self::MAX_IN );
			$w      = self::num( $p['w'] ?? null, self::MAX_IN );
			$unsure = true === ( $p['uncertain'] ?? null );
			if ( null === $h && null === $w && ! $unsure ) {
				continue;
			}
			$q        = self::num( $p['qty'] ?? null, self::MAX_QTY );
			$n        = null !== $q && $q >= 1 ? (int) $q : 1;
			$panels[] = array( 'h' => $h, 'w' => $w, 'qty' => $n, 'label' => '', 'uncertain' => $unsure || null === $h || null === $w );
			$said[]   = self::said( $h ) . ' x ' . self::said( $w ) . ( $n > 1 ? ' x' . $n : '' );
		}
		if ( ! $panels ) {
			return null;
		}
		return array(
			/* translators: 1: what the business calls the hub machine, 2: the sizes, e.g. "10 x 20; 10 x 30 x2" */
			'transcription' => sprintf( __( 'Read by %1$s (height x length, inches): %2$s', 'zorderz' ), ZCH_Config::hub_label(), implode( '; ', $said ) ),
			'panels'        => $panels,
		);
	}

	/** The hub's answer, checked again. $kind: as asked. Null when there is nothing usable. */
	public static function answer( string $kind, $d, array $areas = array() ): ?array {
		if ( ! is_array( $d ) ) {
			return null;
		}
		$got = 'order' === $kind ? self::order( $d, $areas ) : self::run( $d );
		return null === $got ? null : array( 'kind' => $kind ) + $got;
	}

	/** The filter. */
	public static function read( $prev, $uid = 0, $req = array() ) {
		if ( null !== $prev ) {
			return $prev;
		}
		$uid = (int) $uid;
		if ( ZCH_Door::privacy_view( $uid ) ) {
			return null;
		}
		$r = self::clean( $req );
		if ( $uid <= 0 || null === $r ) {
			return null;
		}
		if ( ! empty( $r['too_big'] ) ) {
			return self::not_sent( 'too_big' );
		}
		$secs = is_numeric( $req['seconds'] ?? null ) ? (float) $req['seconds'] : 40.0;
		if ( $secs < self::MIN_SECONDS ) {
			return self::not_sent( 'time' );
		}
		if ( ZCH_Door::resting( 'zch_photos_fail', self::SKIP_AFTER_FAIL ) ) {
			return self::not_sent( 'asleep' );
		}
		if ( ZCH_Door::resting( 'zch_photos_off', ZCH_Door::OFF_FOR ) ) {
			return self::not_sent( 'old' );
		}
		$client = ZCH_Door::client();
		if ( ! $client ) {
			return self::not_sent( 'setup' );
		}
		// A hub that does not read photos turns away a request this big before it opens it, which looks the same as a hub
		// that is asleep. A small health call first (its yes kept an hour) tells the two apart, before the upload.
		$t0  = microtime( true );
		$not = ZCH_Door::ready( $client, 'photos', 'photos', self::block(), 'wp_' . $uid, self::HEALTH_WAIT );
		if ( null !== $not ) {
			return self::not_sent( $not );
		}
		$secs -= round( microtime( true ) - $t0, 1 );
		if ( $secs < self::MIN_SECONDS ) {
			return self::not_sent( 'time' );
		}
		// The hub is told how long Prep can still wait, less the way there and back; the call itself waits that long.
		$wait  = (int) floor( $secs );
		$body  = array_merge( $r, array( 'seconds' => max( 5, floor( $secs - 3 ) ), 'access' => self::block() ) );
		$reply = $client->call( 'photo_read', $body, 'wp_' . $uid, wp_date( 'Y-m-d' ), $wait );
		$code  = $reply['error']['code'] ?? null;
		ZCH_Store::audit( 'photo_read', ! empty( $reply['ok'] ), $code, null, $client->last_ms, null, self::CALLER );
		if ( 'hub_unavailable' === $code ) {
			ZCH_Door::wake( 'zch_photos_ready' );
			if ( (int) $client->last_ms >= ( $wait - 1.5 ) * 1000 ) {
				return self::not_sent( 'time' );       // a slow read, not a hub that is asleep: nobody else rests for it.
			}
			ZCH_Door::rest( 'zch_photos_fail' );
			return self::not_sent( 'asleep' );
		}
		if ( 'photos_time' === $code ) {
			return self::not_sent( 'time' );
		}
		if ( in_array( $code, self::HUBS_FAULT, true ) ) {
			ZCH_Door::wake( 'zch_photos_ready' );
			ZCH_Door::rest( 'zch_photos_off' );
			return self::not_sent( 'old' );
		}
		if ( in_array( $code, self::BUSY, true ) ) {
			return self::not_sent( 'busy' );
		}
		if ( 'photo_too_big' === $code ) {
			return self::not_sent( 'too_big' );
		}
		if ( empty( $reply['ok'] ) ) {
			return null;
		}
		return self::answer( (string) $req['kind'], $reply['data'] ?? null, $r['areas'] ?? array() );
	}
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'zdz_charts_photo_read', array( 'ZCH_Photos', 'read' ), 10, 3 );
}
