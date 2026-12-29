<?php
/**
 * ZDZ_Doc_Conventions — the business's "house style" for customer-facing documents,
 * applied ON OUTPUT.
 *
 * Every business has its own line order, sign-off, rounding, and way of writing
 * names and numbers. They are settings (the Identity Pack's
 * document-conventions.yml), and the document producer (the Estimates app) puts
 * them on as the last step before a document leaves. They are never part of a
 * prompt.
 *
 * With nothing set, a document leaves as it was written: no line is added, no
 * price is rounded, and no letter changes case. The formatters have plain
 * default templates, so an app that asks for one gets a sensible shape. A site
 * from before 2.2 has the templates of its version in a setting of its own
 * (KEPT), so that its papers go on as they were.
 *
 * A person's short code is the one ZDZ_Party publishes under the key `initials`,
 * matched case-insensitively. Words that must never be read as a person's code
 * are the general ones below plus the pack's place and source codes (filter
 * zdz_doc_reserved_tokens).
 *
 * One parser. parse_location_line() is the single reader every consumer
 * (attribution, analytics, commissions) shares, so a line with two people's
 * codes means the same for pay and for analytics.
 *
 * Exposure:
 *   - PHP  : ZDZ_Doc_Conventions::apply_on_output( $estimate, $ctx )  (the overlay)
 *            plus the discrete formatters/parsers below.
 *   - Filter: zdz_document_conventions (merge/override the config)
 *   - REST : GET /wp-json/zorderz/v1/doc-conventions   (publishes to JS)
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Doc_Conventions {

	/** Option holding the business's conventions (an array; empty = the defaults). */
	const OPTION = 'zdz_document_conventions';

	/**
	 * Option with what this site's papers start from in place of the defaults: PATTERNS_BEFORE on an updated site, an
	 * empty array on a new one. Written once (keep()); the business's own conventions stand over it. BEFORE is the word
	 * for the same, left by the apps where they are updated ahead of the theme.
	 */
	const KEPT   = 'zdz_document_conventions_kept';
	const BEFORE = 'before';

	/** Patterns that versions before 2.2 had built in, in the shape of defaults(). */
	const PATTERNS_BEFORE = array(
		'estimate'       => array(
			'location_line'   => array( 'format' => '{locality} - ({initials}){note_sep}{note}' ),
			'provenance_line' => array( 'template' => 'Submitted by: {initials}{ parenthetical}', 'also_read' => array() ),
		),
		'reference_code' => array( 'write_template' => '{postal}-{category}', 'write_template_with_source' => '{postal}-{category}-{source}' ),
	);

	/** Per-request memo of the resolved config. */
	private static $memo = null;

	/** Per-request memo: the general words below that are somebody's own code here. */
	private static $held = null;

	/**
	 * Accounting and everyday words that are not a person's initials, unless
	 * somebody here has one as their own code (reserved_tokens()). A
	 * business's own (a place's or a source's short code) stand in its
	 * conventions or come with the zdz_doc_reserved_tokens filter.
	 */
	const CORE_RESERVED_TOKENS = array(
		'NEW', 'VOID', 'PAID', 'DUE', 'NET', 'TBD', 'NA', 'NONE', 'COD', 'PO',
		'INV', 'EST', 'REF', 'QTY', 'EACH', 'EA', 'SET', 'KIT', 'USD', 'TAX',
		'SUB', 'WO', 'JOB', 'ADU', 'HOA',
	);

	public static function init(): void {
		add_action( 'after_setup_theme', array( __CLASS__, 'keep' ), 0 ); // before init, where the apps write down that they are updated
		add_action( 'zdz_company_data_imported', array( __CLASS__, 'after_import' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_code_note' ) );
	}

	/** The screens where a person's short code is typed say what a code means that is also a word on paperwork. */
	public static function enqueue_code_note( $hook ): void {
		if ( ! in_array( $hook, array( 'profile.php', 'user-edit.php', 'zorderz_page_zdz-user-management' ), true ) ) {
			return;
		}
		wp_enqueue_script( 'zdz-code-note', get_template_directory_uri() . '/assets/js/code-note.js', array(), (string) filemtime( get_template_directory() . '/assets/js/code-note.js' ), true );
		wp_localize_script( 'zdz-code-note', 'zdzCodeNote', array( 'words' => self::code_warnings() ) );
	}

	/* ============================================================== *
	 *  WHAT AN UPDATED SITE KEEPS
	 * ============================================================== */

	/** Once: does this site go on with the patterns of a version before 2.2? */
	public static function keep(): void {
		$kept = get_option( self::KEPT, null );
		if ( is_array( $kept ) ) {
			return;
		}
		update_option( self::KEPT, self::BEFORE === $kept || self::from_before() ? self::PATTERNS_BEFORE : array(), true );
		self::flush();
	}

	/** Has this site run a version before 2.2? The apps' own version says so, or that of Estimates' tables. */
	private static function from_before(): bool {
		foreach ( array( 'zdz_apps_version' => '2.2.0', 'zest_db_version' => '1.31.0' ) as $option => $since ) {
			$was = get_option( $option, '' );
			if ( is_string( $was ) && '' !== $was && version_compare( $was, $since, '<' ) ) {
				return true;
			}
		}
		return false;
	}

	/** The data of a site from before 2.2 has come in with Company Data, whose file cannot say it: its papers go on here as they were there. */
	public static function after_import( $result ): void {
		$from = is_array( $result ) && empty( $result['setup'] ) ? (string) ( $result['from_version'] ?? '' ) : ''; // a setup file comes from no site
		if ( '' !== $from && version_compare( $from, '2.2.0', '<' ) ) {
			update_option( self::KEPT, self::PATTERNS_BEFORE, true );
		}
		self::flush();
	}

	/* ============================================================== *
	 *  CONFIG
	 * ============================================================== */

	/**
	 * The defaults: switched off, or a plain template.
	 */
	public static function defaults(): array {
		return array(

			// Casing. 'none' leaves text as written.
			'casing' => array(
				'mode'            => 'none',              // none | title | sentence
				'preserve_tokens' => array(),             // words kept as written; people's codes are added when read
			),

			// Phone. Off by default (format => '' = passthrough).
			'phone' => array(
				'format' => '',                           // e.g. "{area}-{prefix}-{line}"
				'strip'  => array( ' ', '(', ')', '.', '+1' ),
			),

			// Rounding. increment 0 = no rounding.
			'rounding' => array(
				'price' => array(
					'mode'        => 'ceil',              // ceil | round | floor
					'increment'   => 0,                   // 0 = off
					'applies_to'  => 'positive_only',     // positive_only | all
				),
			),

			// How people's codes are written and read.
			'initials' => array(
				'open'                  => '(',
				'close'                 => ')',
				'case'                  => 'upper',       // upper | as_is
				'multi_separator'       => ' & ',         // writer form
				'omit_when_empty'       => true,          // never "( )"
				'token_len'             => array( 'min' => 2, 'max' => 4 ),
				'parse'                 => array(
					'accept_separators'  => array( '/', ',', '&', '+', 'and' ),
					'strip_non_letters'  => true,
					'reserved_tokens'    => array(),      // merged with CORE_RESERVED_TOKENS + filter
				),
			),

			// Estimate line + location conventions.
			'estimate' => array(
				// Leading metadata lines (default none). Each: id, description,
				// description_synonyms[], price, quantity, required, position.
				'leading'  => array(),
				// Trailing metadata lines (default none). Each: id, text, price,
				// quantity, only_if (has_priced_line|always), normalize_variants[].
				'trailing' => array(),
				// How a line that names the place and the people is written. The code in its brackets says whose sale it is:
				// Commission and Analytics read it there.
				'location_line' => array(
					'format'   => '{locality} ({initials}){note_sep}{note}',
					'note_sep' => ' ',
				),
				// A line that says who made the document: off until a business wants it. also_read: how such a line
				// may begin on older papers, beside the template's own beginning.
				'provenance_line' => array(
					'enabled'         => false,
					'template'        => 'Prepared by: {initials}{ parenthetical}',
					'also_read'       => array( 'Submitted by:' ),
					'target_field'    => 'customer_notes',
					'omit_when_unset' => true,
					'dedupe'          => 'first_wins',
				),
				// Line policy.
				'line_policy' => array(
					'merge' => 'never',
				),
			),

			// Words that make a line without a price a note, not a product.
			'metadata_lines' => array(
				'phrase_allowlist' => array(
					'location', 'see notes', 'no charge', 'n/c', 'included', 'incl.',
				),
			),

			// Reference code. A template is made of {postal}, {category} and {source}; '' writes none. With none of
			// its own (null) a document has a reference only where the business has a code for what is sold.
			'reference_code' => array(
				'write_template'             => null,
				'write_template_with_source' => null,
				'separator'                  => '-',
				'split_on'                   => array( '-', '/' ),
			),

			// Per-party measurement notation. Default empty; overrides on Party.
			'measurement_notation' => array(
				'default' => '',
			),
		);
	}

	/**
	 * Resolved config: defaults ⟵ what an updated site keeps ⟵ stored option ⟵ filter.
	 * Deep-merged, so a business that sets one value never has to restate the rest.
	 */
	public static function config(): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$kept   = get_option( self::KEPT, array() );
		$kept   = self::BEFORE === $kept ? self::PATTERNS_BEFORE : ( is_array( $kept ) ? $kept : array() );
		$config = self::deep_merge( self::deep_merge( self::defaults(), $kept ), $stored );

		/**
		 * Filter the resolved document-convention overlay. The Identity Pack loader
		 * (document-conventions.yml) writes the option; this filter lets a pack that
		 * generates derived lists (reserved tokens, casing preserve tokens) inject
		 * them without a stored write.
		 *
		 * @param array $config The resolved conventions.
		 */
		self::$memo = (array) apply_filters( 'zdz_document_conventions', $config );
		return self::$memo;
	}

	/** Dot-path getter over the resolved config. */
	public static function get( string $path, $default = null ) {
		$node = self::config();
		foreach ( explode( '.', $path ) as $seg ) {
			if ( is_array( $node ) && array_key_exists( $seg, $node ) ) {
				$node = $node[ $seg ];
			} else {
				return $default;
			}
		}
		return $node;
	}

	/** Persist an overlay (admin / pack import). Flushes the memo. */
	public static function save( array $overlay ): void {
		update_option( self::OPTION, $overlay );
		self::$memo = null;
	}

	public static function flush(): void {
		self::$memo = null;
		self::$held = null;
	}

	/* ============================================================== *
	 *  THE OUTPUT OVERLAY  (the single entry point on output)
	 * ============================================================== */

	/**
	 * Apply every configured convention to a document about to leave the platform.
	 * The Estimates app calls this once, on output only, never while reading. With
	 * nothing set this returns the estimate unchanged.
	 *
	 * @param array $estimate { line_items:array[], customer_notes:string, ... }
	 * @param array $ctx      { initials:string, parenthetical:string, user_id:int }
	 * @return array The estimate with conventions applied.
	 */
	public static function apply_on_output( array $estimate, array $ctx = array() ): array {
		$lines = isset( $estimate['line_items'] ) && is_array( $estimate['line_items'] )
			? $estimate['line_items'] : array();

		// 1) Price rounding (positive lines only; discounts exempt, and so are a price that stands on the document already (`price_stands`) and the lines the business puts on itself).
		foreach ( $lines as &$li ) {
			if ( isset( $li['unit_price'] ) && empty( $li['is_discount'] ) && empty( $li['price_stands'] ) && empty( $li['is_metadata'] ) ) {
				$li['unit_price'] = self::round_price( (float) $li['unit_price'] );
			}
		}
		unset( $li );

		// 2), 3) The lines the business puts first and last. $ctx['lines_stand']: the lines have them already, as house_lines() left them.
		if ( empty( $ctx['lines_stand'] ) ) {
			$lines = self::house_lines( $lines );
		}

		$estimate['line_items'] = array_values( $lines );

		// 4) Provenance line into the customer-facing notes, deduped.
		$field = (string) self::get( 'estimate.provenance_line.target_field', 'customer_notes' );
		$prov  = self::provenance_line( (string) ( $ctx['initials'] ?? '' ), (string) ( $ctx['parenthetical'] ?? '' ) );
		if ( '' !== $prov ) {
			$existing = (string) ( $estimate[ $field ] ?? '' );
			$estimate[ $field ] = self::merge_provenance( $existing, $prov );
		}

		// 5) Casing normalisation across text fields (passthrough unless configured).
		if ( 'none' !== self::get( 'casing.mode', 'none' ) ) {
			$estimate = self::apply_casing( $estimate );
		}

		return $estimate;
	}

	/* ============================================================== *
	 *  LEADING / TRAILING LINES
	 * ============================================================== */

	/**
	 * An estimate's lines with the ones the business puts on each of its papers.
	 *
	 * On a new paper ($was null) all of them. One that somebody typed is not put on again, and keeps its price.
	 * On a change ($was: the lines as they stand) none, for one that is not there was taken off, or the estimate is older than it. Only
	 * when the estimate gets its first prices by the change, it is worked out like a new one. None is put on that the change takes
	 * off, or that the estimate has in the words the business used before. What stood last stays last.
	 *
	 * @param bool|null $first true: every line that $was has not, false: none; null: what a change puts on, as $was and $lines say
	 * @param bool      $had   on a change: the estimate has had them, so with its first prices only one comes that waited for them
	 */
	public static function house_lines( array $lines, ?array $was = null, ?bool $first = null, bool $had = false ): array {
		$put = self::puts( $lines, $was, $first, $had );
		return self::apply_trailing_lines( self::apply_leading_lines( $lines, array(), $was, $put ), array(), $was, $put );
	}

	/** Which of its lines the business puts on (not_now()): 'all', 'waited' (those that are for priced estimates alone), or '' for none. */
	private static function puts( array $lines, ?array $was, ?bool $first, bool $had ): string {
		if ( null === $was || true === $first ) {
			return 'all';
		}
		$sum = static function ( array $all ): float { return round( array_sum( array_map( static function ( $li ) { return is_array( $li ) ? max( 0.0, (float) ( $li['unit_price'] ?? 0 ) ) * (float) ( $li['quantity'] ?? 1 ) : 0.0; }, $all ) ), 2 ); };
		$now = null === $first && self::never_priced( $was ) && ! self::never_priced( $lines ) && $sum( $was ) !== $sum( $lines );   // (another name for a line of the business is no price)
		return ! $now ? '' : ( $had ? 'waited' : 'all' );
	}

	/** Every line of `estimate.leading` and `estimate.trailing`. */
	private static function specs(): array {
		return array_filter( array_merge( array_values( (array) self::get( 'estimate.leading', array() ) ), array_values( (array) self::get( 'estimate.trailing', array() ) ) ), 'is_array' );
	}

	/** Those of them that have a price. */
	private static function priced_specs(): array {
		return array_filter( self::specs(), static function ( $spec ) { return 0.0 !== (float) ( $spec['price'] ?? 0 ); } );
	}

	/** Does the business put a line with a price on its papers? */
	public static function has_priced_lines(): bool {
		return (bool) self::priced_specs();
	}

	/** Has none of these lines a price, the business's own priced ones aside? */
	public static function never_priced( array $lines ): bool {
		foreach ( self::priced_specs() as $spec ) {
			$lines = array_diff_key( $lines, self::house_lines_of( $lines, $spec ) );
		}
		return ! array_filter( $lines, static function ( $li ) { return is_array( $li ) && (float) ( $li['unit_price'] ?? 0 ) > 0; } );
	}

	/** The lines after a change without those that house_lines() put on by itself: what a person did. $first, $had: as there. */
	public static function without_put_on( array $lines, array $was, ?bool $first = null, bool $had = false ): array {
		$put  = self::puts( $lines, $was, $first, $had );
		$what = static function ( $li ): array { return array( (string) ( $li['description'] ?? '' ), (string) ( $li['sub_description'] ?? '' ), (float) ( $li['unit_price'] ?? 0 ), (float) ( $li['quantity'] ?? 1 ) ); };
		foreach ( self::specs() as $spec ) {
			foreach ( self::not_now( $spec, $was, $put ) ? array() : $lines as $k => $li ) {
				if ( is_array( $li ) && $what( $li ) === $what( self::house_line( $spec ) ) ) {
					unset( $lines[ $k ] );
					break;
				}
			}
		}
		return array_values( $lines );
	}

	/** The lines that are none of the business's own. */
	public static function without_house( array $lines ): array {
		return array_values( array_filter( $lines, static function ( $li ) {
			return is_array( $li ) && ! array_filter( self::specs(), static function ( $spec ) use ( $li ) { return self::is_house_line( $li, $spec ) || self::reads_like( $li, $spec ); } );
		} ) );
	}

	/** The lines without those that are one of the business's priced ones and have no price yet: they wait for it like any other. */
	public static function without_unpriced( array $lines ): array {
		foreach ( self::priced_specs() as $spec ) {
			$lines = array_diff_key( $lines, array_filter( self::house_lines_of( $lines, $spec ), static function ( $li ) { return 0.0 === (float) ( $li['unit_price'] ?? 0 ); } ) );
		}
		return $lines;
	}

	/**
	 * New lines in place of those of an estimate: with the business's own that stood there, as they stood. $free: only the ones
	 * without a price. One that is among the new lines is not taken along.
	 */
	public static function kept_along( array $lines, array $was, bool $free ): array {
		$take = static function ( string $path ) use ( $lines, $was, $free ): array {
			$out = array();
			foreach ( (array) self::get( $path, array() ) as $spec ) {
				if ( ! is_array( $spec ) || self::house_lines_of( $lines, $spec ) ) {
					continue;
				}
				foreach ( self::stands_there( $was, $spec ) as $k => $li ) {
					if ( ! $free || 0.0 === (float) ( $li['unit_price'] ?? 0 ) ) {
						$out[ $k ] = array( 'description' => (string) ( $li['description'] ?? '' ), 'sub_description' => (string) ( $li['sub_description'] ?? '' ), 'unit_price' => (float) ( $li['unit_price'] ?? 0 ), 'quantity' => $li['quantity'] ?? 1, 'is_metadata' => true );
					}
				}
			}
			ksort( $out );
			return array_values( $out );
		};
		return array_merge( $take( 'estimate.leading' ), array_values( $lines ), $take( 'estimate.trailing' ) );
	}

	/** Is this one of the lines that $spec of `estimate.leading` or `estimate.trailing` describes, by its name? */
	private static function is_house_line( $li, array $spec ): bool {
		$d = is_array( $li ) ? trim( (string) ( $li['description'] ?? '' ) ) : '';
		foreach ( array_merge( array( $spec['description'] ?? '', $spec['text'] ?? '' ), (array) ( $spec['description_synonyms'] ?? array() ) ) as $name ) {
			if ( '' !== $d && 0 === strcasecmp( $d, trim( (string) $name ) ) ) {
				return true;
			}
		}
		foreach ( (array) ( $spec['normalize_variants'] ?? array() ) as $rx ) {
			if ( '' !== (string) $rx && @preg_match( '/' . str_replace( '/', '\/', (string) $rx ) . '/i', $d ) ) {
				return true;
			}
		}
		return false;
	}

	/** Those lines of $lines that $spec describes. */
	private static function house_lines_of( array $lines, array $spec ): array {
		return array_filter( $lines, static function ( $li ) use ( $spec ) { return self::is_house_line( $li, $spec ); } );
	}

	/** Is this that sentence as the business worded it before? Two thirds of the words are the same: "Prices hold for 14 days." Any figure is as good as another. */
	private static function reads_like( $li, array $spec ): bool {
		if ( ! is_array( $li ) || 0.0 !== (float) ( $li['unit_price'] ?? 0 ) || 0.0 !== (float) ( $spec['price'] ?? 0 ) ) {
			return false;
		}
		$words = static function ( $text ): array {   // a language that writes no spaces: its letters
			$text = (string) preg_replace( '/[\p{N}.,]*\p{N}/u', '0', mb_strtolower( mb_substr( (string) $text, 0, 2000, 'UTF-8' ), 'UTF-8' ) );
			return preg_match_all( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]|[\p{L}\p{M}\p{N}]+/u', $text, $m ) ? $m[0] : array();
		};
		$own = $words( $spec['text'] ?? ( $spec['description'] ?? '' ) );
		$is  = count( $own ) > 2 ? $words( $li['description'] ?? '' ) : array();
		$has = array_count_values( $is );
		$as  = 0;
		foreach ( $is ? array_count_values( $own ) : array() as $word => $n ) {
			$as += min( $n, $has[ $word ] ?? 0 );
		}
		return $is && 3 * $as >= count( $own ) + count( $is );
	}

	/** Those lines of an estimate that stands which $spec describes, or described before it was worded anew. */
	private static function stands_there( array $was, array $spec ): array {
		$named = self::house_lines_of( $was, $spec );
		return $named ? $named : array_filter( $was, static function ( $li ) use ( $spec ) { return self::reads_like( $li, $spec ); } );
	}

	private static function house_line( array $spec ): array {
		$n = (float) ( $spec['quantity'] ?? 1 );
		return array(
			'description'     => (string) ( $spec['description'] ?? ( $spec['text'] ?? '' ) ),
			'sub_description' => (string) ( $spec['sub_description'] ?? '' ),
			'unit_price'      => (float) ( $spec['price'] ?? 0 ),
			'quantity'        => floor( $n ) === $n ? (int) $n : $n,   // (one and a half of something, or half of it)
			'is_metadata'     => true,
		);
	}

	/** Is this line not put on? $put: see puts(). */
	private static function not_now( array $spec, ?array $was, string $put ): bool {
		if ( null === $was ) {
			return false;
		}
		$goes = 'all' === $put || ( 'waited' === $put && 'has_priced_line' === ( $spec['only_if'] ?? 'always' ) );
		return ! $goes || (bool) self::stands_there( $was, $spec );
	}

	/**
	 * Put the lines the business starts with first (`estimate.leading`), where they are not there.
	 *
	 * @param array|null $was see house_lines()
	 * @param string     $put see puts()
	 */
	public static function apply_leading_lines( array $lines, array $ctx = array(), ?array $was = null, string $put = 'all' ): array {
		$prepend = array();
		foreach ( (array) self::get( 'estimate.leading', array() ) as $spec ) {
			if ( is_array( $spec ) && ! self::house_lines_of( $lines, $spec ) && ! self::not_now( $spec, $was, $put ) ) {
				$prepend[] = self::house_line( $spec );
			}
		}
		return array_merge( $prepend, $lines );
	}

	/**
	 * Put the lines the business ends with last (`estimate.trailing`): one without a price once, in the business's own words. A line
	 * with a price that reads like one of them is somebody's own: it stays as it is, and no other is put on.
	 *
	 * @param array|null $was see house_lines()
	 * @param string     $put see puts()
	 */
	public static function apply_trailing_lines( array $lines, array $ctx = array(), ?array $was = null, string $put = 'all' ): array {
		$specs  = array_values( array_filter( (array) self::get( 'estimate.trailing', array() ), 'is_array' ) );
		$priced = static function ( array $all ): bool {
			return (bool) array_filter( $all, static function ( $li ) { return 0.0 !== (float) ( $li['unit_price'] ?? 0 ); } );
		};
		$sells  = (bool) array_filter( $lines, static function ( $li ) { return (float) ( $li['unit_price'] ?? 0 ) > 0; } );
		$lines  = null !== $was ? self::still_last( $lines, $was, $specs ) : $lines;
		foreach ( $specs as $n => $spec ) {
			if ( 'has_priced_line' === (string) ( $spec['only_if'] ?? 'always' ) && ! $sells ) {
				continue;
			}
			$there = self::house_lines_of( $lines, $spec );
			if ( $there && ( null !== $was || 0.0 !== (float) ( $spec['price'] ?? 0 ) || $priced( $there ) ) ) {
				continue;
			}
			if ( self::not_now( $spec, $was, $put ) ) {
				continue;
			}
			$lines = array_values( array_diff_key( $lines, $there ) );
			$at    = count( $lines );
			while ( null !== $was && $at > 0 && array_filter( array_slice( $specs, $n + 1 ), static function ( $later ) use ( $lines, $at ) { return self::is_house_line( $lines[ $at - 1 ], $later ); } ) ) {
				--$at;   // above those that come after it, which stand there already
			}
			array_splice( $lines, $at, 0, array( self::house_line( $spec ) ) );
		}
		return $lines;
	}

	/** The lines after a change, those with which the estimate ended before ($specs: the business's closing lines) below what is new. */
	private static function still_last( array $lines, array $was, array $specs ): array {
		$name = static function ( $li ): string { return is_array( $li ) ? mb_strtolower( trim( (string) ( $li['description'] ?? '' ) ), 'UTF-8' ) : ''; };
		$ends = array();
		foreach ( array_reverse( $was ) as $li ) {
			if ( ! array_filter( $specs, static function ( $spec ) use ( $li ) { return self::is_house_line( $li, $spec ); } ) ) {
				break;
			}
			$ends[ $name( $li ) ] = ( $ends[ $name( $li ) ] ?? 0 ) + 1;
		}
		$end = array();
		foreach ( array_reverse( $lines, true ) as $k => $li ) {
			if ( ( $ends[ $name( $li ) ] ?? 0 ) > 0 ) {
				--$ends[ $name( $li ) ];
				$end[ $k ] = $li;
			}
		}
		return array_merge( array_values( array_diff_key( $lines, $end ) ), array_reverse( $end ) );
	}

	/** Build a location sub-description from its format: "Springfield (AB) back yard". */
	public static function build_location_line( string $locality, array $codes = array(), string $note = '' ): string {
		$fmt      = (string) self::get( 'estimate.location_line.format', '{locality} ({initials}){note_sep}{note}' );
		$note_sep = (string) self::get( 'estimate.location_line.note_sep', ' ' );
		$paren    = self::format_initials( $codes ); // "(AB & CD)" or ''

		// The template writes "({initials})"; format_initials already includes the
		// delimiters, so collapse the template's literal parens around it.
		$initials_inner = $paren;
		if ( '' !== $paren ) {
			$open  = preg_quote( (string) self::get( 'initials.open', '(' ), '/' );
			$close = preg_quote( (string) self::get( 'initials.close', ')' ), '/' );
			// strip one layer of delimiters so the template's own parens wrap it once
			$initials_inner = preg_replace( '/^' . $open . '(.*)' . $close . '$/', '$1', $paren );
		}

		$out = strtr( $fmt, array(
			'{locality}' => $locality,
			'{initials}' => $initials_inner,
			'{note_sep}' => ( '' !== $note ? $note_sep : '' ),
			'{note}'     => $note,
		) );

		// If there were no codes and omit_when_empty is set, remove an empty "()".
		if ( '' === $initials_inner && self::get( 'initials.omit_when_empty', true ) ) {
			$open  = preg_quote( (string) self::get( 'initials.open', '(' ), '/' );
			$close = preg_quote( (string) self::get( 'initials.close', ')' ), '/' );
			$out   = preg_replace( '/\s*-?\s*' . $open . '\s*' . $close . '/', '', $out );
		}
		return trim( $out );
	}

	/**
	 * THE shared location-line parser. Returns the locality, the resolved rep
	 * codes, and any trailing note. Every consumer (attribution, analytics,
	 * commissions) reads through this, so a multi-rep "(AB & CD)" line can never
	 * split one way for pay and another for analytics.
	 *
	 * @return array{locality:string,party_codes:array,note:string}
	 */
	public static function parse_location_line( string $text ): array {
		$text  = trim( $text );
		$open  = (string) self::get( 'initials.open', '(' );
		$close = (string) self::get( 'initials.close', ')' );
		$o     = preg_quote( $open, '/' );
		$c     = preg_quote( $close, '/' );

		$codes = array();
		$note  = '';
		if ( preg_match( '/' . $o . '([^' . $c . ']*)' . $c . '/', $text, $m ) ) {
			$codes = self::parse_initials( $m[1] );
			// note = anything after the closing delimiter
			$after = substr( $text, (int) strpos( $text, $m[0] ) + strlen( $m[0] ) );
			$note  = trim( ltrim( trim( (string) $after ), '-: ' ) );
			$text  = trim( substr( $text, 0, (int) strpos( $text, $m[0] ) ) );
		}
		// locality = leading text, minus a trailing separator dash.
		$locality = trim( rtrim( $text, " -" ) );
		return array(
			'locality'    => $locality,
			'party_codes' => $codes,
			'note'        => $note,
		);
	}

	/**
	 * A location line's text with what is missing in it filled in: the customer's town in front when it names none, and the
	 * codes of whoever sells it when it names nobody ($instead: whoever it names). A line that has both comes back letter for
	 * letter. "Wants it by Friday" names no town: the words stay, behind the town.
	 *
	 * @param string[] $codes
	 */
	public static function complete_location_line( string $text, string $town, array $codes, bool $instead = false ): string {
		$is    = self::parse_location_line( $text );
		$town  = trim( $town );
		$town  = in_array( strtolower( $town ), array( 'unknown', '-', 'n/a' ), true ) ? '' : $town;
		$codes = array_values( array_filter( array_map( 'strtoupper', array_map( 'trim', $codes ) ), 'strlen' ) );
		$place = trim( $is['locality'], " \t-" );
		$has   = '' !== $place && ( ( '' !== $town && false !== stripos( $place, $town ) ) || self::reads_as_town( $place ) );
		$who   = $is['party_codes'];
		$new   = $codes && ( ! $who || ( $instead && $who !== $codes ) ) ? $codes : $who;
		if ( ( $has || '' === $town ) && $new === $who ) {
			return $text;
		}
		$note = $is['note'];
		if ( ! $has && '' !== $town ) {
			$note  = trim( $place . ( '' !== $place && '' !== $note ? ' ' : '' ) . $note );
			$place = $town;
		}
		return ltrim( self::build_location_line( $place, $new, $note ), " \t-" );
	}

	/** Could these words be a town's name: short, no street address, no street's name? */
	private static function reads_as_town( string $words ): bool {
		return mb_strlen( $words ) <= 30 && 1 !== preg_match( '/^\d/', $words )
			&& 1 !== preg_match( '/\b(?:st|street|ave|avenue|blvd|boulevard|rd|road|dr|drive|ln|lane|ct|court|way|pl|place|cir|circle|ter|terrace|trl|trail|hwy|highway|pkwy|parkway)\.?$/i', $words );
	}

	/* ============================================================== *
	 *  INITIALS
	 * ============================================================== */

	/** Format a list of rep codes as the writer form, e.g. "(AB & CD)" or ''. */
	public static function format_initials( array $codes ): string {
		$codes = array_values( array_filter( array_map( 'trim', $codes ), 'strlen' ) );
		if ( 'upper' === self::get( 'initials.case', 'upper' ) ) {
			$codes = array_map( 'strtoupper', $codes );
		}
		if ( empty( $codes ) ) {
			return self::get( 'initials.omit_when_empty', true ) ? '' : self::get( 'initials.open', '(' ) . self::get( 'initials.close', ')' );
		}
		$sep = (string) self::get( 'initials.multi_separator', ' & ' );
		return self::get( 'initials.open', '(' ) . implode( $sep, $codes ) . self::get( 'initials.close', ')' );
	}

	/**
	 * Parse a code group into normalised rep codes. Accepts the looser reader
	 * separators (/ , & + and), uppercases, strips non-letters, keeps tokens of
	 * the configured length, and drops reserved tokens (a place alias or a mapping
	 * code is never a rep).
	 *
	 * @return string[] Uppercased codes.
	 */
	public static function parse_initials( string $group ): array {
		$group = trim( $group );
		if ( '' === $group ) {
			return array();
		}
		$seps = (array) self::get( 'initials.parse.accept_separators', array( '/', ',', '&', '+', 'and' ) );
		// Normalise the word 'and' to a symbol separator first.
		$group = preg_replace( '/\band\b/i', '/', $group );
		$class = '';
		foreach ( $seps as $s ) {
			if ( 'and' === $s ) {
				continue;
			}
			$class .= preg_quote( $s, '/' );
		}
		$parts = preg_split( '/[' . $class . '\s]+/', $group );

		$min      = (int) self::get( 'initials.token_len.min', 2 );
		$max      = (int) self::get( 'initials.token_len.max', 4 );
		$reserved = array_map( 'strtoupper', self::reserved_tokens() );

		$out = array();
		foreach ( (array) $parts as $p ) {
			if ( self::get( 'initials.parse.strip_non_letters', true ) ) {
				$p = preg_replace( '/[^A-Za-z]/', '', $p );
			}
			$p = strtoupper( trim( (string) $p ) );
			if ( '' === $p || strlen( $p ) < $min || strlen( $p ) > $max ) {
				continue;
			}
			if ( in_array( $p, $reserved, true ) ) {
				continue; // a reserved token is never a rep code
			}
			$out[ $p ] = true;
		}
		return array_keys( $out );
	}

	/**
	 * Tokens that must not be read as a person's code: the general words plus
	 * the business's own place and source codes. A general word that is
	 * somebody's own code here (EA, NA) is that person's, so it is not
	 * among them; a word the business reserved itself always is.
	 */
	public static function reserved_tokens(): array {
		$configured = (array) self::get( 'initials.parse.reserved_tokens', array() );
		if ( null === self::$held ) {
			self::$held = class_exists( 'ZDZ_Salesperson_Code' ) ? ZDZ_Salesperson_Code::held( self::CORE_RESERVED_TOKENS ) : array();
		}
		$merged     = array_merge( array_values( array_diff( self::CORE_RESERVED_TOKENS, self::$held ) ), $configured );
		/**
		 * Filter the reserved-token set. The pack loader adds place aliases and
		 * source/product codes here so a new place can never be
		 * read as a person.
		 *
		 * @param string[] $merged
		 */
		$merged = (array) apply_filters( 'zdz_doc_reserved_tokens', $merged );
		return array_values( array_unique( array_map( 'strtoupper', array_map( 'strval', $merged ) ) ) );
	}

	/**
	 * What a code that is also a word on paperwork means, for whoever types it: '' for a code that is no such word.
	 * One the business reserved for itself names nobody; a general one names whoever has it as their own code.
	 */
	public static function code_warning( string $code ): string {
		$code = strtoupper( trim( $code ) );
		if ( '' === $code ) {
			return '';
		}
		if ( in_array( $code, self::own_reserved_tokens(), true ) ) {
			/* translators: %s: a short code */
			return sprintf( __( '%s is a word this business keeps for something else on its paperwork, so no estimate or invoice can be credited by it. Choose another code.', 'zorderz' ), $code );
		}
		if ( in_array( $code, self::CORE_RESERVED_TOKENS, true ) ) {
			/* translators: %1$s: a short code */
			return sprintf( __( '%1$s is also a word on paperwork. While somebody here has it as their code, (%1$s) after a place on an estimate or an invoice means that person, on older ones too. If your paperwork writes (%1$s) for something else, choose another code.', 'zorderz' ), $code );
		}
		return '';
	}

	/** The words this business reserved itself, on its conventions or by the filter, in capitals. */
	public static function own_reserved_tokens(): array {
		$own = (array) apply_filters( 'zdz_doc_reserved_tokens', (array) self::get( 'initials.parse.reserved_tokens', array() ) );
		return array_values( array_unique( array_map( 'strtoupper', array_filter( $own, 'is_string' ) ) ) );
	}

	/** The words a code is warned about as it is typed, for a browser: word => sentence. */
	public static function code_warnings(): array {
		$out = array();
		foreach ( array_unique( array_merge( self::CORE_RESERVED_TOKENS, self::own_reserved_tokens() ) ) as $w ) {
			$out[ $w ] = self::code_warning( (string) $w );
		}
		return $out;
	}

	/* ============================================================== *
	 *  PROVENANCE LINE
	 * ============================================================== */

	/** The line that says who made the document, or '' when it is off or nobody is named. */
	public static function provenance_line( string $initials, string $parenthetical = '' ): string {
		if ( ! self::get( 'estimate.provenance_line.enabled', false ) ) {
			return '';
		}
		$initials = trim( $initials );
		if ( '' === $initials && self::get( 'estimate.provenance_line.omit_when_unset', true ) ) {
			return '';
		}
		$tmpl = (string) self::get( 'estimate.provenance_line.template', '' );
		$paren = trim( $parenthetical );
		$line  = strtr( $tmpl, array(
			'{initials}'      => $initials,
			'{ parenthetical}' => ( '' !== $paren ? ' ' . $paren : '' ),
			'{parenthetical}' => $paren,
		) );
		return trim( $line );
	}

	/** How a provenance line may begin here: the template's words before its first placeholder, then the ones also read. */
	public static function provenance_labels(): array {
		$out = array( (string) strstr( (string) self::get( 'estimate.provenance_line.template', '' ), '{', true ) );
		foreach ( (array) self::get( 'estimate.provenance_line.also_read', array() ) as $label ) {
			$out[] = is_scalar( $label ) ? (string) $label : '';
		}
		return array_values( array_unique( array_filter( array_map( 'trim', $out ), 'strlen' ) ) );
	}

	/** True if a line of text is a provenance line (for dedupe / read-back). */
	public static function is_provenance_line( string $line ): bool {
		foreach ( self::provenance_labels() as $label ) {
			if ( 0 === stripos( trim( $line ), $label ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Merge a provenance line into existing notes, deduped first-wins: an existing
	 * provenance line is kept and the new one dropped; otherwise the new line is
	 * appended on its own line.
	 */
	public static function merge_provenance( string $existing, string $provenance ): string {
		$existing = (string) $existing;
		$lines    = preg_split( '/\r\n|\r|\n/', $existing );
		foreach ( (array) $lines as $l ) {
			if ( self::is_provenance_line( (string) $l ) ) {
				return $existing; // first wins — keep what is already there
			}
		}
		$existing = rtrim( $existing );
		return '' === $existing ? $provenance : $existing . "\n" . $provenance;
	}

	/* ============================================================== *
	 *  ROUNDING
	 * ============================================================== */

	/** Round a price per config. increment 0 = passthrough. Discounts pass raw. */
	public static function round_price( float $raw ): float {
		$inc = (float) self::get( 'rounding.price.increment', 0 );
		if ( $inc <= 0 ) {
			return $raw;
		}
		$applies = (string) self::get( 'rounding.price.applies_to', 'positive_only' );
		if ( 'positive_only' === $applies && $raw <= 0 ) {
			return $raw;
		}
		$mode = (string) self::get( 'rounding.price.mode', 'ceil' );
		$to   = self::round_to( $raw, $inc, $mode );
		return 0.0 === $to ? $raw : $to;   // below half a step: a price never rounds to nothing
	}

	private static function round_to( float $v, float $inc, string $mode ): float {
		if ( $inc <= 0 ) {
			return $v;
		}
		$n = round( $v / $inc, 6 );   // 2.3 is 23 steps of 0.1, not 22.999999999999996: a price that is a step already stays
		switch ( $mode ) {
			case 'floor':
				$n = floor( $n );
				break;
			case 'round':
				$n = round( $n );
				break;
			case 'ceil':
			default:
				$n = ceil( $n );
				break;
		}
		return (float) ( $n * $inc );
	}

	/* ============================================================== *
	 *  REFERENCE CODE  (one writer, many readers)
	 * ============================================================== */

	/**
	 * Build a reference code from tokens. Uses the with-source template when a
	 * source token is present, else the base template. Without a template of its
	 * own: the postal code and the codes there are, and '' when there is no code.
	 *
	 * @param array $tokens { postal:string, category:string, source:string }
	 */
	public static function format_reference( array $tokens ): string {
		$postal   = trim( (string) ( $tokens['postal'] ?? '' ) );
		$category = trim( (string) ( $tokens['category'] ?? '' ) );
		$source   = trim( (string) ( $tokens['source'] ?? '' ) );
		$sep      = (string) self::get( 'reference_code.separator', '-' );
		$tmpl     = self::get( '' !== $source ? 'reference_code.write_template_with_source' : 'reference_code.write_template' );
		if ( null === $tmpl ) {
			$tmpl = '' !== $category . $source ? implode( $sep, array( '{postal}', '{category}', '{source}' ) ) : '';
		}
		$out = strtr( (string) $tmpl, array(
			'{postal}'   => $postal,
			'{category}' => $category,
			'{source}'   => $source,
		) );
		return trim( preg_replace( '/' . preg_quote( $sep, '/' ) . '+/', $sep, trim( $out, $sep . ' ' ) ) );
	}

	/**
	 * Parse a reference code into its tokens by splitting on the configured
	 * separators. Positional: [postal, category, source]. Unrecognised codes
	 * return the raw string under 'raw'.
	 *
	 * @return array{postal:string,category:string,source:string,raw:string}
	 */
	public static function parse_reference( string $code ): array {
		$code  = trim( $code );
		$split = (array) self::get( 'reference_code.split_on', array( '-', '/' ) );
		$class = '';
		foreach ( $split as $s ) {
			$class .= preg_quote( $s, '/' );
		}
		$parts = preg_split( '/[' . $class . ']+/', $code );
		$parts = array_values( array_filter( array_map( 'trim', (array) $parts ), 'strlen' ) );

		$out = array( 'postal' => '', 'category' => '', 'source' => '', 'raw' => $code );
		if ( empty( $parts ) ) {
			return $out;
		}
		// A leading all-digits token is the postal.
		if ( preg_match( '/^\d{3,}$/', $parts[0] ) ) {
			$out['postal'] = array_shift( $parts );
		}
		if ( isset( $parts[0] ) ) {
			$out['category'] = $parts[0];
		}
		if ( isset( $parts[1] ) ) {
			$out['source'] = $parts[1];
		}
		return $out;
	}

	/* ============================================================== *
	 *  METADATA LINES
	 * ============================================================== */

	/**
	 * Is this a $0 metadata line rather than a product/service? A $0 line whose
	 * description matches the derived phrase allowlist, or a marked leading/trailing
	 * line, is metadata. Consumers read this instead of re-deriving "is this a
	 * product?" from text.
	 */
	public static function is_metadata_line( string $description, $unit_price = 0 ): bool {
		if ( (float) $unit_price > 0 ) {
			return false; // a priced line is a product/service by definition
		}
		$desc = strtolower( trim( $description ) );
		if ( '' === $desc ) {
			return false;
		}
		foreach ( self::phrase_allowlist() as $phrase ) {
			if ( '' !== $phrase && false !== strpos( $desc, strtolower( $phrase ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The $0-line phrase allowlist, DERIVED from metadata_lines + the configured
	 * leading/trailing line texts, so adding a metadata line automatically stops
	 * it being flagged as an un-priced product.
	 */
	public static function phrase_allowlist(): array {
		$phrases = (array) self::get( 'metadata_lines.phrase_allowlist', array() );
		foreach ( (array) self::get( 'estimate.leading', array() ) as $l ) {
			if ( ! empty( $l['description'] ) ) {
				$phrases[] = strtolower( (string) $l['description'] );
			}
			foreach ( (array) ( $l['description_synonyms'] ?? array() ) as $syn ) {
				$phrases[] = strtolower( (string) $syn );
			}
		}
		foreach ( (array) self::get( 'estimate.trailing', array() ) as $l ) {
			if ( ! empty( $l['text'] ) ) {
				$phrases[] = strtolower( (string) $l['text'] );
			}
		}
		return array_values( array_unique( array_map( 'strval', $phrases ) ) );
	}

	/* ============================================================== *
	 *  CASING
	 * ============================================================== */

	/** Title-case a string while preserving the reserved/brand/code tokens. */
	public static function to_title( string $s ): string {
		if ( '' === trim( $s ) ) {
			return $s;
		}
		$preserve = array_map( 'strtoupper', self::preserve_tokens() );
		$words    = preg_split( '/(\s+)/', $s, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out      = '';
		foreach ( (array) $words as $w ) {
			if ( preg_match( '/^\s+$/', $w ) || '' === $w ) {
				$out .= $w;
				continue;
			}
			$bare = preg_replace( '/[^A-Za-z]/', '', $w );
			if ( '' !== $bare && in_array( strtoupper( $bare ), $preserve, true ) ) {
				$out .= strtoupper( $w );
			} else {
				$out .= function_exists( 'mb_convert_case' )
					? mb_convert_case( strtolower( $w ), MB_CASE_TITLE, 'UTF-8' )
					: ucwords( strtolower( $w ) );
			}
		}
		return $out;
	}

	/** Tokens preserved verbatim under casing: config + reserved + party initials. */
	public static function preserve_tokens(): array {
		$tokens = (array) self::get( 'casing.preserve_tokens', array() );
		$tokens = array_merge( $tokens, self::CORE_RESERVED_TOKENS, self::reserved_tokens() );
		if ( class_exists( 'ZDZ_Party' ) && method_exists( 'ZDZ_Party', 'selectable_people' ) ) {
			foreach ( (array) ZDZ_Party::selectable_people() as $p ) {
				foreach ( array( 'initials', 'shown' ) as $k ) {
					if ( ! empty( $p[ $k ] ) ) {
						$tokens[] = (string) $p[ $k ];
					}
				}
			}
		}
		/** @param string[] $tokens */
		$tokens = (array) apply_filters( 'zdz_doc_preserve_tokens', $tokens );
		return array_values( array_unique( array_map( 'strval', $tokens ) ) );
	}

	/** Apply casing across an estimate's text fields. */
	private static function apply_casing( array $estimate ): array {
		$mode = (string) self::get( 'casing.mode', 'none' );
		if ( 'none' === $mode ) {
			return $estimate;
		}
		$conv = function ( $v ) use ( $mode ) {
			$v = (string) $v;
			if ( 'title' === $mode ) {
				return self::to_title( $v );
			}
			if ( 'sentence' === $mode && '' !== trim( $v ) ) {
				return function_exists( 'mb_strtoupper' )
					? mb_strtoupper( mb_substr( $v, 0, 1 ) ) . mb_substr( $v, 1 )
					: ucfirst( $v );
			}
			return $v;
		};
		foreach ( array( 'customer_name', 'customer_street', 'customer_city' ) as $f ) {
			if ( isset( $estimate[ $f ] ) ) {
				$estimate[ $f ] = $conv( $estimate[ $f ] );
			}
		}
		if ( ! empty( $estimate['line_items'] ) && is_array( $estimate['line_items'] ) ) {
			foreach ( $estimate['line_items'] as &$li ) {
				if ( isset( $li['description'] ) ) {
					$li['description'] = $conv( $li['description'] );
				}
			}
			unset( $li );
		}
		return $estimate;
	}

	/* ============================================================== *
	 *  PHONE
	 * ============================================================== */

	/** Normalise a phone number per config. Empty format = passthrough. */
	public static function format_phone( string $raw ): string {
		$fmt = (string) self::get( 'phone.format', '' );
		if ( '' === $fmt ) {
			return trim( $raw );
		}
		$digits = preg_replace( '/\D+/', '', $raw );
		if ( 11 === strlen( $digits ) && '1' === $digits[0] ) {
			$digits = substr( $digits, 1 );
		}
		if ( 10 !== strlen( $digits ) ) {
			return trim( $raw ); // unknown shape — leave as-is
		}
		return strtr( $fmt, array(
			'{area}'   => substr( $digits, 0, 3 ),
			'{prefix}' => substr( $digits, 3, 3 ),
			'{line}'   => substr( $digits, 6, 4 ),
		) );
	}

	/* ============================================================== *
	 *  MEASUREMENT NOTATION  (per-party)
	 * ============================================================== */

	/**
	 * The measurement-notation text for a user: the platform default overlaid with
	 * the party's own override. The override lives on the party (user meta
	 * zdz_notation_profile, edited on the user's profile screen by Estimates).
	 */
	public static function measurement_notation( int $user_id = 0 ): string {
		$default = (string) self::get( 'measurement_notation.default', '' );
		if ( $user_id <= 0 ) {
			return $default;
		}
		$override = (string) get_user_meta( $user_id, 'zdz_notation_profile', true );
		return '' !== $override ? $override : $default;
	}

	/* ============================================================== *
	 *  REST — publish the conventions to JS
	 * ============================================================== */

	public static function register_routes(): void {
		register_rest_route(
			ZDZ_REST_NS,
			'/doc-conventions',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_conventions' ),
				'permission_callback' => function () {
					return is_user_logged_in();
				},
			)
		);
	}

	public static function rest_conventions( WP_REST_Request $request ) {
		$c = self::config();
		// Publish the read-only view a widget needs; secrets/none here anyway.
		return rest_ensure_response( array(
			'conventions'     => $c,
			'reserved_tokens' => self::reserved_tokens(),
			'preserve_tokens' => self::preserve_tokens(),
		) );
	}

	/* ============================================================== *
	 *  Internals
	 * ============================================================== */

	/** Recursive array merge where scalar/leaf values from $over win. */
	private static function deep_merge( array $base, array $over ): array {
		foreach ( $over as $k => $v ) {
			if ( is_array( $v ) && isset( $base[ $k ] ) && is_array( $base[ $k ] ) && self::is_assoc( $base[ $k ] ) ) {
				$base[ $k ] = self::deep_merge( $base[ $k ], $v );
			} else {
				$base[ $k ] = $v;
			}
		}
		return $base;
	}

	private static function is_assoc( array $a ): bool {
		if ( array() === $a ) {
			return true;
		}
		return array_keys( $a ) !== range( 0, count( $a ) - 1 );
	}
}

ZDZ_Doc_Conventions::init();
