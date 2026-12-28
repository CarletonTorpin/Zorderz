<?php
/**
 * ZML_Provenance — is this a real photo? A fast check on every photo the app takes in, from its metadata only.
 *
 * No model and no network: a few milliseconds a file. Two kinds of text are read:
 *   fields  text that is text: XMP packets, JPEG comments, PNG text chunks (compressed ones inflated, 1 MB at most) and
 *           the text tags of PHP's EXIF reader (UserComment decoded, UTF-16 included);
 *   runs    from everything binary (EXIF blocks, C2PA / JUMBF boxes, ICC profiles, the first 1.5 MB and the last 512 KB
 *           of a HEIC or WebP): only runs of 8 or more printable characters, as `strings` would print them.
 * Compressed image data is noise, and noise spells a four-letter word now and then, so an honest photo must never be
 * refused for a short word found in loose bytes:
 *   - the NAME of a generator counts only in a TOOL field (EXIF Software, XMP CreatorTool / softwareAgent / Software /
 *     Producer, a PNG Software or Generator chunk, the C2PA claim_generator): never in a caption, a keyword or a file
 *     name;
 *   - the IPTC source types (trainedAlgorithmicMedia, algorithmicMedia) are long enough to look for in fields and runs.
 *
 * The app's own camera is judged differently. Its live viewfinder saves the frame itself, and a phone's browser strips
 * EXIF from what it captures, so an honest photo from it has no camera details and no date taken: missing EXIF never
 * counts against it. It is judged by the app's own record (the location fix and its accuracy) and by marks of Ai.
 *
 * The verdicts:
 *   not_a_photo  clear evidence: an IPTC "made by a trained model" source type; a generator named in a tool field
 *                (unless the file also says it is an Ai EDIT of a photo); a generator's own settings (Stable Diffusion
 *                parameters, a ComfyUI graph). Refuses an upload in mode 'reject', the default;
 *   image        no camera at all: a screenshot or a graphic. Kept, never proof;
 *   doubtful     a soft sign only (no location, a rough one, no camera details, an unusual device, an old or future
 *                date, an Ai edit, an editing app, an upload from another country). Kept; refused as proof only once an
 *                administrator says so;
 *   unchecked    the file could not be read: never refused, never proof;
 *   photo        nothing found against it.
 *
 * What the page sends (the date and place a browser read from a HEIC, the camera's fix) can only take a soft sign away,
 * never a clear mark: that comes from the stored original alone.
 *
 * Never stored: the file name, the place, the IP address. The log keeps who, when, which app, the verdict and the
 * reason codes, for the administrators' report on Zorderz → Photo check.
 *
 * Other apps ask through two filters:
 *   apply_filters( 'zdz_photo_provenance', null, $attachment_id_or_path, $ctx )  the verdict (see judge());
 *   apply_filters( 'zdz_photo_as_proof', null, $verdict )                        array( 'ok' => bool, 'why' => words ).
 * The caller keeps the verdict it was given (meta_json.provenance) and never edits it.
 *
 * The page's two choices from an Identity Pack (rules.yml):
 *
 *   media:
 *     photo_check:
 *       clear_evidence: refuse        # refuse: a clear mark refuses the upload | record: it is only recorded
 *       soft_signs: record            # record: only recorded | refuse_as_proof: such a photo is refused as proof
 *
 * @package Zorderz\Media
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZML_Provenance {

	const V            = 1;
	const PAGE         = 'zml-photo-check';
	const MODE_OPTION  = 'zml_provenance_mode';   // 'reject' (default): clear evidence refuses an upload | 'record'
	const SOFT_OPTION  = 'zml_provenance_soft';   // 'record' (default): soft signs only recorded | 'proof': they refuse proof
	const SINCE_OPTION = 'zml_provenance_since';  // when the check first ran
	const LOG_OPTION   = 'zml_provenance_log';
	const LOG_MAX      = 500;
	const HEAD         = 1572864;                 // 1.5 MB
	const TAIL         = 524288;                  // 512 KB
	const META_MAX     = 2097152;                 // at most 2 MB of metadata is searched
	const INFLATE_MAX  = 1048576;                 // a compressed text chunk is inflated to 1 MB at most (a bomb stops here)
	const RUN_MIN      = 8;                       // a run of printable characters this long is text, not noise
	const ROUGH_M      = 100;                     // a location worse than this many metres is rough
	const OLD_DAYS     = 14;                      // a photo taken more days ago than this, uploaded now, is old
	const BASELINE_N   = 40;                      // the person's last photos, read for their usual device
	const BASELINE_MIN = 3;                       // photos that name a device before "unusual" can be said

	/** Tests set "now" (unix). */
	public static $now = null;

	/** IPTC digital source types that mean "made by a model": looked for in fields and runs. */
	const AI_SOURCE = '/(?<!with)trainedalgorithmicmedia|(?<![a-z])algorithmicmedia/i';

	/** Generator names, matched only in tool fields. Label => pattern (no /u: the text around them may be binary). */
	const AI_TOOLS = array(
		'DALL-E'                   => '/\bdall(?:[\- ]|\xC2\xB7)?e\b/i',
		'Midjourney'               => '/midjourney/i',
		'Stable Diffusion'         => '/stable[ _\-]?diffusion|\bsdxl\b|\bsd ?1\.5\b/i',
		'Adobe Firefly'            => '/firefly/i',
		'Image Playground'         => '/image[ _]?playground/i',
		'Ideogram'                 => '/ideogram/i',
		'Leonardo'                 => '/leonardo\.?ai/i',
		'NovelAI'                  => '/novelai/i',
		'DreamStudio'              => '/dreamstudio/i',
		'ComfyUI'                  => '/comfyui/i',
		'Automatic1111'            => '/automatic1111|\ba1111\b/i',
		'InvokeAI'                 => '/invokeai/i',
		'Bing Image Creator'       => '/bing image creator/i',
		'Microsoft Designer'       => '/microsoft designer/i',
		'Black Forest Labs (FLUX)' => '/black[ _]?forest[ _]?labs|\bflux(?:\.1)?\b/i',
		'OpenAI'                   => '/\bopenai\b|chatgpt|gpt-image|gpt-4o|\bsora\b/i',
		'Google Ai'                => '/google (?:ai|imagen)|\bimagen\b|gemini/i',
		'Grok'                     => '/\bgrok\b/i',
	);

	/** Marks of an Ai EDIT to a real photo (something removed or filled in): a soft sign that outranks a tool's name. */
	const AI_EDITED = '/compositewithtrainedalgorithmicmedia|compositesynthetic|edited with google ai|generative (?:fill|expand|remove)|modified with clean ?up|c2pa\.edited/i';

	/** Editing apps named in the file's software field: a soft sign. */
	const EDITORS = '/photoshop|lightroom|snapseed|picsart|canva|facetune|gimp|pixelmator|affinity photo|faceapp/i';

	public static function init(): void {
		add_filter( 'zdz_photo_provenance', array( __CLASS__, 'filter_judge' ), 10, 3 );
		add_filter( 'zdz_photo_as_proof', array( __CLASS__, 'filter_proof' ), 10, 2 );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 42 );
		add_filter( 'zdz_identity_pack_consumers', array( __CLASS__, 'pack_consumer' ) );
	}

	/* ────────────────────────────────────────────────────────────── the words */

	/** Plain words for each reason: the report shows them, and a person whose photo is refused is told them. */
	public static function words(): array {
		return array(
			'ai_source'       => __( 'The file says it was made by an Ai model.', 'zorderz' ),
			/* translators: %s: the name of an image generator */
			'ai_made'         => __( 'The file says it was made by an Ai image tool (%s).', 'zorderz' ),
			'ai_settings'     => __( 'The file carries an Ai image generator\'s settings.', 'zorderz' ),
			'unread'          => __( 'The file could not be read, so it was not checked.', 'zorderz' ),
			'screenshot'      => __( 'A screenshot, not a photo.', 'zorderz' ),
			'graphic'         => __( 'A picture with no camera at all (artwork or a graphic).', 'zorderz' ),
			'no_location'     => __( 'No location in the photo.', 'zorderz' ),
			/* translators: %s: a number of metres */
			'rough_location'  => __( 'Location only good to %s m.', 'zorderz' ),
			'no_camera'       => __( 'No camera details in the file.', 'zorderz' ),
			/* translators: %s: a camera or phone model */
			'unusual_device'  => __( 'Taken on %s, not this person\'s usual phone.', 'zorderz' ),
			/* translators: %s: a number of days */
			'old_photo'       => __( 'Taken %s days before it was uploaded.', 'zorderz' ),
			'future_date'     => __( 'Its date is after the upload.', 'zorderz' ),
			'no_date_taken'   => __( 'No date taken in the file.', 'zorderz' ),
			'ai_edited'       => __( 'The file says it was edited with an Ai tool.', 'zorderz' ),
			/* translators: %s: the name of an editing app */
			'edited'          => __( 'Edited in %s.', 'zorderz' ),
			'outside_country' => __( 'Uploaded from outside the business\'s country.', 'zorderz' ),
		);
	}

	/** A reason's words with nothing filled in, for a count that covers many photos. */
	public static function plain_words( string $code ): string {
		$w = self::words()[ $code ] ?? $code;
		return trim( (string) preg_replace( '/\s*\(?%s\)?\s*/', ' ', $w ) );
	}

	/* ─────────────────────────────────────────────── the seams other apps use */

	/**
	 * zdz_photo_provenance: judge an attachment id (its ORIGINAL is read: WordPress may have made a scaled or converted
	 * copy with no metadata) or a file path. $ctx: source ('camera' | 'upload'), user_id, mime, filename, captured_at,
	 * time_source, gps_lat, gps_lng, geo_source, gps_accuracy, app (the asking app, for the log).
	 */
	public static function filter_judge( $null, $file, $ctx = array() ) {
		$path = is_scalar( $file ) ? (string) $file : '';
		if ( is_numeric( $file ) ) {
			$path = function_exists( 'wp_get_original_image_path' ) ? (string) wp_get_original_image_path( (int) $file ) : '';
			if ( '' === $path && function_exists( 'get_attached_file' ) ) {
				$path = (string) get_attached_file( (int) $file );
			}
		}
		$ctx = is_array( $ctx ) ? $ctx : array();
		$v   = self::judge( $path, $ctx );
		self::log( $v, $ctx, is_numeric( $file ) ? (int) $file : 0 );
		return $v;
	}

	/** zdz_photo_as_proof: may a photo with this verdict prove that something was done? */
	public static function filter_proof( $null, $verdict ) {
		return self::as_proof( is_array( $verdict ) ? $verdict : array() );
	}

	/* ───────────────────────────────────────────────────────────── the verdict */

	/** The two measures a business may set for itself on zml_photo_check_limits: metres and days, both above zero. */
	public static function limits(): array {
		$d   = array( 'rough_m' => self::ROUGH_M, 'old_days' => self::OLD_DAYS );
		$f   = apply_filters( 'zml_photo_check_limits', $d );
		$out = $d;
		foreach ( $d as $k => $v ) {
			if ( is_array( $f ) && isset( $f[ $k ] ) && is_numeric( $f[ $k ] ) && (float) $f[ $k ] > 0 ) {
				$out[ $k ] = (float) $f[ $k ];
			}
		}
		return $out;
	}

	/**
	 * @return array{v:int,verdict:string,clear:string[],soft:string[],why:string[],device:string,source:string,checked_ms:int}
	 */
	public static function judge( string $path, array $ctx ): array {
		$t0     = microtime( true );
		$source = 'camera' === ( $ctx['source'] ?? '' ) ? 'camera' : 'upload';
		$mime   = strtolower( self::scalar( $ctx['mime'] ?? '' ) );
		$limits = self::limits();
		$clear  = array();
		$soft   = array();
		$args   = array();   // code => what fills its words

		$meta = self::read( $path, $mime );
		if ( ! $meta['read'] ) {
			return self::verdict( 'unchecked', array(), array( 'unread' ), array(), '', $source, $t0 );
		}
		$exif   = $meta['exif'];
		$edited = (bool) preg_match( self::AI_EDITED, $meta['fields'] . "\n" . $meta['runs'] );

		// 1. Clear: made by a model, a generator in a tool field (unless it says it only edited a photo), its settings.
		if ( preg_match( self::AI_SOURCE, $meta['fields'] . "\n" . $meta['runs'] ) ) {
			$clear[] = 'ai_source';
		}
		foreach ( self::AI_TOOLS as $label => $re ) {
			if ( '' !== $meta['tools'] && preg_match( $re, $meta['tools'] ) ) {
				if ( $edited ) {
					break;   // an Ai edit names its tool too: soft, below
				}
				$clear[]         = 'ai_made';
				$args['ai_made'] = $label;
				break;
			}
		}
		if ( $meta['settings'] ) {
			$clear[] = 'ai_settings';
		}

		// 2. What camera, if any.
		$device = self::device( $exif, $meta['runs'] );
		$screen = false !== stripos( (string) ( $meta['comment'] ?? '' ), 'screenshot' )
			|| (bool) preg_match( '/screen ?shot/i', self::scalar( $ctx['filename'] ?? '' ) )
			|| ( '' === $device && 'png' === $meta['kind'] && (bool) preg_match( '/usercomment[^<]{0,40}>\s*screenshot|screenshot\s*</i', $meta['fields'] ) );

		$verdict = 'photo';
		if ( $clear ) {
			$verdict = 'not_a_photo';
		} elseif ( 'upload' === $source && ( $screen || ( '' === $device && self::is_graphic_kind( $meta['kind'], $mime ) && empty( $exif['DateTimeOriginal'] ) ) ) ) {
			$verdict = 'image';
			$soft[]  = $screen ? 'screenshot' : 'graphic';
		}

		// 3. Soft signs: recorded, never a refusal on their own, and not looked for once the verdict is settled.
		if ( 'photo' === $verdict ) {
			$acc = self::accuracy( $ctx, $exif );
			if ( ! self::has_location( $ctx, $exif ) ) {
				$soft[] = 'no_location';
			} elseif ( null !== $acc && $acc > $limits['rough_m'] ) {
				$soft[]                 = 'rough_location';
				$args['rough_location'] = (string) (int) round( $acc );
			}
			if ( 'upload' === $source ) {
				$uid = (int) self::scalar( $ctx['user_id'] ?? 0 );
				if ( '' === $device ) {
					$soft[] = 'no_camera';
				} elseif ( self::known_count( $uid ) >= self::BASELINE_MIN && ! in_array( $device, self::usual_devices( $uid ), true ) ) {
					$soft[]                 = 'unusual_device';
					$args['unusual_device'] = $device;
				}
				$taken = self::taken_at( $ctx, $exif );
				if ( null === $taken ) {
					$soft[] = 'no_date_taken';
				} else {
					$now  = self::now();
					$days = (int) floor( ( $now - $taken ) / 86400 );
					if ( $taken > $now + 86400 ) {
						$soft[] = 'future_date';
					} elseif ( $days > $limits['old_days'] ) {
						$soft[]            = 'old_photo';
						$args['old_photo'] = (string) $days;
					}
				}
				$sw = self::scalar( $exif['Software'] ?? '' );
				if ( '' !== $sw && preg_match( self::EDITORS, $sw, $m ) ) {
					$soft[]         = 'edited';
					$args['edited'] = ucfirst( strtolower( $m[0] ) );
				}
			}
			if ( $edited ) {
				$soft[] = 'ai_edited';
			}
			if ( self::from_elsewhere( $ctx ) ) {
				$soft[] = 'outside_country';
			}
			if ( $soft ) {
				$verdict = 'doubtful';
			}
		}
		return self::verdict( $verdict, $clear, $soft, $args, $device, $source, $t0 );
	}

	private static function verdict( string $verdict, array $clear, array $soft, array $args, string $device, string $source, float $t0 ): array {
		$clear = array_values( array_unique( $clear ) );
		$soft  = array_values( array_unique( $soft ) );
		$words = self::words();
		$why   = array();
		foreach ( array_merge( $clear, $soft ) as $code ) {
			$w     = $words[ $code ] ?? $code;
			$why[] = false !== strpos( $w, '%s' ) ? sprintf( $w, $args[ $code ] ?? '' ) : $w;
		}
		return array(
			'v'          => self::V,
			'verdict'    => $verdict,
			'clear'      => $clear,
			'soft'       => $soft,
			'why'        => $why,
			'device'     => $device,
			'source'     => $source,
			'checked_ms' => (int) round( ( microtime( true ) - $t0 ) * 1000 ),
		);
	}

	/** Should an upload be refused? Only on clear evidence, and only while the mode says so. */
	public static function refuse_upload( array $v ): bool {
		return 'not_a_photo' === ( $v['verdict'] ?? '' ) && 'record' !== self::mode();
	}

	/** May a photo with this verdict be proof? array( 'ok' => bool, 'why' => words for the person ). */
	public static function as_proof( array $v ): array {
		$verdict = (string) ( $v['verdict'] ?? '' );
		$why     = implode( ' ', array_map( 'strval', (array) ( $v['why'] ?? array() ) ) );
		if ( 'not_a_photo' === $verdict ) {
			/* translators: %s: why, in one or more sentences */
			return array( 'ok' => false, 'why' => sprintf( __( 'This doesn\'t look like a real photo: %s', 'zorderz' ), $why ) );
		}
		if ( 'image' === $verdict ) {
			return array( 'ok' => false, 'why' => __( 'That is an image, not a photo. Take a photo of it where it stands.', 'zorderz' ) );
		}
		if ( 'doubtful' === $verdict && 'proof' === self::soft_mode() ) {
			/* translators: %s: why, in one or more sentences */
			return array( 'ok' => false, 'why' => sprintf( __( 'This photo can\'t be used as proof: %s Take one in the app\'s camera.', 'zorderz' ), $why ) );
		}
		if ( 'photo' === $verdict || 'doubtful' === $verdict ) {
			return array( 'ok' => true, 'why' => '' );
		}
		// 'unchecked', no verdict, or a word this check never gives: never proof.
		return array( 'ok' => false, 'why' => __( 'The photo could not be checked. Take it again in the app\'s camera.', 'zorderz' ) );
	}

	public static function mode(): string {
		return 'record' === get_option( self::MODE_OPTION, 'reject' ) ? 'record' : 'reject';
	}

	public static function soft_mode(): string {
		return 'proof' === get_option( self::SOFT_OPTION, 'record' ) ? 'proof' : 'record';
	}

	/** The sentence a person reads when their upload is refused. */
	public static function refusal_words( array $v ): string {
		/* translators: %s: why, in one or more sentences */
		return trim( sprintf( __( 'This doesn\'t look like a real photo, so it wasn\'t added. %s', 'zorderz' ), implode( ' ', array_map( 'strval', (array) ( $v['why'] ?? array() ) ) ) ) );
	}

	/* ──────────────────────────────────────────────────────── reading the file */

	/**
	 * @return array{read:bool,kind:string,fields:string,runs:string,tools:string,settings:bool,comment:string,exif:array}
	 */
	public static function read( string $path, string $mime = '' ): array {
		$out = array( 'read' => false, 'kind' => 'other', 'fields' => '', 'runs' => '', 'tools' => '', 'settings' => false, 'comment' => '', 'exif' => array() );
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return $out;
		}
		$fh = @fopen( $path, 'rb' );
		if ( ! $fh ) {
			return $out;
		}
		$out['read'] = true;
		$sig         = (string) fread( $fh, 12 );
		$tool        = array();   // the texts of tool fields
		if ( "\xFF\xD8" === substr( $sig, 0, 2 ) ) {
			$out['kind'] = 'jpeg';
			self::jpeg( $fh, $out );
		} elseif ( "\x89PNG\r\n\x1a\n" === substr( $sig, 0, 8 ) ) {
			$out['kind'] = 'png';
			self::png( $fh, $out, $tool );
		} else {
			$out['kind'] = self::guess_kind( $sig, $mime );
			$size        = (int) @filesize( $path );
			fseek( $fh, 0 );
			$bytes = (string) fread( $fh, self::HEAD );
			if ( $size > self::HEAD ) {
				fseek( $fh, max( self::HEAD, $size - self::TAIL ) );
				$bytes .= (string) fread( $fh, self::TAIL );
			}
			$out['fields'] .= self::xmp_packets( $bytes );
			$out['runs']   .= self::runs( $bytes );
		}
		fclose( $fh );

		if ( 'jpeg' === $out['kind'] && function_exists( 'exif_read_data' ) ) {
			$raw         = @exif_read_data( $path, null, false );
			$out['exif'] = is_array( $raw ) ? $raw : array();
		}
		$e = $out['exif'];
		foreach ( array( 'ImageDescription', 'Artist', 'Copyright', 'Software', 'Make', 'Model' ) as $k ) {
			$out['fields'] .= "\n" . self::scalar( $e[ $k ] ?? '' );
		}
		$out['comment'] = self::user_comment( $e['UserComment'] ?? '' );
		$out['fields'] .= "\n" . $out['comment'];
		if ( preg_match( '/steps:\s*\d+/i', $out['comment'] ) && preg_match( '/sampler/i', $out['comment'] ) ) {
			$out['settings'] = true;   // a generator's settings in a JPEG's UserComment, often as UTF-16
		}
		$tool[] = self::scalar( $e['Software'] ?? '' );
		// XMP and C2PA tool fields: the value after CreatorTool / softwareAgent / Software / Producer / claim_generator.
		if ( preg_match_all( '/(?:creatortool|softwareagent|software|producer|claim_generator)["\'>=:\s\x00-\x1f]{1,6}([^"<\x00-\x08\r\n]{2,120})/i', $out['fields'] . "\n" . $out['runs'], $m ) ) {
			$tool = array_merge( $tool, $m[1] );
		}
		$out['tools'] = implode( "\n", array_filter( array_map( 'trim', $tool ) ) );
		return $out;
	}

	/** JPEG: XMP and comments are fields; every other APPn (EXIF, ICC, IPTC, C2PA / JUMBF) gives only its runs. */
	private static function jpeg( $fh, array &$out ): void {
		fseek( $fh, 2 );
		$seen = 0;
		while ( ! feof( $fh ) && $seen < self::META_MAX ) {
			if ( "\xFF" !== fread( $fh, 1 ) ) {
				break;
			}
			do {
				$c = (string) fread( $fh, 1 );   // fill bytes: any number of 0xFF may stand before a marker
			} while ( "\xFF" === $c );
			if ( '' === $c ) {
				break;
			}
			$code = ord( $c );
			if ( 0xD8 === $code || ( $code >= 0xD0 && $code <= 0xD7 ) || 0x01 === $code ) {
				continue;   // markers with no length
			}
			if ( 0xDA === $code || 0xD9 === $code ) {
				break;      // the image data starts, or the file ends: the metadata is over
			}
			$len = (string) fread( $fh, 2 );
			if ( strlen( $len ) < 2 ) {
				break;
			}
			$n = ( ord( $len[0] ) << 8 ) + ord( $len[1] ) - 2;
			if ( $n < 0 ) {
				break;
			}
			if ( ( $code < 0xE0 || $code > 0xEF ) && 0xFE !== $code ) {
				fseek( $fh, $n, SEEK_CUR );
				continue;
			}
			$data  = $n > 0 ? (string) fread( $fh, $n ) : '';
			$seen += $n;
			if ( 0xFE === $code ) {
				$out['fields'] .= "\n" . $data;
			} elseif ( 0xE1 === $code && ( 0 === strncmp( $data, 'http://ns.adobe.com/xap/1.0/', 28 ) || 0 === strncmp( $data, 'http://ns.adobe.com/xmp/extension/', 34 ) ) ) {
				$out['fields'] .= "\n" . $data;
			} else {
				$out['runs'] .= self::runs( $data );
			}
		}
	}

	/** PNG: text chunks are fields (a key, then its text); eXIf and caBX (C2PA) give only their runs. */
	private static function png( $fh, array &$out, array &$tool ): void {
		fseek( $fh, 8 );
		$seen = 0;
		while ( ! feof( $fh ) && $seen < self::META_MAX ) {
			$h = (string) fread( $fh, 8 );
			if ( strlen( $h ) < 8 ) {
				break;
			}
			$n    = unpack( 'N', substr( $h, 0, 4 ) )[1];
			$type = substr( $h, 4, 4 );
			if ( 'IEND' === $type ) {
				break;
			}
			if ( ! in_array( $type, array( 'tEXt', 'zTXt', 'iTXt', 'eXIf', 'caBX' ), true ) || $n > self::META_MAX ) {
				fseek( $fh, $n + 4, SEEK_CUR );
				continue;
			}
			$data  = $n > 0 ? (string) fread( $fh, $n ) : '';
			$seen += $n;
			fseek( $fh, 4, SEEK_CUR );   // the chunk's checksum
			if ( 'eXIf' === $type || 'caBX' === $type ) {
				$out['runs'] .= self::runs( $data );
				continue;
			}
			$p   = strpos( $data, "\0" );
			$key = false !== $p ? substr( $data, 0, $p ) : '';
			$txt = false !== $p ? substr( $data, $p + 1 ) : $data;
			if ( 'zTXt' === $type ) {
				$txt = self::inflate( substr( $txt, 1 ) );                    // a method byte, then the stream
			} elseif ( 'iTXt' === $type ) {
				$flag = isset( $txt[0] ) ? ord( $txt[0] ) : 0;                // compressed?, method, language\0, keyword\0
				$rest = substr( $txt, 2 );
				$q1   = strpos( $rest, "\0" );
				$q2   = false !== $q1 ? strpos( $rest, "\0", $q1 + 1 ) : false;
				$txt  = false !== $q2 ? substr( $rest, $q2 + 1 ) : $rest;
				if ( 1 === $flag ) {
					$txt = self::inflate( $txt );
				}
			}
			$out['fields'] .= "\n" . $key . ': ' . $txt;
			$lk             = strtolower( $key );
			if ( in_array( $lk, array( 'software', 'generator', 'source', 'producer' ), true ) ) {
				$tool[] = $txt;
			}
			if ( 'parameters' === $lk && preg_match( '/steps:\s*\d+/i', $txt ) && preg_match( '/sampler/i', $txt ) ) {
				$out['settings'] = true;   // Stable Diffusion front ends write their settings here
			}
			if ( ( 'prompt' === $lk || 'workflow' === $lk ) && preg_match( '/"class_type"\s*:|"nodes"\s*:\s*\[/', $txt ) ) {
				$out['settings'] = true;   // a ComfyUI graph, which often never says so by name
			}
		}
	}

	/** Inflate a zlib stream to at most INFLATE_MAX bytes: a small "bomb" that would grow to gigabytes stops here. */
	private static function inflate( string $z ): string {
		if ( '' === $z || ! function_exists( 'inflate_init' ) ) {
			return '';
		}
		$ctx = @inflate_init( ZLIB_ENCODING_DEFLATE );
		if ( ! $ctx ) {
			return '';
		}
		$out = '';
		foreach ( str_split( $z, 512 ) as $piece ) {
			$o = @inflate_add( $ctx, $piece, ZLIB_SYNC_FLUSH );
			if ( false === $o ) {
				break;
			}
			$out .= $o;
			if ( strlen( $out ) >= self::INFLATE_MAX ) {
				return substr( $out, 0, self::INFLATE_MAX );
			}
		}
		return $out;
	}

	/** Runs of RUN_MIN or more printable characters, one per line. Noise rarely makes one. */
	private static function runs( string $bytes ): string {
		if ( ! preg_match_all( '/[\x20-\x7E]{' . self::RUN_MIN . ',}/', $bytes, $m ) ) {
			return '';
		}
		return "\n" . implode( "\n", $m[0] );
	}

	/** The XMP packets in a block of bytes (HEIC, WebP and TIFF keep XMP as plain text). */
	private static function xmp_packets( string $bytes ): string {
		$out = '';
		$at  = 0;
		while ( strlen( $out ) < self::META_MAX ) {
			$s = strpos( $bytes, '<x:xmpmeta', $at );
			$e = false === $s ? false : strpos( $bytes, '</x:xmpmeta>', $s );
			if ( false === $e || $e - $s > 262144 ) {
				break;   // none left, or an unclosed or giant packet: what is there is not trusted as text
			}
			$out .= "\n" . substr( $bytes, $s, $e - $s + 12 );
			$at   = $e + 12;
		}
		return $out;
	}

	/** EXIF UserComment: 8 bytes naming the character code ("ASCII", "UNICODE", "JIS"), then the text. */
	private static function user_comment( $raw ): string {
		$raw = self::scalar( $raw );
		if ( strlen( $raw ) < 8 ) {
			return trim( $raw, "\0 " );
		}
		$code = rtrim( substr( $raw, 0, 8 ), "\0 " );
		$body = substr( $raw, 8 );
		if ( 'UNICODE' === $code && function_exists( 'mb_convert_encoding' ) ) {
			$enc  = ( strlen( $body ) > 1 && "\0" === $body[0] ) ? 'UTF-16BE' : 'UTF-16LE';
			$body = (string) @mb_convert_encoding( $body, 'UTF-8', $enc );
		}
		return trim( $body, "\0 " );
	}

	private static function guess_kind( string $sig, string $mime ): string {
		if ( 'ftyp' === substr( $sig, 4, 4 ) || false !== strpos( $mime, 'heic' ) || false !== strpos( $mime, 'heif' ) ) {
			return 'heic';
		}
		if ( 'RIFF' === substr( $sig, 0, 4 ) ) {
			return 'webp';
		}
		if ( 'GIF8' === substr( $sig, 0, 4 ) ) {
			return 'gif';
		}
		return 'other';
	}

	private static function is_graphic_kind( string $kind, string $mime ): bool {
		return in_array( $kind, array( 'png', 'gif', 'webp' ), true )
			|| false !== strpos( $mime, 'png' ) || false !== strpos( $mime, 'gif' ) || false !== strpos( $mime, 'svg' );
	}

	/**
	 * The camera or phone the file names (its make, then its model), or ''. A HEIC's metadata is read as runs, so there
	 * a model is taken only when a WHOLE run is one: the same phone then has the same name from a JPEG and from a HEIC.
	 */
	public static function device( array $exif, string $runs ): string {
		$make  = trim( self::scalar( $exif['Make'] ?? '' ) );
		$model = trim( (string) preg_replace( '/\s+/', ' ', self::scalar( $exif['Model'] ?? '' ) ) );
		if ( '' === $model && preg_match( '/^((?:iPhone|iPad)[ A-Za-z0-9()\-.,]{1,40})$/m', $runs, $m ) ) {
			$make  = 'Apple';
			$model = trim( $m[1] );
		}
		if ( '' === $model ) {
			return '';
		}
		return '' !== $make && 0 !== stripos( $model, $make ) ? $make . ' ' . $model : $model;
	}

	private static function scalar( $v ): string {
		return is_scalar( $v ) ? (string) $v : '';
	}

	private static function has_location( array $ctx, array $exif ): bool {
		$lat = self::scalar( $ctx['gps_lat'] ?? '' );
		$lng = self::scalar( $ctx['gps_lng'] ?? '' );
		if ( is_numeric( $lat ) && is_numeric( $lng ) && ( 0.0 !== (float) $lat || 0.0 !== (float) $lng ) ) {
			return true;
		}
		return ! empty( $exif['GPSLatitude'] ) && ! empty( $exif['GPSLongitude'] );
	}

	private static function accuracy( array $ctx, array $exif ): ?float {
		$a = self::scalar( $ctx['gps_accuracy'] ?? '' );
		if ( is_numeric( $a ) ) {
			return (float) $a;
		}
		$e = self::scalar( $exif['GPSHPositioningError'] ?? ( $exif['UndefinedTag:0x001F'] ?? '' ) );   // PHP's reader has no name for tag 0x1F
		if ( preg_match( '#^(\d+)/(\d+)$#', $e, $m ) && (int) $m[2] > 0 ) {
			return (int) $m[1] / (int) $m[2];
		}
		return is_numeric( $e ) ? (float) $e : null;
	}

	/** The date taken, or null when the file has none (a phone's own clock at upload is not a date taken). */
	private static function taken_at( array $ctx, array $exif ): ?int {
		$at = 'exif' === self::scalar( $ctx['time_source'] ?? '' ) ? self::scalar( $ctx['captured_at'] ?? '' ) : '';
		if ( '' === $at ) {
			$at = (string) preg_replace( '/^(\d{4}):(\d{2}):(\d{2})/', '$1-$2-$3', self::scalar( $exif['DateTimeOriginal'] ?? '' ) );
		}
		if ( '' === $at ) {
			return null;
		}
		try {
			return ( new DateTimeImmutable( $at, function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' ) ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return null;
		}
	}

	private static function now(): int {
		return null !== self::$now ? (int) self::$now : time();
	}

	/**
	 * Was this uploaded from another country than the business's own? Said only when the Business Profile's address names
	 * a country, and only when a proxy that adds one tells us the visitor's: Cloudflare's country header, believed only
	 * beside its ray id (without it the header is a visitor's own claim). Anything unknown is no sign at all.
	 */
	private static function from_elsewhere( array $ctx ): bool {
		$home = self::home_country();
		if ( '' === $home ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- reduced to two capital letters on the next line, or ignored
		$from = strtoupper( self::scalar( $ctx['country'] ?? ( isset( $_SERVER['HTTP_CF_RAY'] ) ? ( $_SERVER['HTTP_CF_IPCOUNTRY'] ?? '' ) : '' ) ) );
		return 1 === preg_match( '/\A[A-Z]{2}\z/', $from ) && 'XX' !== $from && $home !== $from;
	}

	/** The two-letter country the business's address names, or '' when it names none (or none we know). */
	private static function home_country(): string {
		if ( ! class_exists( 'ZDZ_Business_Profile' ) || ! method_exists( 'ZDZ_Business_Profile', 'country_code_from' ) ) {
			return '';
		}
		$c = strtoupper( trim( (string) preg_replace( '/\s+/', ' ', self::scalar( ZDZ_Business_Profile::get( 'contact.address.country', '' ) ) ) ) );
		if ( ! preg_match( '/\A[A-Z]{2}\z/', $c ) && ! isset( ZDZ_Business_Profile::COUNTRY_NAMES[ $c ] ) ) {
			return '';
		}
		return (string) ZDZ_Business_Profile::country_code_from( $c );
	}

	/* ──────────────────────────────────────────────── the person's usual device */

	private static $usual = array();

	/** The devices named on this person's last BASELINE_N photos. */
	public static function usual_devices( int $uid ): array {
		if ( $uid <= 0 ) {
			return array();
		}
		if ( isset( self::$usual[ $uid ] ) ) {
			return self::$usual[ $uid ]['devices'];
		}
		global $wpdb;
		$devices = array();
		$known   = 0;
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_results' ) ) {
			$table = $wpdb->prefix . 'zdz_user_media';
			$rows  = $wpdb->get_results( $wpdb->prepare(
				"SELECT meta_json FROM {$table} WHERE user_id = %d AND media_type = 'photo' ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$table} is $wpdb->prefix plus a fixed name
				$uid,
				self::BASELINE_N
			), ARRAY_A );
			foreach ( (array) $rows as $r ) {
				$m = json_decode( (string) ( $r['meta_json'] ?? '' ), true );
				if ( ! is_array( $m ) ) {
					continue;
				}
				$d = '';
				if ( ! empty( $m['provenance']['device'] ) ) {
					$d = self::scalar( $m['provenance']['device'] );
				} elseif ( is_array( $m['exif'] ?? null ) ) {
					$d = self::device( is_array( $m['exif']['IFD0'] ?? null ) ? $m['exif']['IFD0'] : $m['exif'], '' );
				}
				if ( '' !== $d ) {
					$devices[ $d ] = true;
					$known++;
				}
			}
		}
		self::$usual[ $uid ] = array( 'devices' => array_map( 'strval', array_keys( $devices ) ), 'known' => $known );
		return self::$usual[ $uid ]['devices'];
	}

	private static function known_count( int $uid ): int {
		self::usual_devices( $uid );
		return (int) ( self::$usual[ $uid ]['known'] ?? 0 );
	}

	/** Forget the devices read in this request (tests). */
	public static function forget(): void {
		self::$usual = array();
	}

	/* ─────────────────────────────────────────────────── from an Identity Pack */

	/** The pack's words for each choice => what its option keeps. */
	const PACK = array(
		'media.photo_check.clear_evidence' => array( self::MODE_OPTION, array( 'refuse' => 'reject', 'record' => 'record' ) ),
		'media.photo_check.soft_signs'     => array( self::SOFT_OPTION, array( 'record' => 'record', 'refuse_as_proof' => 'proof' ) ),
	);

	public static function pack_consumer( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['media-photo-check'] = ZDZ_Identity_Pack::option_consumer( __( 'Photo check', 'zorderz' ), 'rules', array_keys( self::PACK ), array( __CLASS__, 'plan' ) );
		}
		return $consumers;
	}

	public static function plan( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		foreach ( self::PACK as $path => $row ) {
			if ( ! array_key_exists( $path, $data ) ) {
				continue;
			}
			$word = $data[ $path ];
			if ( ! is_string( $word ) || ! isset( $row[1][ $word ] ) ) {
				/* translators: %s: the words a setting may be */
				$plan['refused'][] = array( 'path' => $path, 'why' => sprintf( __( 'One of: %s.', 'zorderz' ), implode( ', ', array_keys( $row[1] ) ) ) );
				continue;
			}
			ZDZ_Identity_Pack::plan_option( $plan, $path, $row[0], $row[1][ $word ] );
		}
		return $plan;
	}

	/* ───────────────────────────────────────────────── the log and the report */

	/**
	 * One row a photo: when, who, which app, the verdict and its codes. It is a report of counts, not a record: two
	 * uploads in the same instant may leave one row, which is cheaper than a lock on every upload.
	 */
	private static function log( array $v, array $ctx, int $att_id ): void {
		if ( ! function_exists( 'update_option' ) ) {
			return;
		}
		if ( ! get_option( self::SINCE_OPTION ) ) {
			update_option( self::SINCE_OPTION, gmdate( 'Y-m-d H:i:s' ), false );
		}
		$log   = get_option( self::LOG_OPTION, array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array(
			't' => gmdate( 'Y-m-d H:i:s' ),
			'u' => (int) self::scalar( $ctx['user_id'] ?? 0 ),
			'a' => substr( sanitize_key( self::scalar( $ctx['app'] ?? '' ) ), 0, 32 ),
			's' => (string) ( $v['source'] ?? '' ),
			'v' => (string) ( $v['verdict'] ?? '' ),
			'r' => array_values( array_merge( (array) ( $v['clear'] ?? array() ), (array) ( $v['soft'] ?? array() ) ) ),
			'm' => $att_id,
		);
		if ( count( $log ) > self::LOG_MAX ) {
			$log = array_slice( $log, -self::LOG_MAX );
		}
		update_option( self::LOG_OPTION, $log, false );
	}

	/** Counts for the last $days days, by verdict and by reason, and the newest doubtful or refused. */
	public static function report( int $days = 7 ): array {
		$log  = get_option( self::LOG_OPTION, array() );
		$from = gmdate( 'Y-m-d H:i:s', time() - $days * 86400 );
		$out  = array( 'total' => 0, 'verdicts' => array(), 'reasons' => array(), 'recent' => array() );
		foreach ( is_array( $log ) ? $log : array() as $e ) {
			if ( ! is_array( $e ) || ( $e['t'] ?? '' ) < $from ) {
				continue;
			}
			$verdict = (string) ( $e['v'] ?? '' );
			$out['total']++;
			$out['verdicts'][ $verdict ] = ( $out['verdicts'][ $verdict ] ?? 0 ) + 1;
			foreach ( (array) ( $e['r'] ?? array() ) as $r ) {
				$out['reasons'][ $r ] = ( $out['reasons'][ $r ] ?? 0 ) + 1;
			}
			if ( in_array( $verdict, array( 'not_a_photo', 'doubtful' ), true ) ) {
				$out['recent'][] = $e;
			}
		}
		$out['recent'] = array_slice( array_reverse( $out['recent'] ), 0, 25 );
		return $out;
	}

	public static function admin_menu(): void {
		$parent = menu_page_url( 'zdz-core-settings', false ) ? 'zdz-core-settings' : 'options-general.php';
		add_submenu_page( $parent, __( 'Photo check', 'zorderz' ), __( 'Photo check', 'zorderz' ), 'manage_options', self::PAGE, array( __CLASS__, 'admin_page' ) );
	}

	/** Each verdict as the report names it. */
	private static function verdict_words(): array {
		return array(
			'photo'       => __( 'Photos', 'zorderz' ),
			'doubtful'    => __( 'Doubtful (kept)', 'zorderz' ),
			'image'       => __( 'Images, not photos (kept)', 'zorderz' ),
			'not_a_photo' => __( 'Not a photo', 'zorderz' ),
			'unchecked'   => __( 'Could not be checked (kept)', 'zorderz' ),
		);
	}

	public static function admin_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Photo check', 'zorderz' ) . '</h1>';
		if ( isset( $_POST['zml_prov_save'] ) && check_admin_referer( 'zml_prov_save' ) ) {
			update_option( self::MODE_OPTION, 'record' === sanitize_key( wp_unslash( $_POST['mode'] ?? '' ) ) ? 'record' : 'reject', false );
			update_option( self::SOFT_OPTION, 'proof' === sanitize_key( wp_unslash( $_POST['soft'] ?? '' ) ) ? 'proof' : 'record', false );
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Saved.', 'zorderz' ) . '</p></div>';
		}
		$r     = self::report( 7 );
		$since = (string) get_option( self::SINCE_OPTION, '' );
		$names = self::verdict_words();
		echo '<p>' . esc_html__( 'Every photo added with Camera or Media is checked by the details in its file: when, where and with what it was taken. The picture itself is never read.', 'zorderz' ) . ' ';
		/* translators: %s: a date and time in UTC, or "not yet" */
		echo esc_html( sprintf( __( 'Running since: %s.', 'zorderz' ), '' !== $since ? $since . ' UTC' : __( 'not yet', 'zorderz' ) ) ) . '</p>';
		if ( class_exists( 'ZML_See' ) && method_exists( 'ZML_See', 'reader_on' ) && method_exists( 'ZML_See', 'page_url' ) && ZML_See::reader_on() ) {
			echo '<p>' . esc_html__( 'The photo reader is on: a small copy of each new photo is read on the business\'s own computer.', 'zorderz' ) . ' <a href="' . esc_url( ZML_See::page_url() ) . '">' . esc_html__( 'See Photo reader', 'zorderz' ) . '</a></p>';
		}
		echo '<form method="post">';
		wp_nonce_field( 'zml_prov_save' );
		echo '<p><label><b>' . esc_html__( 'Clear evidence', 'zorderz' ) . '</b> ' . esc_html__( '(a mark of Ai generation in the file):', 'zorderz' ) . ' <select name="mode">';
		echo '<option value="reject"' . selected( self::mode(), 'reject', false ) . '>' . esc_html__( 'Refuse the upload', 'zorderz' ) . '</option>';
		echo '<option value="record"' . selected( self::mode(), 'record', false ) . '>' . esc_html__( 'Only record it', 'zorderz' ) . '</option></select></label></p>';
		echo '<p><label><b>' . esc_html__( 'Soft signs', 'zorderz' ) . '</b> ' . esc_html__( '(no location, an unusual device, an old date, an Ai edit and the like):', 'zorderz' ) . ' <select name="soft">';
		echo '<option value="record"' . selected( self::soft_mode(), 'record', false ) . '>' . esc_html__( 'Only record them', 'zorderz' ) . '</option>';
		echo '<option value="proof"' . selected( self::soft_mode(), 'proof', false ) . '>' . esc_html__( 'Refuse such a photo as proof', 'zorderz' ) . '</option></select></label></p>';
		echo '<p class="description">' . esc_html__( 'Honest photos trip a soft sign now and then: a photo sent through a messaging app loses its place and its camera. Look at the counts below for a week before refusing them as proof.', 'zorderz' ) . '</p>';
		echo '<p><button class="button button-primary" name="zml_prov_save" value="1">' . esc_html__( 'Save', 'zorderz' ) . '</button></p></form>';
		/* translators: %d: a number of photos */
		echo '<h2>' . esc_html__( 'The last 7 days', 'zorderz' ) . '</h2><p>' . esc_html( sprintf( _n( '%d photo checked.', '%d photos checked.', (int) $r['total'], 'zorderz' ), (int) $r['total'] ) ) . '</p>';
		echo '<table class="widefat striped" style="max-width:640px"><tbody>';
		foreach ( $names as $k => $label ) {
			echo '<tr><td>' . esc_html( $label ) . '</td><td>' . (int) ( $r['verdicts'][ $k ] ?? 0 ) . '</td></tr>';
		}
		echo '</tbody></table><h2>' . esc_html__( 'Why', 'zorderz' ) . '</h2><table class="widefat striped" style="max-width:640px"><tbody>';
		foreach ( $r['reasons'] as $code => $n ) {
			echo '<tr><td>' . esc_html( self::plain_words( (string) $code ) ) . '</td><td>' . (int) $n . '</td></tr>';
		}
		if ( ! $r['reasons'] ) {
			echo '<tr><td>' . esc_html__( 'Nothing to report.', 'zorderz' ) . '</td><td></td></tr>';
		}
		echo '</tbody></table><h2>' . esc_html__( 'Latest doubtful or refused', 'zorderz' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'When', 'zorderz' ) . '</th><th>' . esc_html__( 'Who', 'zorderz' ) . '</th><th>' . esc_html__( 'App', 'zorderz' ) . '</th><th>' . esc_html__( 'Verdict', 'zorderz' ) . '</th><th>' . esc_html__( 'Why', 'zorderz' ) . '</th></tr></thead><tbody>';
		if ( ! $r['recent'] ) {
			echo '<tr><td colspan="5">' . esc_html__( 'None yet.', 'zorderz' ) . '</td></tr>';
		}
		foreach ( $r['recent'] as $e ) {
			$u   = get_userdata( (int) ( $e['u'] ?? 0 ) );
			$why = array_map( array( __CLASS__, 'plain_words' ), array_map( 'strval', (array) ( $e['r'] ?? array() ) ) );
			$v   = (string) ( $e['v'] ?? '' );
			echo '<tr><td>' . esc_html( empty( $e['t'] ) ? '' : get_date_from_gmt( (string) $e['t'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) . '</td><td>' . esc_html( $u ? $u->display_name : '#' . (int) ( $e['u'] ?? 0 ) ) . '</td><td>' . esc_html( (string) ( $e['a'] ?? '' ) ) . '</td><td>' . esc_html( $names[ $v ] ?? $v ) . '</td><td>' . esc_html( implode( ' ', $why ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
