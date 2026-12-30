<?php
/**
 * Zorderz — Business Profile admin screens
 *
 * Two screens under the Zorderz menu:
 *
 *   Business Profile — the form where a business says who it is.
 *
 *   Identity Pack — load a business's identity from files instead of typing it.
 *   Preview shows the actual diff; applying requires a typed confirmation; a
 *   snapshot is taken first so it can be reverted.
 *
 * Nothing of a pack is written without a preview, a typed confirmation, a snapshot,
 * and a log entry, so every value can be traced to a decision and taken back.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Business_Profile_Admin {

	const PARENT = 'zdz-core-settings';
	const SLUG   = 'zdz-business-profile';
	const PACK   = 'zdz-identity-pack';

	/** Notices to render on the next page load of this request. */
	private static $notices = [];

	/** The pack that was just added on this request, whose changes the page shows at once. */
	private static $uploaded = '';

	public static function init() {
		add_action( 'admin_menu', [ __CLASS__, 'add_pages' ] );
		add_action( 'admin_init', [ __CLASS__, 'handle_post' ] );
	}

	public static function add_pages() {
		add_submenu_page(
			self::PARENT,
			__( 'Business Profile', 'zorderz' ),
			__( 'Business Profile', 'zorderz' ),
			'manage_options',
			self::SLUG,
			[ __CLASS__, 'render_profile' ]
		);
		add_submenu_page(
			self::PARENT,
			__( 'Identity Pack', 'zorderz' ),
			__( 'Identity Pack', 'zorderz' ),
			'manage_options',
			self::PACK,
			[ __CLASS__, 'render_pack' ]
		);
	}

	/**
	 * The editable field map: profile dot-path => [label, type, help].
	 *
	 * Grouped for rendering, but the paths are the authority — the form posts dot
	 * paths, so adding a field here is the only change needed to expose it.
	 */
	public static function fields() {
		return [
			'identity' => [
				'label'  => __( 'Identity', 'zorderz' ),
				'intro'  => __( 'Anything left blank falls back to this site\'s own title and tagline, so a fresh install is still coherent.', 'zorderz' ),
				'fields' => [
					'identity.trading_name' => [ __( 'Business name', 'zorderz' ), 'text', __( 'The name customers know. Used everywhere the app names the business.', 'zorderz' ) ],
					'identity.legal_name'   => [ __( 'Legal name', 'zorderz' ), 'text', __( 'For contracts and documents, if it differs.', 'zorderz' ) ],
					'identity.short_name'   => [ __( 'Short name', 'zorderz' ), 'text', __( 'For tight spaces and the home-screen icon label.', 'zorderz' ) ],
					'identity.short_code'   => [ __( 'Short code', 'zorderz' ), 'text', __( 'An internal abbreviation, e.g. on paperwork. Reserved so it can never be read as a person\'s initials.', 'zorderz' ) ],
					'identity.tagline'      => [ __( 'Tagline', 'zorderz' ), 'text', '' ],
					'identity.industry'     => [ __( 'Industry', 'zorderz' ), 'text', __( 'Plain words, e.g. "furniture repair". Used to describe the business, not to categorise it.', 'zorderz' ) ],
					'identity.license'      => [ __( 'License line', 'zorderz' ), 'text', __( 'Rendered as-is where a registration number is shown.', 'zorderz' ) ],
					'identity.former_names' => [ __( 'Former names', 'zorderz' ), 'list', __( 'One per line. Shown as "formerly …" where old paperwork may not match.', 'zorderz' ) ],
				],
			],
			'contact' => [
				'label'  => __( 'Contact', 'zorderz' ),
				'fields' => [
					'contact.phone'            => [ __( 'Main phone', 'zorderz' ), 'text', '' ],
					'contact.phone_alt'        => [ __( 'Alternate phone', 'zorderz' ), 'text', '' ],
					'contact.email'            => [ __( 'Contact email', 'zorderz' ), 'email', __( 'Falls back to the WordPress admin email.', 'zorderz' ) ],
					'contact.hours'            => [ __( 'Office hours', 'zorderz' ), 'text', __( 'As you\'d write them to a customer.', 'zorderz' ) ],
					'contact.address.street'   => [ __( 'Street', 'zorderz' ), 'text', '' ],
					'contact.address.locality' => [ __( 'City', 'zorderz' ), 'text', '' ],
					'contact.address.region'   => [ __( 'State / region', 'zorderz' ), 'text', '' ],
					'contact.address.postal'   => [ __( 'Postal code', 'zorderz' ), 'text', '' ],
					'contact.address.country'  => [ __( 'Country', 'zorderz' ), 'text', '' ],
				],
			],
			'web' => [
				'label'  => __( 'Web', 'zorderz' ),
				'fields' => [
					'web.app_domain'       => [ __( 'App domain', 'zorderz' ), 'text', __( 'Where this app lives. Falls back to this site\'s host.', 'zorderz' ) ],
					'web.marketing_domain' => [ __( 'Marketing domain', 'zorderz' ), 'text', __( 'The public website, if it is a different host.', 'zorderz' ) ],
					'web.public_pages'     => [ __( 'Pages for visitors', 'zorderz' ), 'select', __( 'Is this WordPress also your public website? Then anyone may read its published pages and posts, and its feeds and sitemap list them. The home address stays the sign-in page of the app. Files, people, and what the apps keep are never shown to visitors.', 'zorderz' ) ],
					'web.review_google'    => [ __( 'Google review link', 'zorderz' ), 'url', '' ],
					'web.review_page'      => [ __( 'Own review page', 'zorderz' ), 'url', '' ],
				],
			],
			'senders' => [
				'label'  => __( 'Outgoing mail', 'zorderz' ),
				'intro'  => __( 'Who mail appears to come from. Leave a purpose blank and it inherits the default; leave the default blank and it inherits WordPress.', 'zorderz' ),
				'fields' => [
					'senders.default.name'    => [ __( 'Default from-name', 'zorderz' ), 'text', '' ],
					'senders.default.email'   => [ __( 'Default from-address', 'zorderz' ), 'email', '' ],
					'senders.alerts.name'     => [ __( 'Alerts from-name', 'zorderz' ), 'text', '' ],
					'senders.alerts.email'    => [ __( 'Alerts from-address', 'zorderz' ), 'email', '' ],
					'senders.surveys.name'    => [ __( 'Surveys from-name', 'zorderz' ), 'text', '' ],
					'senders.surveys.email'   => [ __( 'Surveys from-address', 'zorderz' ), 'email', '' ],
					'senders.messaging.name'  => [ __( 'Messaging from-name', 'zorderz' ), 'text', '' ],
					'senders.messaging.email' => [ __( 'Messaging from-address', 'zorderz' ), 'email', '' ],
					'senders.documents.name'  => [ __( 'Documents from-name', 'zorderz' ), 'text', '' ],
					'senders.documents.email' => [ __( 'Documents from-address', 'zorderz' ), 'email', '' ],
				],
			],
			'locale' => [
				'label'  => __( 'Locale', 'zorderz' ),
				'intro'  => __( 'How money, dates, times, numbers, units and address words are written. Anything left blank follows the country in Contact → Address (else the site language\'s country, else the United States).', 'zorderz' ),
				'fields' => [
					'locale.timezone'      => [ __( 'Timezone', 'zorderz' ), 'text', __( 'Falls back to the WordPress timezone.', 'zorderz' ) ],
					'locale.currency'      => [ __( 'Currency code', 'zorderz' ), 'text', '' ],
					'locale.currency_sign' => [ __( 'Currency symbol', 'zorderz' ), 'text', '' ],
					'locale.date_format'   => [ __( 'Date format', 'zorderz' ), 'text', __( 'PHP date format, e.g. n/j/Y. Dates written with the month\'s name follow it: day first unless this starts with the month.', 'zorderz' ) ],
					'locale.locale'        => [ __( 'Language', 'zorderz' ), 'text', __( 'A language code such as en_GB. Falls back to the site language.', 'zorderz' ) ],
					'locale.units'         => [ __( 'Units', 'zorderz' ), 'select', __( 'Temperatures, rain and lengths shown to people. Prep\'s cut lists measure in inches either way.', 'zorderz' ) ],
					'locale.number_format' => [ __( 'Numbers', 'zorderz' ), 'select', '' ],
					'locale.time_format'   => [ __( 'Time', 'zorderz' ), 'select', '' ],
					'locale.postcode_label' => [ __( 'Postal code is called', 'zorderz' ), 'text', __( 'The word forms and lists use. Leave it blank and it follows the country: ZIP in the United States, Postcode in the United Kingdom, Postal code in Canada.', 'zorderz' ) ],
					'locale.region_label'  => [ __( 'Region is called', 'zorderz' ), 'text', __( 'Leave it blank and it follows the country: State, County, Province or Region.', 'zorderz' ) ],
				],
			],
			'paper' => ZDZ_Business_Profile_Paper::group(),
			'legal' => [
				'label'  => __( 'Legal', 'zorderz' ),
				'intro'  => __( 'The legal pack an app uses for customer agreements: public law, chosen here, with the job address\'s state adding its own layer. Packs are a starting point, not legal advice: have your own lawyer review them.', 'zorderz' ),
				'fields' => [
					'legal.agreement_pack' => [ __( 'Legal pack', 'zorderz' ), 'select', __( 'Until you choose, it follows the country in Contact: the national standard for a business in the United States, none in any other country. Choose none to make no agreements.', 'zorderz' ) ],
				],
			],
			'people' => [
				'label'  => __( 'People', 'zorderz' ),
				'fields' => [
					'people.staff_email_pattern' => [ __( 'Staff email pattern', 'zorderz' ), 'text', __( 'e.g. {first}@example.com. Used to suggest an address, never to assume one.', 'zorderz' ) ],
				],
			],
			'logo' => [
				'label'  => __( 'Logo artwork', 'zorderz' ),
				'intro'  => __( 'Two shapes, each drawn in two ink colors. Paste the URL of an uploaded PNG: Media → Add New, then copy the file URL. "Dark ink" means the artwork itself is dark, so it goes on light surfaces; "light ink" is the pale or white version for dark surfaces like the topbar. Most brands need both, because a dark wordmark disappears on a dark bar. Supplying only one of anything is fine: the app falls back in a declared order and lays out whatever it actually found rather than stretching it.', 'zorderz' ),
				'fields' => [
					'brand.logo.wide.dark'    => [ __( 'Wide 2:1, dark ink', 'zorderz' ), 'url', __( 'The main one. Your lockup (wordmark, or mark plus words) in its normal colors, for light surfaces: the login screen, document headers, email headers.', 'zorderz' ) ],
					'brand.logo.wide.light'   => [ __( 'Wide 2:1, light ink', 'zorderz' ), 'url', __( 'The same lockup in white or pale, for the topbar and other dark surfaces.', 'zorderz' ) ],
					'brand.logo.square.dark'  => [ __( 'Square 1:1, dark ink', 'zorderz' ), 'url', __( 'The mark alone, in its normal colors. Used for the home-screen icon, the favicon, avatars, and any tight square slot.', 'zorderz' ) ],
					'brand.logo.square.light' => [ __( 'Square 1:1, light ink', 'zorderz' ), 'url', __( 'The mark in white or pale, for square slots on dark surfaces.', 'zorderz' ) ],
					'brand.logo.favicon'      => [ __( 'Favicon', 'zorderz' ), 'url', __( 'Optional. Falls back to the square mark.', 'zorderz' ) ],
				],
			],
		];
	}

	/**
	 * The choices for a 'select' field: value => label, offered by the app that owns the setting on the
	 * zdz_business_profile_choices filter ( [ path => [ value => label ] ] ). No app, no choices: the field is
	 * shown as text.
	 */
	public static function choices( $path ) {
		$all = apply_filters( 'zdz_business_profile_choices', [] );
		$c   = is_array( $all ) && isset( $all[ $path ] ) && is_array( $all[ $path ] ) ? $all[ $path ] : [];
		return $c;
	}

	// ─────────────────────────────────────────────────── POST handling

	public static function handle_post() {
		if ( ! isset( $_POST['zdz_bp_action'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change the business profile.', 'zorderz' ) );
		}
		$action = sanitize_key( wp_unslash( $_POST['zdz_bp_action'] ) );
		check_admin_referer( 'zdz_bp_' . $action );

		switch ( $action ) {
			case 'save_profile':
				self::save_profile();
				break;
			case 'save_brand':
				self::save_brand();
				break;
			case 'apply_pack':
				self::apply_pack();
				break;
			case 'upload_pack':
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- read() checks each name, size, and content, and that PHP received the file
				list( $slug, $said ) = ZDZ_Identity_Pack_Upload::take( isset( $_FILES['pack_files'] ) && is_array( $_FILES['pack_files'] ) ? $_FILES['pack_files'] : [] );
				self::$uploaded = $slug;
				self::notice( implode( '<br>', array_map( 'esc_html', $said ) ), '' === $slug ? 'error' : 'success' );
				break;
			case 'remove_pack':
				$gone = ZDZ_Identity_Pack_Upload::remove( isset( $_POST['pack'] ) ? sanitize_key( wp_unslash( $_POST['pack'] ) ) : '' );
				self::notice( $gone ? __( 'The pack\'s files are gone from the site. What was applied from it stays.', 'zorderz' ) : __( 'The files could not be removed.', 'zorderz' ), $gone ? 'success' : 'error' );
				break;
			case 'revert_pack':
				$r = ZDZ_Identity_Pack::revert();
				self::notice( implode( '<br>', array_map( 'esc_html', $r['messages'] ) ), $r['ok'] ? 'success' : 'error' );
				break;
			case 'reset_profile':
				delete_option( ZDZ_Business_Profile::OPTION );
				self::notice( __( 'Business profile cleared. Every value is back to its default.', 'zorderz' ), 'success' );
				break;
		}
	}

	private static function save_profile() {
		$posted = isset( $_POST['zdz_bp'] ) && is_array( $_POST['zdz_bp'] ) ? wp_unslash( $_POST['zdz_bp'] ) : [];
		$values = [];
		$count  = 0;
		$kept   = []; // what could not be read: the stored value stays, and the person is told

		foreach ( self::fields() as $group ) {
			foreach ( $group['fields'] as $path => $def ) {
				$key = self::form_key( $path );
				if ( ! array_key_exists( $key, $posted ) ) {
					continue;
				}
				$raw = $posted[ $key ];
				$why = ZDZ_Business_Profile::refusal( $path, $raw );
				if ( '' !== $why ) {
					if ( trim( (string) $raw ) !== (string) self::stored_value( $path ) ) {
						$kept[] = $def[0] . ': ' . $why;
					}
					continue;
				}
				switch ( $def[1] ) {
					case 'email':
						$clean = '' === trim( (string) $raw ) ? '' : sanitize_email( (string) $raw );
						break;
					case 'url':
						$clean = '' === trim( (string) $raw ) ? '' : esc_url_raw( trim( (string) $raw ) );
						break;
					case 'select':
						// one of the choices an app offers for this path; anything else keeps the stored value
						$choices = self::choices( $path );
						$v       = sanitize_text_field( (string) $raw );
						if ( $choices && ! array_key_exists( $v, $choices ) ) {
							continue 2;
						}
						$clean = $v;
						break;
					case 'rows':
						$got = ZDZ_Business_Profile_Paper::read( $path, $raw );
						if ( '' !== $got['why'] ) {
							$kept[] = $def[0] . ': ' . $got['why'];
							continue 2;
						}
						$clean = $got['rows'];
						break;
					case 'list':
						// One per line, blanks dropped. A list replaces wholesale
						// rather than merging, so removing an entry actually removes it.
						$clean = array_values( array_filter( array_map(
							'sanitize_text_field',
							preg_split( '/\r\n|\r|\n/', (string) $raw )
						), fn( $v ) => '' !== trim( $v ) ) );
						break;
					default:
						$clean = sanitize_text_field( (string) $raw );
				}
				self::plant( $values, $path, $clean );
				if ( self::differs( $clean, self::stored_value( $path ) ) ) {
					$count++;
				}
			}
		}

		$zone = (string) ( $values['locale']['timezone'] ?? '' );
		$zone = '' === $zone ? '' : ZDZ_Business_Profile::known_timezone( $zone );
		if ( '' !== $zone ) {
			$values['locale']['timezone'] = $zone; // "europe/berlin" is kept as "Europe/Berlin"
		}
		$new_zone = '' !== $zone && $zone !== (string) self::stored_value( 'locale.timezone' );
		ZDZ_Business_Profile::set( $values, 'manual' );
		// The page sends every box, so the ones that say something new are counted, not all of them.
		/* translators: %d: number of fields saved. */
		$said = $count ? sprintf( _n( '%d field saved.', '%d fields saved.', $count, 'zorderz' ), $count ) : __( 'Nothing was changed.', 'zorderz' );
		self::notice( $said, $count ? 'success' : 'info' );
		if ( $kept ) {
			self::notice( esc_html__( 'Not changed, because it could not be read:', 'zorderz' ) . '<br>' . implode( '<br>', array_map( 'esc_html', $kept ) ), 'error' );
		}
		// One clock: a time zone typed here, or the box under it ticked, is WordPress's time zone too.
		if ( '' !== $zone && ( $new_zone || ! empty( $_POST['zdz_bp_site_timezone'] ) ) && ZDZ_Business_Profile::share_timezone( $zone ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() checked it
			/* translators: %s: a time zone, "Europe/Berlin". */
			self::notice( esc_html( sprintf( __( 'WordPress goes by %s now too (Settings → General), so every app has the same clock.', 'zorderz' ), $zone ) ), 'info' );
		}
		$country = trim( (string) ( $values['contact']['address']['country'] ?? '' ) );
		if ( '' !== $country && '' === ZDZ_Business_Profile::known_country( $country ) ) {
			/* translators: 1: a country as it was typed, 2: a two-letter country code. */
			self::notice( esc_html( sprintf( __( 'Zorderz does not know the country "%1$s" by that name, so money, dates, and units follow %2$s. Type the two-letter code of your country, such as DE, or set each one under Locale.', 'zorderz' ), $country, ZDZ_Business_Profile::country() ) ), 'warning' );
		}
	}

	private static function save_brand() {
		$posted   = isset( $_POST['zdz_brand'] ) && is_array( $_POST['zdz_brand'] ) ? wp_unslash( $_POST['zdz_brand'] ) : [];
		$defaults = ZDZ_Business_Profile::defaults()['brand'];
		$values   = [];
		$bad      = [];

		foreach ( [ 'ramp', 'categories' ] as $group ) {
			foreach ( array_keys( $defaults[ $group ] ) as $key ) {
				$form = $group . '_' . $key;
				if ( ! array_key_exists( $form, $posted ) ) {
					continue;
				}
				$hex = strtoupper( trim( (string) $posted[ $form ] ) );
				if ( '' === $hex ) {
					$hex = $defaults[ $group ][ $key ];   // blank means "back to default"
				}
				if ( ! preg_match( '/^#([A-Fa-f0-9]{3}){1,2}$/', $hex ) ) {
					$bad[] = $group . '.' . $key;
					continue;
				}
				$values['brand'][ $group ][ $key ] = $hex;
			}
		}

		if ( $bad ) {
			self::notice(
				sprintf(
					/* translators: %s: comma-separated list of field names. */
					__( 'Not saved. These are not valid hex colors: %s', 'zorderz' ),
					implode( ', ', $bad )
				),
				'error'
			);
			return;
		}
		// Brand-contrast guard: a swapped brand colour must not silently ship below
		// WCAG AA. We WARN (never rewrite a value somebody set, and never block the save).
		self::warn_low_contrast_brand( $values, $defaults );

		ZDZ_Business_Profile::set( $values, 'manual' );
		self::notice( __( 'Palette saved. Reload the app to see it.', 'zorderz' ), 'success' );
	}

	/**
	 * Emit an admin WARNING notice when the effective brand-500 fails WCAG AA
	 * against the app surface or against on-brand ink. Advisory only: it never
	 * blocks the save and never rewrites the chosen colour: it says so, and the business decides.
	 *
	 * @param array $values   The values about to be persisted (may hold brand.ramp.500).
	 * @param array $defaults The shipped brand defaults.
	 * @return void
	 */
	private static function warn_low_contrast_brand( array $values, array $defaults ) {
		$brand500 = $values['brand']['ramp']['500']
			?? (string) ZDZ_Business_Profile::get( 'brand.ramp.500', $defaults['ramp']['500'] );
		if ( ! preg_match( '/^#([A-Fa-f0-9]{3}){1,2}$/', (string) $brand500 ) ) {
			return;
		}

		// Defaults describe the LIGHT theme, where brand chrome is most
		// exposed: surface is white and on-brand ink is white. All filterable so an
		// install with a different surface/ink or threshold can retune the guard.
		$surface  = (string) apply_filters( 'zdz_brand_contrast_surface', '#FFFFFF' );
		$ink      = (string) apply_filters( 'zdz_brand_contrast_ink', '#FFFFFF' );
		$min_text = (float) apply_filters( 'zdz_brand_contrast_min', 4.5 );   // text
		$min_ui   = (float) apply_filters( 'zdz_brand_contrast_min_ui', 3.0 ); // large / UI

		$ink_ratio     = self::contrast_ratio( $ink, $brand500 );     // on-brand text over the fill
		$surface_ratio = self::contrast_ratio( $brand500, $surface ); // brand accent over the surface

		$problems = [];
		if ( $ink_ratio < $min_text ) {
			$problems[] = sprintf(
				/* translators: 1: measured ratio, 2: required ratio */
				__( 'on-brand text is %1$s:1 (needs %2$s:1 to stay readable)', 'zorderz' ),
				number_format( $ink_ratio, 2 ),
				number_format( $min_text, 1 )
			);
		}
		if ( $surface_ratio < $min_ui ) {
			$problems[] = sprintf(
				/* translators: 1: measured ratio, 2: required ratio */
				__( 'brand-on-surface is %1$s:1 (needs %2$s:1 for buttons, icons and borders)', 'zorderz' ),
				number_format( $surface_ratio, 2 ),
				number_format( $min_ui, 1 )
			);
		}
		if ( ! $problems ) {
			return;
		}

		self::notice(
			sprintf(
				/* translators: 1: brand hex code, 2: semicolon-separated list of contrast problems */
				__( 'Heads up: brand color %1$s may be hard to read (%2$s). It was saved as chosen; a darker or lighter shade would clear AA.', 'zorderz' ),
				'<code>' . esc_html( strtoupper( (string) $brand500 ) ) . '</code>',
				esc_html( implode( '; ', $problems ) )
			),
			'warning'
		);
	}

	/**
	 * WCAG contrast ratio between two hex colours — (Lighter + 0.05) / (Darker +
	 * 0.05), pure relative-luminance math, no dependency. Returns 0.0 when either
	 * colour cannot be parsed (so a malformed value trips the low-contrast warning
	 * rather than passing silently).
	 *
	 * @param string $hex_a
	 * @param string $hex_b
	 * @return float
	 */
	public static function contrast_ratio( $hex_a, $hex_b ) {
		$a = self::hex_to_rgb( $hex_a );
		$b = self::hex_to_rgb( $hex_b );
		if ( null === $a || null === $b ) {
			return 0.0;
		}
		$la = self::relative_luminance( $a );
		$lb = self::relative_luminance( $b );
		$hi = max( $la, $lb );
		$lo = min( $la, $lb );
		return ( $hi + 0.05 ) / ( $lo + 0.05 );
	}

	/**
	 * Parse a #RGB or #RRGGBB hex string into an [r, g, b] array (0–255), or null
	 * when it is not a valid hex colour.
	 *
	 * @param string $hex
	 * @return array|null
	 */
	private static function hex_to_rgb( $hex ) {
		$hex = ltrim( trim( (string) $hex ), '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( ! preg_match( '/^[0-9A-Fa-f]{6}$/', $hex ) ) {
			return null;
		}
		return [
			hexdec( substr( $hex, 0, 2 ) ),
			hexdec( substr( $hex, 2, 2 ) ),
			hexdec( substr( $hex, 4, 2 ) ),
		];
	}

	/**
	 * WCAG relative luminance of an [r, g, b] colour (sRGB channels, 0–255).
	 *
	 * @param array $rgb
	 * @return float
	 */
	private static function relative_luminance( array $rgb ) {
		$lin = [];
		foreach ( $rgb as $c ) {
			$c     = $c / 255;
			$lin[] = ( $c <= 0.03928 ) ? ( $c / 12.92 ) : pow( ( $c + 0.055 ) / 1.055, 2.4 );
		}
		return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
	}

	private static function apply_pack() {
		$slug    = isset( $_POST['pack'] ) ? sanitize_key( wp_unslash( $_POST['pack'] ) ) : '';
		$typed   = isset( $_POST['confirm'] ) ? trim( (string) wp_unslash( $_POST['confirm'] ) ) : '';
		$expect  = 'APPLY';

		if ( 0 !== strcasecmp( $typed, $expect ) ) {
			self::notice(
				sprintf(
					/* translators: %s: the word the user must type, e.g. APPLY. */
					__( 'Nothing was applied. Type %s in the confirmation box to proceed.', 'zorderz' ),
					'<code>' . esc_html( $expect ) . '</code>'
				),
				'warning'
			);
			self::$uploaded = $slug; // the same preview again, with the box to type in
			return;
		}
		$r = ZDZ_Identity_Pack::apply( $slug, true );
		self::notice(
			esc_html( $r['ok'] ? __( 'Pack applied.', 'zorderz' ) : __( 'Pack not applied.', 'zorderz' ) )
				. '<br>' . implode( '<br>', array_map( 'esc_html', $r['messages'] ) ),
			$r['ok'] ? 'success' : 'error'
		);
	}

	// ─────────────────────────────────────────────────── rendering

	public static function render_profile() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$applied = ZDZ_Identity_Pack::applied();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Business Profile', 'zorderz' ); ?></h1>
			<p style="max-width:46em">
				<?php esc_html_e( 'This is where Zorderz learns who it is working for: the name in a page title, the address in an email footer, the color of a button.', 'zorderz' ); ?>
			</p>
			<?php self::render_notices(); ?>
			<?php if ( $applied ) : ?>
				<div class="notice notice-info inline">
					<p>
						<?php
						printf(
							/* translators: 1: pack label, 2: date applied. */
							esc_html__( 'Identity Pack %1$s was applied on %2$s. Editing a field here overrides that value; the pack itself is untouched.', 'zorderz' ),
							'<strong>' . esc_html( $applied['label'] ) . '</strong>',
							esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( (string) $applied['applied_at'] ) ) )
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<form method="post" action="">
				<?php wp_nonce_field( 'zdz_bp_save_profile' ); ?>
				<input type="hidden" name="zdz_bp_action" value="save_profile">
				<?php foreach ( self::fields() as $group ) : ?>
					<h2><?php echo esc_html( $group['label'] ); ?></h2>
					<?php if ( ! empty( $group['intro'] ) ) : ?>
						<p class="description" style="max-width:46em"><?php echo esc_html( $group['intro'] ); ?></p>
					<?php endif; ?>
					<table class="form-table" role="presentation"><tbody>
					<?php foreach ( $group['fields'] as $path => $def ) : ?>
						<?php
						list( $label, $type, $help ) = $def;
						$stored   = self::stored_value( $path );
						$resolved = ZDZ_Business_Profile::get( $path, '' );
						$name     = 'zdz_bp[' . self::form_key( $path ) . ']';
						?>
						<tr>
							<th scope="row"><label for="<?php echo esc_attr( self::form_key( $path ) ); ?>"><?php echo esc_html( $label ); ?></label></th>
							<td>
								<?php if ( 'select' === $type && self::choices( $path ) ) : ?>
									<select id="<?php echo esc_attr( self::form_key( $path ) ); ?>" name="<?php echo esc_attr( $name ); ?>">
										<?php $current = is_array( $stored ) ? '' : (string) ( '' === (string) $stored && ! array_key_exists( '', self::choices( $path ) ) ? $resolved : $stored ); ?>
										<?php foreach ( self::choices( $path ) as $value => $choice_label ) : ?>
											<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( $current, (string) $value ); ?>><?php echo esc_html( (string) $choice_label ); ?></option>
										<?php endforeach; ?>
									</select>
								<?php elseif ( 'rows' === $type ) : ?>
									<?php ZDZ_Business_Profile_Paper::render_rows( $path, $name, $stored, self::form_key( $path ) ); ?>
								<?php elseif ( 'list' === $type ) : ?>
									<textarea id="<?php echo esc_attr( self::form_key( $path ) ); ?>" name="<?php echo esc_attr( $name ); ?>" rows="3" class="large-text code"><?php echo esc_textarea( implode( "\n", (array) $stored ) ); ?></textarea>
								<?php else : ?>
									<input type="text" id="<?php echo esc_attr( self::form_key( $path ) ); ?>" name="<?php echo esc_attr( $name ); ?>"
										value="<?php echo esc_attr( is_array( $stored ) ? '' : (string) $stored ); ?>" class="regular-text"
										<?php if ( '' === (string) ( is_array( $stored ) ? '' : $stored ) && ! is_array( $resolved ) && '' !== (string) $resolved ) : ?>
											placeholder="<?php echo esc_attr( (string) $resolved ); ?>"
										<?php endif; ?><?php if ( 'locale.timezone' === $path ) : ?> list="zdz-bp-zones"<?php endif; ?>>
								<?php endif; ?>
								<?php
								if ( 'locale.timezone' === $path ) {
									self::render_timezone_help();
								}
								?>
								<?php if ( $help ) : ?>
									<p class="description"><?php echo esc_html( $help ); ?></p>
								<?php endif; ?>
								<?php
								if ( str_starts_with( $path, 'brand.logo.' ) && is_string( $stored ) && '' !== $stored ) {
									self::render_logo_note( $path, $stored );
								}
								// Show the inherited value when the field is empty, so it is
								// obvious that blank means "inherit" and not "nothing".
								if ( ! is_array( $stored ) && '' === (string) $stored && ! is_array( $resolved ) && '' !== (string) $resolved ) :
									?>
									<p class="description" style="color:#646970">
										<?php
										printf(
											/* translators: %s: the value currently being inherited. */
											esc_html__( 'Currently inheriting: %s', 'zorderz' ),
											'<code>' . esc_html( (string) $resolved ) . '</code>'
										);
										?>
									</p>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody></table>
				<?php endforeach; ?>
				<?php self::render_logo_resolution(); ?>
				<?php submit_button( __( 'Save Business Profile', 'zorderz' ) ); ?>
			</form>

			<hr>
			<?php self::render_brand_form(); ?>

			<hr>
			<h2><?php esc_html_e( 'Start over', 'zorderz' ); ?></h2>
			<p class="description" style="max-width:46em">
				<?php esc_html_e( 'Clears every stored value and returns to the defaults. It does not touch roles, users, or app data.', 'zorderz' ); ?>
			</p>
			<form method="post" action="">
				<?php wp_nonce_field( 'zdz_bp_reset_profile' ); ?>
				<input type="hidden" name="zdz_bp_action" value="reset_profile">
				<p><label><input type="checkbox" required> <?php esc_html_e( 'Yes, clear every name, address, sender, logo, and color on this page. This cannot be undone.', 'zorderz' ); ?></label></p>
				<?php submit_button( __( 'Clear the profile', 'zorderz' ), 'delete', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}

	/** The time zones to choose from as the person types, and a word when WordPress goes by another one. */
	private static function render_timezone_help() {
		echo '<datalist id="zdz-bp-zones">';
		foreach ( timezone_identifiers_list() as $z ) {
			echo '<option value="' . esc_attr( $z ) . '"></option>';
		}
		echo '</datalist>';
		if ( ZDZ_Business_Profile::same_clock() ) {
			return;
		}
		printf(
			'<p style="max-width:46em;color:#996800">%1$s<br><label><input type="checkbox" name="zdz_bp_site_timezone" value="1"> %2$s</label></p>',
			esc_html( sprintf(
				/* translators: %s: a time zone, "Europe/Berlin" or "+00:00". */
				__( 'WordPress itself goes by %s (Settings → General), and most of the apps take today\'s date and the time from there.', 'zorderz' ),
				wp_timezone_string()
			) ),
			esc_html__( 'Use this time zone for WordPress too', 'zorderz' )
		);
	}

	/**
	 * A thumbnail and an honest note under a logo field.
	 *
	 * The note WARNS about an off-ratio image; it never rejects one. The business
	 * owns its artwork, and a 2.3:1 lockup is a design decision, not an error —
	 * it just gets letterboxed rather than stretched, and the person uploading it
	 * deserves to know that before they see it in the topbar.
	 *
	 * Nothing can be measured for an off-site URL, so nothing is claimed about it.
	 */
	private static function render_logo_note( $path, $url ) {
		printf(
			'<p style="margin:.5em 0"><img src="%s" alt="" style="max-height:44px;max-width:220px;object-fit:contain;background:%s;border:1px solid #dcdcde;padding:4px"></p>',
			esc_url( $url ),
			str_ends_with( $path, '.light' ) ? '#1d2327' : '#f0f0f1' // pale artwork is made for a dark surface; on a light one nobody sees it
		);

		$slot = str_contains( $path, '.wide.' ) ? 'wide' : ( str_contains( $path, '.square.' ) ? 'square' : '' );
		if ( '' === $slot ) {
			return;
		}
		$m = ZDZ_Business_Profile::measure_logo( $url );
		if ( null === $m ) {
			printf(
				'<p class="description" style="color:#646970">%s</p>',
				esc_html__( 'Hosted elsewhere, so its proportions cannot be checked from here.', 'zorderz' )
			);
			return;
		}
		$want = ZDZ_Business_Profile::LOGO_SHAPES[ $slot ];
		$off  = abs( $m['ratio'] - $want ) > ( 'wide' === $slot ? 0.25 : 0.08 );
		printf(
			'<p class="description" style="color:%s">%s</p>',
			$off ? '#996800' : '#646970',
			esc_html(
				$off
					? sprintf(
						/* translators: 1: width, 2: height, 3: actual ratio, 4: expected ratio. */
						__( '%1$d×%2$d: that is %3$s:1, not the %4$s:1 this slot expects. It will be fitted inside the space with room left over rather than stretched, which usually looks fine but may not be what you drew.', 'zorderz' ),
						$m['w'], $m['h'], number_format( $m['ratio'], 2 ), number_format( $want, 0 )
					)
					: sprintf(
						/* translators: 1: width, 2: height. */
						__( '%1$d×%2$d: the right proportions for this slot.', 'zorderz' ),
						$m['w'], $m['h']
					)
			)
		);
	}

	/**
	 * What the app will actually put where, given the artwork on hand.
	 *
	 * Worth showing plainly. The fallback chain is the part people get surprised
	 * by — "I uploaded a logo, why is my topbar showing a square?" — and a table
	 * answers that better than documentation does.
	 */
	private static function render_logo_resolution() {
		$slots = [
			[ 'wide', 'light', __( 'Login screen, document and email headers', 'zorderz' ) ],
			[ 'wide', 'dark', __( 'Topbar and other dark surfaces', 'zorderz' ) ],
			[ 'square', 'light', __( 'Home-screen icon, favicon, avatars', 'zorderz' ) ],
			[ 'square', 'dark', __( 'Square slots on dark surfaces', 'zorderz' ) ],
		];
		?>
		<h3><?php esc_html_e( 'What gets used where', 'zorderz' ); ?></h3>
		<table class="widefat striped" style="max-width:64em"><thead><tr>
			<th style="width:26%"><?php esc_html_e( 'Where it appears', 'zorderz' ); ?></th>
			<th style="width:18%"><?php esc_html_e( 'Wants', 'zorderz' ); ?></th>
			<th><?php esc_html_e( 'What the app will actually use', 'zorderz' ); ?></th>
		</tr></thead><tbody>
		<?php foreach ( $slots as $s ) : ?>
			<?php
			$r    = ZDZ_Business_Profile::logo( $s[0], $s[1] );
			$want = $s[0] . ', ' . ( 'dark' === $s[1] ? __( 'light ink', 'zorderz' ) : __( 'dark ink', 'zorderz' ) );
			$got  = $r['shape'] . ', ' . ( 'light' === $r['ink'] ? __( 'light ink', 'zorderz' ) : __( 'dark ink', 'zorderz' ) );
			?>
			<tr>
				<td><?php echo esc_html( $s[2] ); ?></td>
				<td><code><?php echo esc_html( $want ); ?></code></td>
				<td>
					<?php if ( '' === $r['url'] ) : ?>
						<em><?php esc_html_e( 'the business name, as text', 'zorderz' ); ?></em>
					<?php elseif ( $r['exact'] ) : ?>
						<span style="color:#00622e">✓ <?php esc_html_e( 'exactly what it wants', 'zorderz' ); ?></span>
					<?php else : ?>
						<span style="color:#996800">
							<?php
							printf(
								/* translators: %s: the artwork actually used, e.g. "square, dark ink". */
								esc_html__( 'falling back to %s', 'zorderz' ),
								'<code>' . esc_html( $got ) . '</code>'
							);
							?>
						</span>
					<?php endif; ?>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody></table>
		<p class="description" style="max-width:46em">
			<?php esc_html_e( 'Fallback order: the exact slot, then the same shape in the other ink, then the other shape in the right ink, then whatever exists, then the business name as text. A square standing in for a wide slot is laid out as a square and centered, never stretched to fill it. The home-screen icon is the one exception: it takes a square or nothing, because a wordmark squashed into a launcher tile looks worse than the default icon.', 'zorderz' ); ?>
		</p>
		<?php
	}

	private static function render_brand_form() {
		$defaults = ZDZ_Business_Profile::defaults()['brand'];
		$groups   = [
			'ramp'       => [
				__( 'Brand ramp', 'zorderz' ),
				__( 'Eleven steps from lightest to darkest. Every themed color in the app is derived from these, in all four display modes, so replacing them re-skins the whole interface without touching CSS. 500 is the main brand color and 600 is its hover and chrome shade. Keep white text readable on 500 and 600 (at least 4.5:1) and keep 400 readable on the dark background; the shipped indigo does both.', 'zorderz' ),
			],
			'categories' => [
				__( 'App categories', 'zorderz' ),
				__( 'One color per app category, for custom styles and add-ons (the --cat-* CSS variables). Each starts as the color of the dashboard group that category sits in. The dashboard groups themselves use a fixed color-blind-safe set and are not changed here.', 'zorderz' ),
			],
		];
		?>
		<h2><?php esc_html_e( 'Appearance', 'zorderz' ); ?></h2>
		<p class="description" style="max-width:46em">
			<?php esc_html_e( 'Leave a swatch blank to return it to the shipped default. Only colors you actually change are emitted, so an untouched palette costs nothing.', 'zorderz' ); ?>
		</p>
		<form method="post" action="">
			<?php wp_nonce_field( 'zdz_bp_save_brand' ); ?>
			<input type="hidden" name="zdz_bp_action" value="save_brand">
			<?php foreach ( $groups as $group => $meta ) : ?>
				<h3><?php echo esc_html( $meta[0] ); ?></h3>
				<p class="description" style="max-width:46em"><?php echo esc_html( $meta[1] ); ?></p>
				<p>
				<?php foreach ( $defaults[ $group ] as $key => $default_hex ) : ?>
					<?php
					$current = (string) ZDZ_Business_Profile::get( "brand.$group.$key", $default_hex );
					$changed = 0 !== strcasecmp( $current, $default_hex );
					?>
					<label style="display:inline-block;margin:0 1.25em 1em 0;text-align:center;font-size:11px">
						<input type="color" name="<?php echo esc_attr( 'zdz_brand[' . $group . '_' . $key . ']' ); ?>"
							value="<?php echo esc_attr( $current ); ?>"
							style="display:block;width:64px;height:34px;padding:0;border:1px solid #8c8f94;cursor:pointer">
						<span style="display:block;margin-top:4px"><?php echo esc_html( $key ); ?></span>
						<span style="display:block;color:<?php echo $changed ? '#996800' : '#646970'; ?>">
							<?php echo $changed ? esc_html__( 'changed', 'zorderz' ) : esc_html( $default_hex ); ?>
						</span>
					</label>
				<?php endforeach; ?>
				</p>
			<?php endforeach; ?>
			<?php submit_button( __( 'Save palette', 'zorderz' ) ); ?>
		</form>
		<?php
	}

	public static function render_pack() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$packs   = ZDZ_Identity_Pack::discover();
		$applied = ZDZ_Identity_Pack::applied();
		$preview = '' !== self::$uploaded ? self::$uploaded : ( isset( $_GET['preview'] ) ? sanitize_key( wp_unslash( $_GET['preview'] ) ) : '' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Identity Pack', 'zorderz' ); ?></h1>
			<p style="max-width:46em">
				<?php esc_html_e( 'An Identity Pack is a business as data (names, brand, contact details, role labels) in plain files you can read, review and version. Applying one gives this site that business\'s names, colors, and settings. Nothing is ever applied on its own; you preview the exact changes first.', 'zorderz' ); ?>
			</p>
			<?php if ( class_exists( 'ZDZ_Turned_Off' ) ) : ?>
				<p style="max-width:46em"><?php esc_html_e( 'What still waits for a switch or a value, with or without a pack, is listed here:', 'zorderz' ); ?>
					<a href="<?php echo esc_url( ZDZ_Turned_Off::url() ); ?>"><?php esc_html_e( 'Turned off as it ships', 'zorderz' ); ?></a></p>
			<?php endif; ?>
			<?php self::render_notices(); ?>

			<?php if ( $applied ) : ?>
				<div class="notice notice-info inline">
					<p>
						<?php
						printf(
							/* translators: 1: pack label, 2: timestamp. */
							esc_html__( 'Currently applied: %1$s (%2$s).', 'zorderz' ),
							'<strong>' . esc_html( $applied['label'] ) . '</strong>',
							esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( (string) $applied['applied_at'] ) ) )
						);
						?>
					</p>
					<form method="post" action="" style="margin-bottom:1em">
						<?php wp_nonce_field( 'zdz_bp_revert_pack' ); ?>
						<input type="hidden" name="zdz_bp_action" value="revert_pack">
						<?php submit_button( __( 'Take it back: everything as it was before', 'zorderz' ), 'secondary', 'submit', false ); ?>
					</form>
				</div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Add a pack from your computer', 'zorderz' ); ?></h2>
			<form method="post" action="" enctype="multipart/form-data">
				<?php wp_nonce_field( 'zdz_bp_upload_pack' ); ?>
				<input type="hidden" name="zdz_bp_action" value="upload_pack">
				<p>
					<label for="zdz-pack-files"><?php esc_html_e( 'One .zip file, or the pack\'s .yml and .json files together:', 'zorderz' ); ?></label><br>
					<input type="file" id="zdz-pack-files" name="pack_files[]" multiple accept=".zip,.yml,.yaml,.json">
					<?php submit_button( __( 'Add and look at the changes', 'zorderz' ), 'secondary', 'submit', false ); ?>
				</p>
				<p class="description" style="max-width:46em"><?php esc_html_e( 'Adding a pack changes nothing yet. You see every change first, and nothing is applied until you type the word below it.', 'zorderz' ); ?></p>
			</form>

			<h2><?php esc_html_e( 'Available packs', 'zorderz' ); ?></h2>
			<?php if ( ! $packs ) : ?>
				<p><?php esc_html_e( 'No packs found. Add one above, or put one in either of these folders on the server and reload:', 'zorderz' ); ?></p>
				<ul class="ul-disc">
					<?php foreach ( ZDZ_Identity_Pack::search_paths() as $path ) : ?>
						<li><code><?php echo esc_html( $path . '/<your-business>/' ); ?></code></li>
					<?php endforeach; ?>
				</ul>
				<p class="description">
					<?php esc_html_e( 'A pack is a folder of .yml or .json files. The preview lists which of them this site reads; anything it cannot use is reported rather than ignored.', 'zorderz' ); ?>
				</p>
			<?php else : ?>
				<table class="widefat striped" style="max-width:60em">
					<thead><tr>
						<th><?php esc_html_e( 'Pack', 'zorderz' ); ?></th>
						<th><?php esc_html_e( 'Files', 'zorderz' ); ?></th>
						<th><?php esc_html_e( 'Readable now', 'zorderz' ); ?></th>
						<th></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $packs as $slug => $pack ) : ?>
						<tr>
							<td>
								<strong><?php echo esc_html( $pack['label'] ); ?></strong><br>
								<code><?php echo esc_html( $slug ); ?></code>
								<?php $added = ZDZ_Identity_Pack_Upload::added_at( (string) $slug ); ?>
								<?php if ( $added ) : ?>
									<br><span class="description">
									<?php
									/* translators: %s: date and time */
									echo esc_html( sprintf( __( 'Added here on %s', 'zorderz' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $added ) ) );
									?>
									</span>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( implode( ', ', $pack['files'] ) ); ?></td>
							<td>
								<?php echo $pack['supported'] ? esc_html( implode( ', ', $pack['supported'] ) ) : '<em>' . esc_html__( 'nothing this version can read', 'zorderz' ) . '</em>'; ?>
							</td>
							<td>
								<a class="button" href="<?php echo esc_url( add_query_arg( [ 'page' => self::PACK, 'preview' => $slug ], admin_url( 'admin.php' ) ) ); ?>">
									<?php esc_html_e( 'Preview changes', 'zorderz' ); ?>
								</a>
								<?php if ( ZDZ_Identity_Pack_Upload::came_from_page( (string) $slug ) ) : ?>
									<form method="post" action="" style="display:inline-block;margin-top:6px">
										<?php wp_nonce_field( 'zdz_bp_remove_pack' ); ?>
										<input type="hidden" name="zdz_bp_action" value="remove_pack">
										<input type="hidden" name="pack" value="<?php echo esc_attr( $slug ); ?>">
										<button class="button button-link-delete"><?php esc_html_e( 'Remove its files', 'zorderz' ); ?></button>
									</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php if ( $preview && isset( $packs[ $preview ] ) ) : ?>
				<?php self::render_preview( $preview ); ?>
			<?php elseif ( $preview ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'That pack no longer exists.', 'zorderz' ); ?></p></div>
			<?php endif; ?>

			<?php self::render_log(); ?>
		</div>
		<?php
	}

	private static function render_preview( $slug ) {
		$p = ZDZ_Identity_Pack::preview( $slug );
		?>
		<hr>
		<h2>
			<?php
			printf(
				/* translators: %s: pack label. */
				esc_html__( 'What applying %s would change', 'zorderz' ),
				esc_html( $p['label'] )
			);
			?>
		</h2>

		<?php foreach ( $p['errors'] as $err ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $err ); ?></p></div>
		<?php endforeach; ?>

		<?php if ( ! $p['changes'] && $p['errors'] ) : ?>
			<p><?php esc_html_e( 'Nothing of this pack can be applied as it is.', 'zorderz' ); ?></p>
		<?php elseif ( ! $p['changes'] ) : ?>
			<p><?php esc_html_e( 'Nothing would change: every value in this pack already matches what is stored.', 'zorderz' ); ?></p>
		<?php else : ?>
			<p class="description">
				<?php
				printf(
					/* translators: %d: number of changes. */
					esc_html( _n( '%d value would change.', '%d values would change.', count( $p['changes'] ), 'zorderz' ) ),
					count( $p['changes'] )
				);
				?>
			</p>
			<table class="widefat striped" style="max-width:80em">
				<thead><tr>
					<th style="width:8%"><?php esc_html_e( 'File', 'zorderz' ); ?></th>
					<th style="width:26%"><?php esc_html_e( 'Setting', 'zorderz' ); ?></th>
					<th style="width:33%"><?php esc_html_e( 'Now', 'zorderz' ); ?></th>
					<th style="width:33%"><?php esc_html_e( 'Would become', 'zorderz' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $p['changes'] as $c ) : ?>
					<tr>
						<td><?php echo esc_html( $c['file'] ); ?></td>
						<td><code><?php echo esc_html( $c['path'] ); ?></code></td>
						<td><?php echo '' === $c['from'] ? '<em style="color:#646970">' . esc_html__( '(empty)', 'zorderz' ) . '</em>' : esc_html( $c['from'] ); ?></td>
						<td><?php echo '' === $c['to'] ? '<em style="color:#646970">' . esc_html__( '(empty)', 'zorderz' ) . '</em>' : '<strong>' . esc_html( $c['to'] ) . '</strong>'; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<?php if ( ! empty( $p['unsupported'] ) ) : ?>
			<h3><?php esc_html_e( 'In the pack, but not readable by this version', 'zorderz' ); ?></h3>
			<p><?php echo esc_html( implode( ', ', $p['unsupported'] ) ); ?></p>
			<p class="description" style="max-width:46em">
				<?php esc_html_e( 'These files stay exactly as they are: nothing on this site reads them yet.', 'zorderz' ); ?>
			</p>
		<?php endif; ?>

		<?php if ( ! empty( $p['refused'] ) ) : ?>
			<h3><?php esc_html_e( 'Refused: these values will not be applied', 'zorderz' ); ?></h3>
			<table class="widefat striped" style="max-width:80em">
				<thead><tr>
					<th style="width:8%"><?php esc_html_e( 'File', 'zorderz' ); ?></th>
					<th style="width:30%"><?php esc_html_e( 'Setting', 'zorderz' ); ?></th>
					<th><?php esc_html_e( 'Why', 'zorderz' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $p['refused'] as $r ) : ?>
					<tr>
						<td><?php echo esc_html( $r['file'] ); ?></td>
						<td><code><?php echo esc_html( $r['path'] ); ?></code></td>
						<td><?php echo esc_html( $r['why'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<?php if ( ! empty( $p['notes'] ) ) : ?>
			<h3><?php esc_html_e( 'Worth knowing before you apply', 'zorderz' ); ?></h3>
			<ul class="ul-disc">
				<?php foreach ( $p['notes'] as $n ) : ?>
					<li><?php echo esc_html( $n ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>

		<?php if ( ! empty( $p['unconsumed'] ) ) : ?>
			<h3><?php esc_html_e( 'Carried in the pack, but not used yet', 'zorderz' ); ?></h3>
			<p><code><?php echo esc_html( implode( ' · ', $p['unconsumed'] ) ); ?></code></p>
			<p class="description" style="max-width:46em">
				<?php esc_html_e( 'Values this pack declares that no part of this version reads. Listed so it is never a surprise which parts of a pack took effect.', 'zorderz' ); ?>
			</p>
		<?php endif; ?>

		<?php if ( $p['changes'] && empty( $p['blocked'] ) ) : ?>
			<h3><?php esc_html_e( 'Apply it', 'zorderz' ); ?></h3>
			<div style="background:#fff;border-left:4px solid #dba617;padding:12px 16px;max-width:46em">
				<p style="margin-top:0">
					<?php esc_html_e( 'Everything this pack would write is recorded first, so Revert puts it back exactly. Roles themselves are not created, renamed or removed: a pack may relabel a role and set which apps it opens with, nothing more. Rules a pack brings for other apps start in shadow; a person turns them live.', 'zorderz' ); ?>
				</p>
				<form method="post" action="">
					<?php wp_nonce_field( 'zdz_bp_apply_pack' ); ?>
					<input type="hidden" name="zdz_bp_action" value="apply_pack">
					<input type="hidden" name="pack" value="<?php echo esc_attr( $p['pack'] ); ?>">
					<p>
						<label for="zdz-bp-confirm">
							<?php
							printf(
								/* translators: %s: the confirmation word, APPLY. */
								esc_html__( 'Type %s to confirm:', 'zorderz' ),
								'<code>APPLY</code>'
							);
							?>
						</label><br>
						<input type="text" id="zdz-bp-confirm" name="confirm" value="" class="regular-text" autocomplete="off" spellcheck="false">
					</p>
					<?php submit_button( __( 'Apply this Identity Pack', 'zorderz' ), 'primary', 'submit', false ); ?>
				</form>
			</div>
		<?php endif; ?>
		<?php
	}

	private static function render_log() {
		$log = (array) get_option( ZDZ_Identity_Pack::LOG_OPTION, [] );
		if ( ! $log ) {
			return;
		}
		?>
		<hr>
		<h2><?php esc_html_e( 'History', 'zorderz' ); ?></h2>
		<table class="widefat striped" style="max-width:80em">
			<thead><tr>
				<th style="width:18%"><?php esc_html_e( 'When', 'zorderz' ); ?></th>
				<th style="width:14%"><?php esc_html_e( 'Pack', 'zorderz' ); ?></th>
				<th style="width:14%"><?php esc_html_e( 'By', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'What happened', 'zorderz' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( array_reverse( $log ) as $row ) : ?>
				<?php $user = get_userdata( (int) ( $row['by'] ?? 0 ) ); ?>
				<tr>
					<td><?php echo esc_html( empty( $row['at'] ) ? '' : wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( (string) $row['at'] ) ) ); ?></td>
					<td><?php echo '(revert)' === ( $row['pack'] ?? '' ) ? esc_html__( 'Taken back', 'zorderz' ) : '<code>' . esc_html( (string) ( $row['pack'] ?? '' ) ) . '</code>'; ?></td>
					<td><?php echo esc_html( $user ? $user->display_name : __( 'unknown', 'zorderz' ) ); ?></td>
					<td><?php echo implode( '<br>', array_map( 'esc_html', array_map( 'strval', (array) ( $row['messages'] ?? [] ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- each line escaped ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	// ─────────────────────────────────────────────────── plumbing

	/** The stored (not resolved) value at a path, so the form shows what was typed. */
	private static function stored_value( $path ) {
		$node = get_option( ZDZ_Business_Profile::OPTION, [] );
		foreach ( explode( '.', $path ) as $seg ) {
			if ( ! is_array( $node ) || ! array_key_exists( $seg, $node ) ) {
				return '';
			}
			$node = $node[ $seg ];
		}
		return $node;
	}

	/** Is what was sent something else than what is stored? A number and its digits, or an empty box and no value, are the same. */
	private static function differs( $sent, $stored ): bool {
		if ( is_array( $sent ) || is_array( $stored ) ) {
			return (array) ( '' === $sent ? array() : $sent ) != (array) ( '' === $stored ? array() : $stored ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- "8.5" and 8.5 are one rate
		}
		return (string) $sent !== (string) $stored;
	}

	/** A dot path as a form-safe key, and back. */
	private static function form_key( $path ) {
		return str_replace( '.', '__', $path );
	}

	private static function plant( array &$a, $path, $value ) {
		$node = &$a;
		foreach ( explode( '.', $path ) as $seg ) {
			if ( ! isset( $node[ $seg ] ) || ! is_array( $node[ $seg ] ) ) {
				$node[ $seg ] = [];
			}
			$node = &$node[ $seg ];
		}
		$node = $value;
	}

	private static function notice( $html, $type = 'info' ) {
		self::$notices[] = [ $html, $type ];
	}

	private static function render_notices() {
		foreach ( self::$notices as $n ) {
			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				esc_attr( $n[1] ),
				wp_kses( $n[0], [ 'code' => [], 'strong' => [], 'em' => [], 'br' => [] ] )
			);
		}
		self::$notices = [];
	}
}

ZDZ_Business_Profile_Admin::init();
