<?php
/**
 * ZRCPT_Invoice_Reader -- reads an invoice that was uploaded as a picture or a PDF.
 *
 * Nothing else in Receipts uses the Ai: a looked-up invoice is text the site already has, and ZRCPT_Receipt_Builder
 * makes the receipt from it. When somebody uploads an invoice instead, this class asks the platform's Ai router
 * (ZDZ_Core_LLM, caller 'receipts', role read_document) for the few facts a receipt needs, checks the answer against a
 * fixed shape, and hands them to the same builder.
 *
 * WHAT IS SENT: the picture or PDF, and this app's own instructions. A picture shows the customer's street and cannot
 * be coded, so by default it goes only to the site's primary model on the site's own key; a document role an
 * administrator pointed at another provider is refused, not used, until the switch in the Receipts settings says so. A
 * PDF whose pages the router cannot count is priced by its size and soon refused: then its first page goes, drawn as a
 * picture. No link, no price list and no photo of the work is ever sent.
 *
 * WHAT COMES BACK: the address, the counts, the kinds, the lines' names. The router answers with the customer's details
 * still coded; they are decoded here for the person who asked, because the receipt is that customer's own document.
 *
 * WHEN IT CANNOT: one plain sentence for each reason (say()), never a technical text, with the other way to get the
 * receipt made. The router's own code goes to the log line only.
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZRCPT_Invoice_Reader {

	const CALLER    = 'receipts';         // this app's row in ZDZ_Core_LLM::CALLERS
	const SECONDS   = 60;                 // a person is waiting for the answer in one request
	const MAX_IMAGE = 5242880;            // 5 MB of base64: the most one picture may be
	const MAX_PDF   = 15728640;           // 15 MB, the upload's own limit
	const PAGE_EDGE = 1568;               // a PDF's first page is drawn at most this many pixels on its long edge
	const DRAW_OVER = 20000;              // below this many bytes the router takes a PDF it cannot count as it is
	const STALE     = 600;                // a temporary copy older than this was left by a request that was cut off
	const MAX_KINDS = 20;                 // kinds of the business's own catalog named in the instructions

	const IMAGE_TYPES = array( 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif' );

	/** The router's refusals, by what the person is told. A code that is not listed is "not just now". */
	const KINDS = array(
		'setup'      => array( 'zdz_llm_budget', 'zdz_llm_model', 'zdz_llm_prices', 'zdz_llm_no_key', 'zdz_llm_no_workspace', 'zdz_llm_wrong_workspace', 'zdz_llm_auth', 'zdz_llm_entry', 'zdz_llm_terms' ),
		'primary'    => array( 'zdz_llm_primary_only' ),
		'budget'     => array( 'zdz_llm_month' ),
		'money'      => array( 'zdz_llm_money' ),
		'time'       => array( 'zdz_llm_time' ),
		'refused'    => array( 'zdz_llm_picture', 'zdz_llm_caller', 'zdz_llm_role', 'zdz_llm_schema', 'zdz_llm_request', 'zdz_llm_web', 'zdz_llm_no_web', 'zdz_llm_bad_request', 'zdz_llm_guard', 'zdz_llm_coder', 'zdz_llm_ledger', 'zdz_llm_no_vision', 'zdz_llm_pdf_needs_text' ),
		'unreadable' => array( 'zdz_llm_bad_json', 'zdz_llm_empty', 'zdz_llm_refused' ),
		'kiosk'      => array( 'zdz_llm_kiosk' ),
	);

	/* ================================================================== can it read */

	/** Is the platform's Ai router here (with its customer-detail coder)? */
	public static function router_ready(): bool {
		return class_exists( 'ZDZ_Core_LLM' ) && is_callable( array( 'ZDZ_Core_LLM', 'ask' ) ) && class_exists( 'ZDZ_Private' );
	}

	/** Can an uploaded invoice be read: the router is here and the business has chosen a model. */
	public static function ready(): bool {
		if ( ! self::router_ready() ) {
			return false;
		}
		$m = is_callable( array( 'ZDZ_Core_LLM', 'models' ) ) ? (array) ZDZ_Core_LLM::models() : array( 'primary' => '?' );
		return '' !== (string) ( $m['primary'] ?? '' );
	}

	/** "ready", or what it needs, in plain words. Never a key. */
	public static function ready_label(): string {
		if ( ! self::router_ready() ) {
			return __( 'not available: this site\'s Ai is not set up', 'zorderz' );
		}
		return self::ready() ? __( 'ready', 'zorderz' ) : __( 'needs an Ai model: an administrator sets one (Zorderz → Ai usage)', 'zorderz' );
	}

	/* ================================================================== the ask */

	/**
	 * The instructions: this app's own words, the same on every site but for what the business counts.
	 *
	 * @param string   $units the business's unit word, plural ('' or the neutral 'items' = not set)
	 * @param string[] $kinds names of the kinds its catalog counts
	 */
	public static function instructions( string $units = '', array $kinds = array() ): string {
		$units = trim( (string) preg_replace( '/\s+/u', ' ', $units ) );
		$kinds = array_slice( array_values( array_filter( array_map( 'trim', array_map( 'strval', $kinds ) ), 'strlen' ) ), 0, self::MAX_KINDS );
		$count = '' === $units || 'items' === strtolower( $units )
			? 'UNITS are the things the invoice counts: the products or pieces supplied, fitted or serviced.'
			: 'UNITS are the ' . $units . ' the invoice counts.';
		if ( $kinds ) {
			$count .= ' The kinds this business counts: ' . implode( ', ', $kinds ) . '.';
		}
		return implode( "\n", array(
			'Read this invoice for work a business completed at a customer\'s property.',
			'Read EVERY line, with its descriptions, notes and adjustments.',
			$count . ' Labour, travel, tax, fees and discounts are not units.',
			'An invoice can count its units in two ways:',
			'(A) BY KIND: a line for each kind with its own count (for example "3 tables", "5 chairs").',
			'(B) ONE TOTAL: a single line with the total for all kinds together (for example "8 pieces in total: tables and chairs").',
			'Look for ADJUSTMENTS too: units taken off the bill again, or units added later.',
			'FIELDS:',
			'- address_full: the job\'s whole address, with street, town, region and postal code. Look at "Ship to", "Service address" and the billing address.',
			'- address_short: the street line only, WITH its house number, as it is written. Never a town\'s name.',
			'- units_ordered: the number on the main line or lines, before adjustments.',
			'- adjustments: the adjustments in a few words, or "".',
			'- units_net: units_ordered with every adjustment applied. 0 only when the invoice counts no units at all.',
			'- by_kind: true only when each kind has a count of its own; false when there is only one total.',
			'- parts: by kind, each kind with its count (count, and type: the kind in a few words, plural); otherwise one entry with units_net and type "units".',
			'- where: where on the property the units are, or which kinds one total covers, a few words each, as the lines name them; or an empty list.',
			'- work: what was done or supplied, one short entry a line, as the invoice names it, at most 12. Never a price, an amount, a discount, a person\'s name, a phone number or a code.',
			'- document_number: the invoice\'s own number, or "".',
			'Write only what the invoice shows. Never guess a number or an address that is not on it.',
		) );
	}

	/** The answer's shape (field names only: nothing in it is a customer detail). */
	public static function schema(): array {
		$s = array( 'type' => 'string' );
		$i = array( 'type' => 'number' );   // 2.5 yards are no two
		$l = array( 'type' => 'array', 'items' => $s );
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'address_full', 'address_short', 'units_ordered', 'adjustments', 'units_net', 'by_kind', 'parts', 'where', 'work', 'document_number' ),
			'properties'           => array(
				'address_full'    => $s,
				'address_short'   => $s,
				'units_ordered'   => $i,
				'adjustments'     => $s,
				'units_net'       => $i,
				'by_kind'         => array( 'type' => 'boolean' ),
				'parts'           => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => array( 'count', 'type' ),
						'properties'           => array( 'count' => $i, 'type' => $s ),
					),
				),
				'where'           => $l,
				'work'            => $l,
				'document_number' => $s,
			),
		);
	}

	/**
	 * Read an uploaded invoice.
	 *
	 * @param string $b64     the file, base64 (a picture already turned into a JPEG when the site can do that)
	 * @param string $ext     its extension after that: pdf, jpeg, jpg, png, webp, gif; heic when it could not be converted
	 * @param int    $user_id who pressed Generate
	 * @param array  $opts    units, kinds (the business's words); primary_only (default true); seconds
	 * @return array|WP_Error the fields, decoded; or an error whose message is a plain sentence
	 */
	public static function read( string $b64, string $ext, int $user_id, array $opts = array() ) {
		if ( ! self::router_ready() ) {
			return self::fail( 'no_router' );
		}
		if ( class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'is_on' ) && ZDZ_Privacy_View::is_on( $user_id ) ) {
			return self::fail( 'privacy' ); // the invoice shows a customer's real details
		}
		$part = self::part( (string) preg_replace( '/\s+/', '', $b64 ), strtolower( trim( $ext ) ) );
		if ( is_wp_error( $part ) ) {
			return $part;
		}
		$seconds = (int) ( $opts['seconds'] ?? self::SECONDS );
		try {
			$r = ZDZ_Core_LLM::ask( 'read_document', array(
				'system'         => self::instructions( (string) ( $opts['units'] ?? '' ), (array) ( $opts['kinds'] ?? array() ) ),
				'system_company' => true, // the business's own words: they hold no customer
				'messages'       => array(
					array(
						'role'    => 'user',
						'content' => array( array( 'type' => 'text', 'text' => 'Read this invoice and give the fields.' ), $part ),
					),
				),
				'json_schema'    => self::schema(),
				'cache_latest'   => false,
			), array(
				'caller'       => self::CALLER,
				'user_id'      => $user_id,
				'deadline'     => time() + max( 10, min( 170, $seconds ) ),
				'primary_only' => false !== ( $opts['primary_only'] ?? true ),
			) );
		} catch ( \Throwable $e ) {
			return self::fail( 'unreachable', strtolower( str_replace( '\\', '_', get_class( $e ) ) ) );
		}
		if ( is_wp_error( $r ) ) {
			$code = (string) $r->get_error_code();
			foreach ( self::KINDS as $kind => $codes ) {
				if ( in_array( $code, $codes, true ) ) {
					return self::fail( $kind, $code );
				}
			}
			return self::fail( 'unreachable', $code ); // busy, down, the network, anything new
		}
		$j = is_array( $r ) ? ( $r['json'] ?? null ) : null;
		if ( ! is_array( $j ) || ! ZDZ_Core_LLM::matches( $j, self::schema() ) ) {
			return self::fail( 'unreadable', 'no_json' );
		}
		return self::decode_all( $j );
	}

	/** The file as the router takes it, or a refusal. */
	private static function part( string $b64, string $ext ) {
		$bytes = (int) floor( strlen( $b64 ) * 3 / 4 );
		if ( 'pdf' === $ext ) {
			if ( $bytes > self::MAX_PDF ) {
				return self::fail( 'too_big' );
			}
			$pages = is_callable( array( 'ZDZ_Core_LLM', 'pdf_pages' ) ) ? (int) ZDZ_Core_LLM::pdf_pages( $b64 ) : 0;
			if ( $pages < 1 && $bytes > self::DRAW_OVER ) {
				$first = self::pdf_first_page( $b64 );
				if ( null !== $first && strlen( $first ) <= self::MAX_IMAGE ) {
					return array( 'type' => 'image', 'media_type' => 'image/jpeg', 'data' => $first );
				}
			}
			return array( 'type' => 'pdf', 'data' => $b64 );
		}
		if ( ! isset( self::IMAGE_TYPES[ $ext ] ) || '' === $b64 ) {
			return self::fail( 'type' );
		}
		if ( strlen( $b64 ) > self::MAX_IMAGE ) {
			return self::fail( 'too_big' );
		}
		return array( 'type' => 'image', 'media_type' => self::IMAGE_TYPES[ $ext ], 'data' => $b64 );
	}

	/** Every string of the answer with the customer's details put back (show = true: the person who asked may see them). */
	public static function decode_all( $v ) {
		if ( is_string( $v ) ) {
			return class_exists( 'ZDZ_Private' ) && ZDZ_Private::has_codes( $v ) ? (string) ZDZ_Private::for( 'llm' )->decode( $v, true ) : $v;
		}
		if ( is_array( $v ) ) {
			foreach ( $v as $k => $x ) {
				$v[ $k ] = self::decode_all( $x );
			}
		}
		return $v;
	}

	/* ================================================================== the answer, as a job's facts */

	/**
	 * The fields as ZRCPT_Receipt_Builder::build() takes them: address, count, parts, lines, where. The kinds are used
	 * only when there are at least two and their counts make the whole. $job_address is the address of the job the person
	 * picked, when they picked one: the billing system's address is preferred to one read from a picture.
	 */
	public static function facts( array $f, string $job_address = '' ): array {
		$net   = max( 0, self::units( $f['units_net'] ?? 0 ) );
		$parts = array();
		$sum   = 0;
		foreach ( ! empty( $f['by_kind'] ) ? (array) ( $f['parts'] ?? array() ) : array() as $p ) {
			$n    = is_array( $p ) ? self::units( $p['count'] ?? 0 ) : 0;
			$kind = is_array( $p ) ? ZRCPT_Receipt_Builder::public_text( (string) ( $p['type'] ?? '' ) ) : '';
			if ( $n > 0 && '' !== $kind ) {
				$parts[] = ( is_int( $n ) || ! class_exists( 'ZDZ_Business_Profile' ) || ! method_exists( 'ZDZ_Business_Profile', 'typed_number' ) ? $n : ZDZ_Business_Profile::typed_number( (string) $n ) ) . ' ' . $kind;
				$sum     = self::units( $sum + $n );
			}
		}
		$read  = trim( (string) ( $f['address_full'] ?? '' ) );
		$short = trim( (string) ( $f['address_short'] ?? '' ) );
		if ( '' === $read || ( ! self::has_house_number( $read ) && self::has_house_number( $short ) ) ) {
			$read = '' === $read ? $short : $short . ', ' . $read;
		}
		return array(
			'address' => self::has_house_number( $job_address ) ? trim( $job_address ) : $read,
			'count'   => $net,
			'parts'   => count( $parts ) > 1 && $sum === $net ? $parts : array(),
			'lines'   => array_values( array_filter( array_map( 'strval', (array) ( $f['work'] ?? array() ) ), 'strlen' ) ),
			'where'   => array_slice( array_values( array_filter( array_map( 'strval', (array) ( $f['where'] ?? array() ) ), 'strlen' ) ), 0, 6 ),
			'picture' => true,
		);
	}

	/** A count of the answer: a whole number, or a fraction (2.5), to two places as on every receipt. */
	private static function units( $v ) {
		$n = is_numeric( $v ) ? round( (float) $v, 2 ) : 0.0;
		return floor( $n ) === $n && abs( $n ) < 1e9 ? (int) $n : $n;
	}

	/** Does the street line (what comes before the first comma) carry a digit? */
	private static function has_house_number( string $address ): bool {
		return (bool) preg_match( '/\d/u', ZRCPT_Receipt_Builder::street( $address ) );
	}

	/** What the reviewer should check before sending: a fact the picture did not give, or gave differently. */
	public static function checks( array $f, string $job_address = '' ): array {
		$out = array();
		if ( self::units( $f['units_net'] ?? 0 ) <= 0 ) {
			$out[] = __( 'No count was read from the invoice picture. Check the count before sending.', 'zorderz' );
		}
		$read = trim( (string) ( $f['address_full'] ?? '' ) );
		if ( '' !== $job_address && class_exists( 'ZRCPT_Houses' ) && 'conflict' === ZRCPT_Houses::address_relation( $read, $job_address ) ) {
			$out[] = __( 'The invoice picture shows another address than the job you picked. Check that they belong together before sending.', 'zorderz' );
		}
		return $out;
	}

	/* ================================================================== a PDF's first page */

	/**
	 * A PDF's first page as a JPEG (base64), or null when this server cannot draw one. The PDF is written to a temporary
	 * file in a folder of our own, only its first page is read, fitted to PAGE_EDGE before it is drawn, and the copy is
	 * removed straight after: in the finally, at shutdown after a fatal error, and by the next read when a request was
	 * cut off (STALE).
	 */
	public static function pdf_first_page( string $b64 ): ?string {
		if ( ! class_exists( 'Imagick' ) ) {
			return null;
		}
		$raw = base64_decode( $b64, true );
		if ( false === $raw || 0 !== strpos( $raw, '%PDF-' ) ) {
			return null; // a PDF, or nothing is drawn
		}
		$dir = self::tmp_dir();
		$tmp = null === $dir ? false : tempnam( $dir, 'inv-' );
		if ( false === $tmp ) {
			return null;
		}
		register_shutdown_function( static function () use ( $tmp ) {
			if ( is_file( $tmp ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- our own temporary copy; nothing to report if it is already gone
			}
		} );
		try {
			if ( false === file_put_contents( $tmp, $raw ) ) {
				return null;
			}
			$im = new \Imagick();
			$im->setResolution( 200, 200 );
			$im->setOption( 'pdf:fit-page', self::PAGE_EDGE . 'x' . self::PAGE_EDGE );
			$im->readImage( 'pdf:' . $tmp . '[0]' );
			$im->setImageBackgroundColor( 'white' );
			$flat = $im->mergeImageLayers( \Imagick::LAYERMETHOD_FLATTEN );
			$im->clear();
			if ( $flat->getImageWidth() > self::PAGE_EDGE || $flat->getImageHeight() > self::PAGE_EDGE ) {
				$flat->thumbnailImage( self::PAGE_EDGE, self::PAGE_EDGE, true );
			}
			$flat->setImageFormat( 'jpeg' );
			$flat->setImageCompressionQuality( 85 );
			$flat->stripImage();
			$out = $flat->getImageBlob();
			$flat->clear();
			return '' !== $out ? base64_encode( $out ) : null;
		} catch ( \Throwable $e ) {
			return null;
		} finally {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- our own temporary copy
		}
	}

	/** Our own folder for the temporary copies (owner-only), swept of the ones a cut-off request left behind. */
	private static function tmp_dir(): ?string {
		$dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/zrcpt-inv';
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0700 ) && ! is_dir( $dir ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a parallel request may have made it first; checked again
			return null;
		}
		foreach ( (array) glob( $dir . '/inv-*' ) as $old ) {
			if ( is_string( $old ) && is_file( $old ) && (int) filemtime( $old ) < time() - self::STALE ) {
				@unlink( $old ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- another request may have swept it first
			}
		}
		return $dir;
	}

	/* ================================================================== refusals */

	/** One plain sentence for each reason, and the other way to get the receipt made. */
	public static function say( string $kind ): string {
		$retry  = ' ' . __( 'Find the job by lookup instead, or try again.', 'zorderz' );
		$lookup = ' ' . __( 'Find the job by lookup instead.', 'zorderz' );
		switch ( $kind ) {
			case 'no_router':
				return __( 'Invoice pictures cannot be read on this site: its Ai is not set up (Zorderz → Ai usage).', 'zorderz' ) . $lookup;
			case 'setup':
				return __( 'Reading an invoice picture is not set up on this site yet: an administrator sets up the Ai (Zorderz → Ai usage).', 'zorderz' ) . $lookup;
			case 'primary':
				return __( 'Invoice pictures are read only with the site\'s primary Ai model, and documents are set to go to another one. An administrator can change that in the Receipts settings.', 'zorderz' ) . $lookup;
			case 'privacy':
				return __( 'Receipts cannot be written from this account.', 'zorderz' );
			case 'too_big':
				return __( 'That invoice file is too large to read.', 'zorderz' ) . $retry;
			case 'type':
				return __( 'That kind of file cannot be read. A PDF, JPEG, PNG or WebP of the invoice can.', 'zorderz' ) . $retry;
			case 'budget':
				return __( 'This month\'s Ai budget is used up, so the invoice picture was not read.', 'zorderz' ) . $lookup;
			case 'money':
				return __( 'That invoice file is too large to read in one go. Upload a photo or a screenshot of the invoice instead, or find the job by lookup.', 'zorderz' );
			case 'time':
				return __( 'There was not enough time left to read the invoice picture.', 'zorderz' ) . $retry;
			case 'refused':
				return __( 'The invoice picture could not be sent for reading.', 'zorderz' ) . $lookup;
			case 'kiosk':
				return __( 'Invoice pictures cannot be read from the shared device.', 'zorderz' ) . $lookup;
			case 'unreadable':
				return __( 'The Ai could not make out the invoice picture.', 'zorderz' ) . $retry;
			default:
				return __( 'The Ai could not read the invoice picture just now.', 'zorderz' ) . $retry;
		}
	}

	/** A refusal of this kind; the router's own code is kept for the log line. */
	public static function fail( string $kind, string $why = '' ): WP_Error {
		return new WP_Error( 'zrcpt_read_' . $kind, self::say( $kind ), array( 'why' => $why ) );
	}
}
