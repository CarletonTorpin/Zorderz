<?php
/**
 * ZL_Sells: what the business sells and where its leads belong, as a search for leads needs to know it (Leads, Settings,
 * "What you sell"; option zl_sells, and zl_area_from with zl_territories for the area).
 *
 *   from_catalog   the kinds and their words come from the catalog: every item that is counted, by its name and its other words;
 *                  and a lead goes in the pipeline that Estimates' settings name for such an item
 *   kinds          more kinds, or a site without a catalog: name => words. A typed kind of the same name replaces the catalog's
 *   general        words so general that alone they would take nearly every customer
 *   season         month (1 to 12) => points, 0 to 5, that a lead gets in that month
 *   pipelines      words of a purchase => the pipeline in the CRM; these come before the catalog's
 *   other          the pipeline of a lead that fits none of them
 *   not_for_leads  words of the names of pipelines that are not for sales
 *
 * On a new site the kinds come from the catalog and the area from Territories. A site that had Leads before keeps what it had
 * until somebody chooses, because both change which leads come first and which are held back. The filters of the same purpose
 * (app.php) still have the last word.
 *
 *   # rules.yml
 *   leads:
 *     from_catalog: true
 *     kinds: { Lamps: [lamp, lantern] }
 *     general_words: [lamp]
 *     season: { march: 5, april: 3 }
 *     area_from: territories              # or: own
 *     areas: { "00011": AB }              # own: postal code, or how it begins, => territory
 *   # mappings.yml
 *   crm:
 *     lead_pipelines: { garden-lamp: Installations }     # by catalog item, shared with Estimates
 *     lead_pipeline_words: { "lamp post": Installations }
 *     lead_pipeline_other: Sales
 *     pipelines_not_for_leads: [survey]
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZL_Sells {

	const OPTION      = 'zl_sells';
	const AREA_OPTION = 'zl_area_from';
	const AREA_LIST   = 'zl_territories';

	const NOT_FOR_LEADS = array( 'satisfaction', 'survey' );

	const MONTHS = array( 'january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december' );

	const MAX_ROWS = 200;
	const MAX_LEN  = 80;

	/** @var array{0:string,1:array}|null what the kinds were last worked out from, and the kinds: a search asks about every invoice line */
	private static $kinds = null;

	/** The first settings of a site that never had Leads. */
	public static function start(): void {
		add_option( self::OPTION, array( 'from_catalog' => 1 ) );
		add_option( self::AREA_OPTION, 'territories' );
	}

	/** @return array{from_catalog:bool, kinds:array<string,string[]>, general:string[], season:array<int,int>, pipelines:array<string,string>, other:string, not_for_leads:string[]} */
	public static function get(): array {
		$v = get_option( self::OPTION, array() );
		return self::clean( is_array( $v ) ? $v : array() );
	}

	/* ── what is read ─────────────────────────────────────────────────────────────────────────── */

	private static function low( $s ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( (string) $s ), 'UTF-8' ) : strtolower( trim( (string) $s ) );
	}

	/** The catalog's kinds: name => words, the kind with the longest word first, so that "garden lamp" is asked before "lamp". */
	private static function catalog(): array {
		if ( ! class_exists( 'ZDZ_Item_Engine' ) || ! method_exists( 'ZDZ_Item_Engine', 'aliases' ) ) {
			return array();
		}
		$by = array();
		foreach ( (array) ZDZ_Item_Engine::aliases() as $word => $id ) {
			$by[ (string) $id ][] = self::low( $word );
		}
		$out = array();
		foreach ( (array) ZDZ_Item_Engine::count_categories() as $id => $m ) {
			$words = array_merge( $by[ (string) $id ] ?? array(), array( self::low( $m['display_name'] ?? '' ) ) );
			$words = array_values( array_unique( array_filter( $words, static function ( $w ) {
				return mb_strlen( $w ) >= 3;
			} ) ) );
			$name  = trim( (string) ( ( $m['unit_noun_plural'] ?? '' ) ?: ( $m['display_name'] ?? '' ) ) );
			$name  = isset( $out[ $name ] ) || '' === $name ? trim( (string) ( $m['display_name'] ?? $id ) ) : $name;
			if ( $words && '' !== $name ) {
				$out[ $name ] = array( 'id' => (string) $id, 'words' => $words );
			}
		}
		uasort( $out, static function ( $a, $b ) {
			return max( array_map( 'mb_strlen', $b['words'] ) ) <=> max( array_map( 'mb_strlen', $a['words'] ) );
		} );
		return $out;
	}

	/** Every kind and its words, in lower case; the ones that were typed first. */
	public static function kinds(): array {
		$key = md5( (string) wp_json_encode( get_option( self::OPTION, array() ) ) . '|' . ( class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'version' ) ? (string) ZDZ_Item_Engine::version() : '' ) );
		if ( null !== self::$kinds && self::$kinds[0] === $key ) {
			return self::$kinds[1];
		}
		$v   = self::get();
		$out = array();
		foreach ( $v['kinds'] as $name => $words ) {
			$out[ $name ] = array_map( array( __CLASS__, 'low' ), $words );
		}
		$typed = array_map( array( __CLASS__, 'low' ), array_keys( $out ) );
		foreach ( $v['from_catalog'] ? self::catalog() : array() as $name => $k ) {
			if ( ! in_array( self::low( $name ), $typed, true ) ) {
				$out[ $name ] = $k['words'];
			}
		}
		self::$kinds = array( $key, $out );
		return $out;
	}

	/** word => the other words of the same kind. */
	public static function aliases(): array {
		$out = array();
		foreach ( self::kinds() as $words ) {
			foreach ( count( $words ) > 1 ? $words : array() as $w ) {
				$out[ $w ] = array_values( array_diff( $words, array( $w ) ) );
			}
		}
		return $out;
	}

	/** The single words among them that are clear enough to look for by themselves: all but the general ones. */
	public static function single_words(): array {
		$out = array();
		foreach ( self::kinds() as $words ) {
			foreach ( $words as $w ) {
				if ( false === strpos( $w, ' ' ) ) {
					$out[ $w ] = $w;
				}
			}
		}
		return array_values( array_diff( $out, self::get()['general'] ) );
	}

	/** Which words lead to which pipeline: { pipeline, keywords } each, the typed ones first. */
	public static function pipeline_rules(): array {
		$v   = self::get();
		$out = array();
		foreach ( $v['pipelines'] as $words => $pipeline ) {
			$out[] = array( 'pipeline' => $pipeline, 'keywords' => array_values( array_filter( array_map( array( __CLASS__, 'low' ), explode( ',', (string) $words ) ), 'strlen' ) ) );
		}
		if ( $v['from_catalog'] ) {
			$map = (array) ( ( (array) apply_filters( 'zdz_crm_mappings', array() ) )['pipelines'] ?? array() );
			foreach ( $map ? self::catalog() : array() as $k ) {
				$to = $map[ $k['id'] ]['external_id'] ?? '';
				if ( is_scalar( $to ) && '' !== trim( (string) $to ) ) {
					$out[] = array( 'pipeline' => trim( (string) $to ), 'keywords' => $k['words'] );
				}
			}
		}
		return $out;
	}

	/* ── the area ─────────────────────────────────────────────────────────────────────────────── */

	/** 'territories' (that app says who works where) or 'own' (this app's own list). */
	public static function area_from(): string {
		return 'territories' === get_option( self::AREA_OPTION, 'own' ) && self::has_territories() ? 'territories' : 'own';
	}

	public static function has_territories(): bool {
		return class_exists( 'ZTER_DB' ) && method_exists( 'ZTER_DB', 'area_codes' );
	}

	/** Postal code, or how it begins, or a place => territory: whose it is, several people as "AB/CD". */
	public static function area(): array {
		if ( 'territories' === self::area_from() ) {
			return array_map( static function ( $codes ) {
				return implode( '/', $codes );
			}, ZTER_DB::area_codes() );
		}
		$raw = get_option( self::AREA_LIST, '' );
		$map = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : ( is_array( $raw ) ? $raw : array() );
		return is_array( $map ) ? $map : array();
	}

	/** Is the area one of places? As the country has it, or as Territories says where that app is asked. */
	public static function by_place(): bool {
		return 'territories' === self::area_from() && class_exists( 'ZTER_Area' ) ? ZTER_Area::by_place() : ! ZDZ_Postcode::used();
	}

	/** The territories of one of the salespeople ({ code, territories }): as listed, and where Territories says who works where also their own code. */
	public static function codes_of( array $sp ): array {
		$codes = array_filter( array_map( 'trim', explode( ',', strtoupper( (string) ( $sp['territories'] ?? '' ) ) ) ), 'strlen' );
		if ( 'territories' === self::area_from() ) {
			$codes[] = strtoupper( trim( (string) ( $sp['code'] ?? '' ) ) );
		}
		return array_values( array_unique( $codes ) );
	}

	/** Is a lead's territory one of these? A territory of several people ("AB/CD") is each one's. */
	public static function covers( string $territory, array $codes ): bool {
		return (bool) array_intersect( array_map( 'trim', explode( '/', strtoupper( $territory ) ) ), $codes );
	}

	/* ── what is written ──────────────────────────────────────────────────────────────────────── */

	private static function line( $s ): string {
		$s = is_scalar( $s ) ? trim( (string) preg_replace( '/[\x00-\x1F\x7F\s]+/u', ' ', wp_strip_all_tags( (string) $s ) ) ) : '';
		return mb_substr( $s, 0, self::MAX_LEN );
	}

	/** Words from a list, or typed with commas or on lines of their own. */
	private static function words( $v, bool $low = true ): array {
		$out = array();
		foreach ( is_array( $v ) ? $v : (array) preg_split( '/[,\r\n]+/u', is_scalar( $v ) ? (string) $v : '' ) as $w ) {
			$w = $low ? self::low( self::line( $w ) ) : self::line( $w );
			if ( '' !== $w ) {
				$out[ $w ] = $w;
			}
		}
		return array_slice( array_values( $out ), 0, self::MAX_ROWS );
	}

	/** "left <sign> right" a line, or a map already. */
	private static function pairs( $v, string $sign ): array {
		if ( is_array( $v ) ) {
			return $v;
		}
		$out = array();
		foreach ( (array) preg_split( '/\R/u', is_scalar( $v ) ? (string) $v : '' ) as $l ) {
			$p = explode( $sign, (string) $l, 2 );
			if ( 2 === count( $p ) && '' !== trim( $p[0] ) && '' !== trim( $p[1] ) ) {
				$out[ trim( $p[0] ) ] = $p[1];
			}
		}
		return $out;
	}

	/** The typed lines that pairs() and clean() leave out: no sign in them, or nothing on one side of it. */
	private static function unread( $v, string $sign ): array {
		$out = array();
		foreach ( is_scalar( $v ) ? (array) preg_split( '/\R/u', (string) $v ) : array() as $l ) {
			$p = explode( $sign, (string) $l, 2 );
			if ( '' !== trim( (string) $l ) && ( 2 !== count( $p ) || ! self::words( $p[0] ) || ! self::words( $p[1] ) ) ) {
				$out[] = '"' . self::line( $l ) . '"';
			}
		}
		return $out;
	}

	/** The settings page's save: what clean() keeps, and a sentence about each line it could not read. */
	public static function save( $v ): array {
		$typed = is_array( $v ) ? $v : array();
		$say   = array(
			/* translators: %s: the lines that were left out, in quotes */
			array( 'zl_kinds', self::unread( $typed['kinds'] ?? '', ':' ), __( 'More kinds: these lines were left out: %s. Type the kind, a colon, and its words.', 'zorderz' ) ),
			/* translators: %s: the lines that were left out, in quotes */
			array( 'zl_pipelines', self::unread( $typed['pipelines'] ?? '', '=' ), __( 'Pipelines: these lines were left out: %s. Type the words, an equals sign, and the pipeline.', 'zorderz' ) ),
		);
		foreach ( function_exists( 'add_settings_error' ) ? $say : array() as $x ) {
			if ( $x[1] ) {
				add_settings_error( 'zl_options_group', $x[0], esc_html( sprintf( $x[2], implode( ', ', array_slice( $x[1], 0, 5 ) ) ) ) );
			}
		}
		return self::clean( $v );
	}

	/** What the form, a pack or the stored option holds, each part in its own shape and nothing else. */
	public static function clean( $v ): array {
		$v   = is_array( $v ) ? $v : array();
		$out = array( 'from_catalog' => ! empty( $v['from_catalog'] ), 'kinds' => array(), 'general' => self::words( $v['general'] ?? array() ), 'season' => array(), 'pipelines' => array(),
			'other' => self::line( $v['other'] ?? '' ), 'not_for_leads' => array_key_exists( 'not_for_leads', $v ) ? self::words( $v['not_for_leads'] ) : self::NOT_FOR_LEADS );
		foreach ( self::pairs( $v['kinds'] ?? array(), ':' ) as $name => $words ) {
			$name  = self::line( $name );
			$words = self::words( $words );
			if ( '' !== $name && $words && count( $out['kinds'] ) < self::MAX_ROWS ) {
				$out['kinds'][ $name ] = $words;
			}
		}
		foreach ( is_array( $v['season'] ?? null ) ? $v['season'] : array() as $m => $points ) {
			$n = is_numeric( $m ) ? (int) $m : (int) array_search( strtolower( trim( (string) $m ) ), self::MONTHS, true ) + ( in_array( strtolower( trim( (string) $m ) ), self::MONTHS, true ) ? 1 : 0 );
			if ( $n >= 1 && $n <= 12 && is_numeric( $points ) && (int) $points > 0 ) {
				$out['season'][ $n ] = min( 5, (int) $points );
			}
		}
		foreach ( self::pairs( $v['pipelines'] ?? array(), '=' ) as $words => $pipeline ) {
			$words    = implode( ', ', self::words( (string) $words ) );
			$pipeline = self::line( $pipeline );
			if ( '' !== $words && '' !== $pipeline && count( $out['pipelines'] ) < self::MAX_ROWS ) {
				$out['pipelines'][ $words ] = $pipeline;
			}
		}
		return $out;
	}

	/** The area as typed: "postal code = territory" a line, stored as Leads has always stored it. A line that is none is said. */
	public static function save_area( $raw ): string {
		if ( is_array( $raw ) || ( is_string( $raw ) && '' !== $raw && '{' === $raw[0] ) ) {
			$rows = is_array( $raw ) ? $raw : (array) json_decode( $raw, true );
		} else {
			$rows = array();
			foreach ( (array) preg_split( '/\R/u', is_scalar( $raw ) ? (string) $raw : '' ) as $l ) {
				$p = explode( '=', (string) $l, 2 );
				if ( '' !== trim( (string) $l ) ) {
					$rows[ trim( $p[0] ) ] = $p[1] ?? '';
				}
			}
		}
		$map = array();
		$bad = array();
		foreach ( $rows as $code => $to ) {
			$key = ZDZ_Postcode::used() ? ZDZ_Postcode::area( (string) $code ) : ZDZ_Postcode::place_key( (string) $code );
			$to  = strtoupper( self::line( $to ) );
			if ( '' !== $key && '' !== $to ) {
				$map[ $key ] = $to;
			} else {
				$bad[] = '"' . self::line( $code . ( '' !== $to ? ' = ' . $to : '' ) ) . '"';
			}
		}
		if ( $bad && function_exists( 'add_settings_error' ) ) {
			/* translators: %s: the lines that were left out, in quotes */
			add_settings_error( 'zl_options_group', 'zl_area', esc_html( sprintf( __( 'Service area: these lines were left out: %s. Type a postal code, an equals sign, and a territory.', 'zorderz' ), implode( ', ', array_slice( $bad, 0, 5 ) ) ) ) );
		}
		return $map ? (string) wp_json_encode( $map, JSON_FORCE_OBJECT ) : '';
	}

	public static function register(): void {
		register_setting( 'zl_options_group', self::OPTION, array( 'type' => 'array', 'default' => array(), 'sanitize_callback' => array( __CLASS__, 'save' ) ) );
		register_setting( 'zl_options_group', self::AREA_OPTION, array( 'type' => 'string', 'default' => 'own', 'sanitize_callback' => static function ( $v ) {
			return 'territories' === $v ? 'territories' : 'own';
		} ) );
		register_setting( 'zl_options_group', self::AREA_LIST, array( 'type' => 'string', 'default' => '', 'sanitize_callback' => array( __CLASS__, 'save_area' ) ) );
	}

	/** The rows of the settings page. */
	public static function rows(): void {
		$v     = self::get();
		$name  = self::OPTION;
		$kinds = array();
		foreach ( $v['kinds'] as $k => $words ) {
			$kinds[] = $k . ': ' . implode( ', ', $words );
		}
		$pipes = array();
		foreach ( $v['pipelines'] as $words => $p ) {
			$pipes[] = $words . ' = ' . $p;
		}
		$area = array();
		$raw  = get_option( self::AREA_LIST, '' );
		foreach ( (array) ( is_string( $raw ) ? json_decode( $raw, true ) : $raw ) as $code => $to ) {
			$area[] = $code . ' = ' . ( is_scalar( $to ) ? $to : '' );
		}
		$items = count( self::catalog() );
		$from  = get_option( self::AREA_OPTION, 'own' );
		$text  = static function ( string $id, string $field, array $lines, string $about, int $rows = 4 ): void {
			echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $field ) . '" rows="' . (int) $rows . '" style="width:400px;max-width:100%;">' . esc_textarea( implode( "\n", $lines ) ) . '</textarea><p class="description">' . esc_html( $about ) . '</p>';
		};
		?>
		<h2><?php esc_html_e( 'What you sell', 'zorderz' ); ?></h2>
		<p class="description" style="max-width:700px;"><?php esc_html_e( 'A search counts what each customer bought by these kinds, a lead gets points for each kind, and the lead\'s title in the CRM names them.', 'zorderz' ); ?></p>
		<table class="form-table">
			<tr>
				<th><?php esc_html_e( 'Kinds', 'zorderz' ); ?></th>
				<td><input type="hidden" name="<?php echo esc_attr( $name ); ?>[from_catalog]" value="0" />
					<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[from_catalog]" value="1" <?php checked( $v['from_catalog'] ); ?> /> <?php esc_html_e( 'Take the kinds, their words, and their pipelines from the catalog', 'zorderz' ); ?></label>
					<p class="description">
					<?php
					/* translators: %d: how many items of the catalog are counted */
					echo esc_html( sprintf( _n( 'The catalog has %d item that is counted.', 'The catalog has %d items that are counted.', $items, 'zorderz' ), $items ) );
					?>
					</p></td>
			</tr>
			<tr>
				<th><label for="zl-kinds"><?php esc_html_e( 'More kinds', 'zorderz' ); ?></label></th>
				<td><?php $text( 'zl-kinds', $name . '[kinds]', $kinds, __( 'One a line: the kind, a colon, and the words your invoices use for it, with commas. For example "Lamps: lamp, lantern".', 'zorderz' ) ); ?></td>
			</tr>
			<tr>
				<th><label for="zl-general"><?php esc_html_e( 'Words that are too general', 'zorderz' ); ?></label></th>
				<td><?php $text( 'zl-general', $name . '[general]', $v['general'], __( 'One a line: words that stand on nearly every invoice. Typed alone as a product filter they find nobody.', 'zorderz' ), 2 ); ?></td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Season', 'zorderz' ); ?></th>
				<td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Points for each month', 'zorderz' ); ?></legend>
					<?php for ( $m = 1; $m <= 12; $m++ ) : ?>
					<label style="display:inline-block;margin:0 12px 8px 0;"><?php echo esc_html( date_i18n( 'M', gmmktime( 12, 0, 0, $m, 15, 2024 ) ) ); ?> <input type="number" min="0" max="5" step="1" class="small-text" name="<?php echo esc_attr( $name . '[season][' . $m . ']' ); ?>" value="<?php echo esc_attr( (string) ( $v['season'][ $m ] ?? 0 ) ); ?>" /></label>
					<?php endfor; ?></fieldset>
					<p class="description"><?php esc_html_e( 'Points of a lead\'s 100 that it gets in that month, 0 to 5: for the months your customers think of you.', 'zorderz' ); ?></p></td>
			</tr>
		</table>
		<h2><?php esc_html_e( 'Pipelines', 'zorderz' ); ?></h2>
		<table class="form-table">
			<tr>
				<th><label for="zl-pipelines"><?php esc_html_e( 'By what they bought', 'zorderz' ); ?></label></th>
				<td><?php $text( 'zl-pipelines', $name . '[pipelines]', $pipes, __( 'One a line: words of the purchase with commas, an equals sign, and the pipeline exactly as the CRM shows it. For example "lamp post, floodlight = Installations". The pipelines you gave your catalog items under Zorderz → Settings are used too, where the box above is ticked.', 'zorderz' ) ); ?></td>
			</tr>
			<tr>
				<th><label for="zl-pipe-other"><?php esc_html_e( 'Everything else', 'zorderz' ); ?></label></th>
				<td><input type="text" id="zl-pipe-other" class="regular-text" maxlength="<?php echo (int) self::MAX_LEN; ?>" name="<?php echo esc_attr( $name ); ?>[other]" value="<?php echo esc_attr( $v['other'] ); ?>" />
					<p class="description"><?php esc_html_e( 'The pipeline of a lead that fits none of them. Blank: the CRM\'s own.', 'zorderz' ); ?></p></td>
			</tr>
			<tr>
				<th><label for="zl-pipe-not"><?php esc_html_e( 'Not for leads', 'zorderz' ); ?></label></th>
				<td><?php $text( 'zl-pipe-not', $name . '[not_for_leads]', $v['not_for_leads'], __( 'One a line: a word of the names of pipelines that are not for sales. A lead is never put in one because its name resembles a purchase.', 'zorderz' ), 2 ); ?></td>
			</tr>
		</table>
		<h2><?php esc_html_e( 'Service area', 'zorderz' ); ?></h2>
		<table class="form-table">
			<tr>
				<th><?php esc_html_e( 'Who works where', 'zorderz' ); ?></th>
				<td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Who works where', 'zorderz' ); ?></legend>
					<label style="display:block;margin:0 0 6px;"><input type="radio" name="<?php echo esc_attr( self::AREA_OPTION ); ?>" value="territories" <?php checked( 'territories' === $from ); ?> <?php disabled( ! self::has_territories() && 'territories' !== $from ); ?> /> <?php esc_html_e( 'As the Territories app says', 'zorderz' ); ?></label>
					<label style="display:block;"><input type="radio" name="<?php echo esc_attr( self::AREA_OPTION ); ?>" value="own" <?php checked( 'territories' !== $from ); ?> /> <?php esc_html_e( 'The list below', 'zorderz' ); ?></label></fieldset>
					<p class="description" style="max-width:700px;"><?php esc_html_e( 'A search for one salesperson holds back customers outside their area, and says how many. Without any area nobody is held back.', 'zorderz' ); ?></p></td>
			</tr>
			<tr>
				<th><label for="zl-area"><?php esc_html_e( 'Own list', 'zorderz' ); ?></label></th>
				<td><?php $text( 'zl-area', self::AREA_LIST, $area, ZDZ_Postcode::used()
					/* translators: %s: the word for a postal code */
					? ( ZDZ_Postcode::zip() ? sprintf( __( 'One a line: a %s, an equals sign, and a territory of the list of salespeople above.', 'zorderz' ), ZDZ_Postcode::word() )
						/* translators: %s: the word for a postal code */
						: sprintf( __( 'One a line: a %s or how it begins, an equals sign, and a territory of the list of salespeople above.', 'zorderz' ), ZDZ_Postcode::word() ) )
					: __( 'One a line: a place, an equals sign, and a territory of the list of salespeople above.', 'zorderz' ), 5 ); ?></td>
			</tr>
		</table>
		<?php
	}

	/* ── an Identity Pack ─────────────────────────────────────────────────────────────────────── */

	const RULES    = array( 'leads.from_catalog' => 'from_catalog', 'leads.kinds' => 'kinds', 'leads.general_words' => 'general', 'leads.season' => 'season', 'leads.area_from' => '', 'leads.areas' => '' );
	const MAPPINGS = array( 'crm.lead_pipeline_words' => 'pipelines', 'crm.lead_pipeline_other' => 'other', 'crm.pipelines_not_for_leads' => 'not_for_leads' );

	public static function register_pack( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['leads-sells']     = ZDZ_Identity_Pack::option_consumer( __( 'Leads: what you sell', 'zorderz' ), 'rules', array_keys( self::RULES ), array( __CLASS__, 'plan' ) );
			$consumers['leads-pipelines'] = ZDZ_Identity_Pack::option_consumer( __( 'Leads: pipelines', 'zorderz' ), 'mappings', array_keys( self::MAPPINGS ), array( __CLASS__, 'plan' ) );
		}
		return $consumers;
	}

	public static function plan( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$no   = static function ( string $path, string $why ) use ( &$plan ): void {
			$plan['refused'][] = array( 'path' => $path, 'why' => $why );
		};
		foreach ( $data as $path => $v ) {
			$key = ( self::RULES + self::MAPPINGS )[ $path ] ?? null;
			if ( 'leads.area_from' === $path ) {
				in_array( $v, array( 'own', 'territories' ), true ) ? ZDZ_Identity_Pack::plan_option( $plan, $path, self::AREA_OPTION, $v ) : $no( $path, __( '"territories" or "own".', 'zorderz' ) );
			} elseif ( 'leads.areas' === $path ) {
				$map = is_array( $v ) ? self::save_area( $v ) : '';
				'' !== $map && count( (array) json_decode( $map, true ) ) === count( $v ) ? ZDZ_Identity_Pack::plan_option( $plan, $path, self::AREA_LIST, $map ) : $no( $path, __( 'A map of postal codes, or places where there are none, to territories.', 'zorderz' ) );
			} elseif ( 'from_catalog' === $key ) {
				is_bool( $v ) ? ZDZ_Identity_Pack::plan_key( $plan, $path, self::OPTION, $key, $v ) : $no( $path, __( 'true or false.', 'zorderz' ) );
			} elseif ( null !== $key ) {
				$new = self::clean( array( $key => $v ) )[ $key ];
				if ( ! $new || ( is_array( $v ) && is_array( $new ) && count( $new ) < count( $v ) ) ) {
					$no( $path, __( 'Not in the shape the guide shows, or a part of it is empty.', 'zorderz' ) );
				} else {
					ZDZ_Identity_Pack::plan_key( $plan, $path, self::OPTION, $key, $new );
				}
			}
		}
		return $plan;
	}
}

add_filter( 'zdz_identity_pack_consumers', array( 'ZL_Sells', 'register_pack' ) );
