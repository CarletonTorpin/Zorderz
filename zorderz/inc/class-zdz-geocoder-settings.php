<?php
/**
 * "Addresses on the map" on Zorderz → Settings: who finds the point of a street address, and the list of places a photo is
 * named from.
 *
 * Off as Zorderz comes: no address leaves the site. An administrator may choose the United States Census Bureau's public
 * service, or name a service of their own; the page says what is sent where. An Identity Pack cannot choose for them. The
 * choice is given to ZDZ_Geocoder through its own filters, at priority 5, so code on the same filters has the last word. A
 * staging copy looks nothing up, whatever the live site chose; "Try one address" asks everywhere, because a person asked.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Geocoder_Settings {

	/** { service: off | census | own, address: the own service's address with {query} in it }. */
	const OPT = 'zdz_geocoder_choice';

	/** Where the own service's key lies, sealed: Zorderz → Credentials, "Your address service". */
	const KEY_ROW = 'zdz_core_geocoder_api_key';
	const KEY_REF = 'secret://geocoder';

	/** The Census Bureau's address search: free, without a key, addresses in the United States only. */
	const CENSUS = 'https://geocoding.geo.census.gov/geocoder/locations/onelineaddress?address={query}&benchmark=Public_AR_Current&format=json';

	const ACTIONS = array( 'zdz_geocoder_save' => 'save', 'zdz_geocoder_try' => 'try_one', 'zdz_places_upload' => 'upload', 'zdz_places_remove' => 'remove' );

	/** @var bool "Try one address" is running: a staging copy asks too. */
	private static $trying = false;

	public static function boot(): void {
		add_filter( 'zdz_media_networked_geocode_enabled', static function ( $on ) { return $on || self::looks_up(); }, 5 );
		add_filter( 'zdz_media_geocode_endpoint', static function ( $url ) { return self::looks_up() ? self::endpoint() : $url; }, 5 );
		add_filter( 'zdz_media_geocode_secret_ref', static function ( $ref ) { return self::looks_up() && 'own' === self::choice()['service'] ? self::KEY_REF : $ref; }, 5 );
		add_filter( 'zdz_media_geocode_provider_label', static function ( $label ) { return self::looks_up() ? self::label() : $label; }, 5 );
		add_filter( 'zdz_connection_secret', array( __CLASS__, 'secret' ), 5, 2 );
		add_filter( 'zdz_core_credentials_services', array( __CLASS__, 'credentials_service' ) );
		add_action( 'zdz_core_settings_after', array( __CLASS__, 'render' ), 20 );
		foreach ( array_keys( self::ACTIONS ) as $action ) {
			add_action( 'admin_post_' . $action, array( __CLASS__, 'handle' ) );
		}
	}

	/* ------------------------------------------------------------- the choice */

	/** @return array{service:string,address:string} What was chosen; off when nothing was, or when it no longer reads right. */
	public static function choice(): array {
		$v   = get_option( self::OPT, null );
		$out = array( 'service' => 'off', 'address' => is_array( $v ) && is_string( $v['address'] ?? null ) ? $v['address'] : '' );
		$s   = is_array( $v ) ? ( $v['service'] ?? '' ) : '';
		if ( 'census' === $s || ( 'own' === $s && '' === self::address_error( $out['address'], false ) ) ) {
			$out['service'] = $s;
		}
		return $out;
	}

	/** Is a service chosen, and may this site ask it now? */
	private static function looks_up(): bool {
		return 'off' !== self::choice()['service'] && ( self::$trying || ! class_exists( 'ZDZ_Staging_Guard' ) || ! ZDZ_Staging_Guard::is_active() );
	}

	private static function endpoint(): string {
		$c = self::choice();
		return 'census' === $c['service'] ? self::CENSUS : $c['address'];
	}

	/** Which service a point came from, as the cache keeps it. */
	private static function label(): string {
		$c = self::choice();
		return 'census' === $c['service'] ? 'us-census' : (string) wp_parse_url( $c['address'], PHP_URL_HOST );
	}

	/** Filter zdz_connection_secret: the own service's key. */
	public static function secret( $value, $ref = '' ) {
		return self::KEY_REF === $ref && class_exists( 'ZDZ_Core_Settings' ) ? ZDZ_Core_Settings::get_credential( 'geocoder_api_key' ) : $value;
	}

	/**
	 * Why an address cannot be the business's own service, in words; '' when it can.
	 *
	 * @param bool $look Also ask where its name leads: only when it is typed, never on every reading.
	 */
	public static function address_error( string $url, bool $look = true ): string {
		$u = wp_parse_url( str_replace( array( '{query}', '{secret}' ), 'x', $url ) );
		if ( '' === $url || strlen( $url ) > 500 || preg_match( '/[\s"\'<>`\\\\]/', $url ) || ! is_array( $u ) || 'https' !== ( $u['scheme'] ?? '' ) || '' === (string) ( $u['host'] ?? '' ) || isset( $u['user'] ) || isset( $u['pass'] ) ) {
			return __( 'Write the whole address of the service, beginning with https://.', 'zorderz' );
		}
		$host = substr( $url, 8, strcspn( $url, '/?#', 8 ) );
		if ( false !== strpos( $host, '{' ) || false === strpos( $url, '{query}' ) ) {
			return __( 'Write {query} in the address where the street address goes.', 'zorderz' );
		}
		if ( preg_match( '/\{(?!query\}|secret\})/', $url ) ) {
			return __( 'Only {query} and {secret} can stand in the address.', 'zorderz' );
		}
		if ( $look && class_exists( 'ZDZ_Outbound' ) && ZDZ_Outbound::private_host( $url ) ) {
			return __( 'That address leads into a private network, which this site does not call.', 'zorderz' );
		}
		return '';
	}

	/** The key of the business's own service, on Zorderz → Credentials (filter zdz_core_credentials_services). */
	public static function credentials_service( $services ) {
		$services = is_array( $services ) ? $services : array();
		if ( ! class_exists( 'ZDZ_Core_Crypto' ) || isset( $services['geocoder'] ) ) {
			return $services;
		}
		$services['geocoder'] = array(
			'kind'          => 'app',
			'label'         => __( 'Your address service', 'zorderz' ),
			'group'         => __( 'Maps', 'zorderz' ),
			'note'          => __( 'The key of the service that finds addresses on the map, when it is one of your own that needs a key. Which service is asked is chosen on Zorderz → Settings, Addresses on the map; the key goes where {secret} stands in its address.', 'zorderz' ),
			'fields'        => array( 'api_key' => array( __( 'Key', 'zorderz' ), true ) ),
			'required'      => array( 'api_key' ),
			'canonical'     => array( 'api_key' => self::KEY_ROW ),
			'create_copies' => false,
			'copies'        => array( 'api_key' => array( self::KEY_ROW => array( ZDZ_Core_Crypto::FIXED, __( 'finding addresses', 'zorderz' ) ) ) ),
		);
		return $services;
	}

	/* ------------------------------------------------------------- the page */

	private static function url(): string {
		return admin_url( 'admin.php?page=zdz-core-settings' ) . '#zdz-addresses';
	}

	/** What the last press did, for the person who pressed: an address stands in it, so it is never in the page's own. */
	private static function say( string $words, bool $ok ): void {
		set_transient( 'zdz_geocoder_said_' . get_current_user_id(), array( $words, $ok ), 2 * MINUTE_IN_SECONDS );
	}

	/** Every form of this section comes here: an administrator, the form's own mark, then its one step. */
	public static function handle(): void {
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only names which form it is; its nonce is checked next
		if ( ! current_user_can( 'manage_options' ) || ! isset( self::ACTIONS[ $action ] ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), 403 );
		}
		check_admin_referer( $action );
		list( $said, $ok ) = call_user_func( array( __CLASS__, self::ACTIONS[ $action ] ), wp_unslash( $_POST ) );
		self::say( $said, $ok );
		wp_safe_redirect( self::url() );
		exit;
	}

	/** @return array{0:string,1:bool} */
	public static function save( array $post ): array {
		$service = is_string( $post['service'] ?? null ) && in_array( $post['service'], array( 'off', 'census', 'own' ), true ) ? $post['service'] : '';
		$address = is_string( $post['address'] ?? null ) ? trim( $post['address'] ) : '';
		if ( '' === $service ) {
			return array( __( 'Choose one of the three first.', 'zorderz' ), false );
		}
		$why = 'own' === $service ? self::address_error( $address ) : '';
		if ( '' !== $why ) {
			return array( $why . ' ' . __( 'Nothing was changed.', 'zorderz' ), false );
		}
		$was = self::choice();
		if ( 'own' !== $service && '' !== $address && '' !== self::address_error( $address, false ) ) {
			$address = $was['address'];   // a half-written address of a service that is not used does no harm, and is not kept
		}
		update_option( self::OPT, array( 'service' => $service, 'address' => $address ) );
		if ( $service !== $was['service'] || ( 'own' === $service && $address !== $was['address'] ) ) {
			ZDZ_Geocoder::forget_failures();
			if ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
				ZDZ_Admin_Dashboard::log_action( get_current_user_id(), 'geocoder_changed', 'Addresses on the map: ' . ( 'own' === $service ? (string) wp_parse_url( $address, PHP_URL_HOST ) : $service ), 'zorderz' );
			}
		}
		return array( 'off' === $service ? __( 'Saved. No address leaves this site.', 'zorderz' ) : __( 'Saved. Try one address below to see that it answers.', 'zorderz' ), true );
	}

	/** @return array{0:string,1:bool} */
	public static function try_one( array $post ): array {
		$address = is_string( $post['try'] ?? null ) ? sanitize_text_field( mb_substr( $post['try'], 0, 250 ) ) : '';
		if ( '' === $address ) {
			return array( __( 'Write a street address with its town first.', 'zorderz' ), false );
		}
		self::$trying = true;
		try {
			if ( ! ZDZ_Geocoder::can_resolve() ) {
				return array( __( 'Choose a service and save it first.', 'zorderz' ), false );
			}
			$from = microtime( true );
			$p    = ZDZ_Geocoder::resolve( $address, true );
			$took = microtime( true ) - $from;
		} finally {
			self::$trying = false;
		}
		if ( ! $p ) {
			return array( $took >= ZDZ_Geocoder::HTTP_TIMEOUT - 1
				? __( 'The service did not answer in time. Try again in a minute.', 'zorderz' )
				: __( 'The service found no such address, or its answer could not be read. Check the address, and try another one you know.', 'zorderz' ), false );
		}
		/* translators: 1: the address the service matched, 2: latitude, 3: longitude */
		return array( sprintf( __( 'Found: %1$s, at %2$s, %3$s.', 'zorderz' ), '' !== $p['matched'] ? $p['matched'] : $address, number_format( $p['lat'], 5, '.', '' ), number_format( $p['lng'], 5, '.', '' ) ), true );
	}

	/** @return array{0:string,1:bool} */
	public static function upload( array $post ): array {
		$r = ZDZ_Place_Names::take( isset( $_FILES['places'] ) && is_array( $_FILES['places'] ) ? $_FILES['places'] : array() ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- handle() checked the nonce; take() checks that PHP received the file and reads it line by line
		return array( $r['said'], $r['ok'] );
	}

	/** @return array{0:string,1:bool} */
	public static function remove( array $post ): array {
		ZDZ_Place_Names::remove();
		return array( __( 'Your list is gone. The short sample that comes with Zorderz is used again.', 'zorderz' ), true );
	}

	private static function form( string $action, bool $file = false ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( $file ? ' enctype="multipart/form-data"' : '' ) . '><input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
	}

	public static function render(): void {
		$c    = self::choice();
		$said = get_transient( 'zdz_geocoder_said_' . get_current_user_id() );
		delete_transient( 'zdz_geocoder_said_' . get_current_user_id() );
		$s    = ZDZ_Geocoder::stats();
		$list = ZDZ_Place_Names::kept();
		$new  = __( 'Each new street address in your jobs, estimates, and customer cards (street, town, region, and postal code; never a name, a phone number, or an email) is sent once to:', 'zorderz' );
		$rows = array(
			'off'    => array( __( 'Off', 'zorderz' ), __( 'No address leaves this site.', 'zorderz' ) ),
			'census' => array( __( 'United States Census Bureau (free, no key, addresses in the United States only)', 'zorderz' ), $new . ' geocoding.geo.census.gov. ' . __( 'That is a public service of the United States government.', 'zorderz' ) ),
			'own'    => array( __( 'A service of your own', 'zorderz' ), $new . ' ' . ( 'own' === $c['service'] ? (string) wp_parse_url( $c['address'], PHP_URL_HOST ) : __( 'the server you name here', 'zorderz' ) ) . '.' ),
		);
		?>
		<h2 id="zdz-addresses" style="margin-top:34px"><?php esc_html_e( 'Addresses on the map', 'zorderz' ); ?></h2>
		<?php if ( is_array( $said ) ) : ?>
			<div class="notice inline <?php echo $said[1] ? 'notice-success' : 'notice-error'; ?>" role="status"><p><?php echo esc_html( (string) $said[0] ); ?></p></div>
		<?php endif; ?>
		<p style="max-width:900px"><?php esc_html_e( 'When Zorderz knows where a street address is, photos find the job they were taken at, Projects stand on the map, and a map link opens at the house. The answers are kept on this site, so an address is asked about once.', 'zorderz' ); ?></p>
		<?php self::form( 'zdz_geocoder_save' ); ?>
			<?php foreach ( $rows as $k => $r ) : ?>
				<p style="max-width:900px"><label><input type="radio" name="service" value="<?php echo esc_attr( $k ); ?>" <?php checked( $k, $c['service'] ); ?>> <strong><?php echo esc_html( $r[0] ); ?></strong></label><br>
				<span class="description" style="display:block;margin-left:24px"><?php echo esc_html( $r[1] ); ?></span></p>
			<?php endforeach; ?>
			<p style="max-width:900px;margin-left:24px">
				<label for="zdz-geocoder-address"><?php esc_html_e( 'Address of your service', 'zorderz' ); ?></label><br>
				<input type="url" id="zdz-geocoder-address" name="address" class="large-text code" value="<?php echo esc_attr( $c['address'] ); ?>" placeholder="https://geo.example.com/search?q={query}&amp;format=json" autocomplete="off">
				<span class="description"><?php
					esc_html_e( 'Write {query} where the street address goes. If the service needs a key, write {secret} where the key goes, and enter the key on Zorderz → Credentials, "Your address service". It has to answer in JSON as Nominatim, Photon, or the Census Bureau do.', 'zorderz' );
				?></span>
			</p>
			<p><button class="button button-primary"><?php esc_html_e( 'Save', 'zorderz' ); ?></button>
			<?php if ( $s['total'] > 0 ) : ?>
				<span class="description"><?php
					/* translators: 1: how many addresses have a point, 2: how many could not be found */
					echo esc_html( sprintf( __( 'Known so far: %1$s addresses. Not found: %2$s.', 'zorderz' ), number_format_i18n( $s['ok'] ), number_format_i18n( $s['retry'] + $s['unresolvable'] ) ) );
				?></span>
			<?php endif; ?></p>
		</form>
		<?php if ( 'off' !== $c['service'] ) : ?>
			<?php self::form( 'zdz_geocoder_try' ); ?>
				<p><label for="zdz-geocoder-try"><?php esc_html_e( 'Try one address', 'zorderz' ); ?></label><br>
				<input type="text" id="zdz-geocoder-try" name="try" class="regular-text" maxlength="250" autocomplete="off"> <button class="button"><?php esc_html_e( 'Try it', 'zorderz' ); ?></button></p>
			</form>
			<?php if ( class_exists( 'ZDZ_Staging_Guard' ) && ZDZ_Staging_Guard::is_active() ) : ?>
				<p class="description"><?php esc_html_e( 'This is a copy of the site, so it looks nothing up by itself. Trying one address still asks.', 'zorderz' ); ?></p>
			<?php endif; ?>
		<?php endif; ?>

		<h3><?php esc_html_e( 'Place names', 'zorderz' ); ?></h3>
		<p style="max-width:900px"><?php esc_html_e( 'The details of a photo name the neighborhood, the town, and the postal code where it was taken. They are looked up in a list on this server; nothing is sent. Zorderz comes with a short sample. Upload a list for your region: the postal code file of your country from geonames.org (free, with credit to GeoNames), as it is downloaded, or a list of your own with a name, a latitude, and a longitude on each line, and if you know them the kind (PPL for a town, PPLX for a neighborhood), region, country, postal code, and the town a neighborhood belongs to.', 'zorderz' ); ?></p>
		<p><?php
			echo esc_html( $list
				/* translators: 1: a number of places, 2: the name of the file, 3: a date */
				? sprintf( __( 'In use: %1$s places from %2$s, added %3$s.', 'zorderz' ), number_format_i18n( (int) ( $list['places'] ?? 0 ) ), (string) ( $list['from'] ?? '' ), mysql2date( (string) get_option( 'date_format', 'Y-m-d' ), (string) ( $list['at'] ?? '' ) ) )
				: __( 'In use: the sample.', 'zorderz' ) );
		?></p>
		<?php self::form( 'zdz_places_upload', true ); ?>
			<p><label for="zdz-places-file" class="screen-reader-text"><?php esc_html_e( 'File of places', 'zorderz' ); ?></label><input type="file" id="zdz-places-file" name="places" accept=".zip,.txt,.tsv,.csv">
			<button class="button"><?php esc_html_e( 'Upload the list', 'zorderz' ); ?></button></p>
		</form>
		<?php if ( $list ) : ?>
			<?php self::form( 'zdz_places_remove' ); ?>
				<p><button class="button-link"><?php esc_html_e( 'Take this list away', 'zorderz' ); ?></button></p>
			</form>
		<?php endif; ?>
		<?php
	}
}
