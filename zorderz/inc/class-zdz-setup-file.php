<?php
/**
 * ZDZ_Setup_File: what somebody set up for "Just me", as one file they can take along: out of a copy that they only tried, into
 * another one, or into their own site.
 *
 * In it: the business's name, phone, address, and email for customers, the logo, the prices, the ways to pay, the tax, when an
 * invoice is due, the clock, the owner's first name, and the home screen. Not in it: customers, estimates, jobs, photos, and
 * anything that opens a door (keys, passwords, who may sign in).
 *
 * It is a setup file like the ones a setup page writes (format 1), so Tools → Zorderz Data reads it too. Here it comes in on the
 * front, and everything in it goes through the same doors as if somebody typed it: ZDZ_Setup looks each value over, and what does
 * not pass is left out and named. What the file does not say stays as it is.
 *
 *   GET  setup/file            the file
 *   POST setup/file            { file, dry }: what is in it (dry), or take it in
 *   GET  setup/so-far          what this business has built up here (filter zdz_business_so_far)
 *
 * The screen is assets/js/zdz-mine.js.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Setup_File {

	const MADE   = 'Zorderz, Just me';
	const MOST   = 400;        // prices taken from a file
	const LOGO   = 1600000;    // bytes of a logo
	const DUE    = 'zest_invoice_due_days';
	const HOURS  = 'zhr_by_job';
	const FIELDS = array(
		'name'     => 'identity.trading_name',
		'phone'    => 'contact.phone',
		'email'    => 'contact.email',
		'street'   => 'contact.address.street',
		'locality' => 'contact.address.locality',
		'region'   => 'contact.address.region',
		'postal'   => 'contact.address.postal',
		'country'  => 'contact.address.country',
	);

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes(): void {
		$may = static function () { return ZDZ_Setup::may( (int) get_current_user_id() ); };
		register_rest_route( ZDZ_REST_NS, '/setup/file', array(
			array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_make' ), 'permission_callback' => $may ),
			array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_read' ), 'permission_callback' => $may ),
		) );
		register_rest_route( ZDZ_REST_NS, '/setup/so-far', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_so_far' ), 'permission_callback' => $may ) );
	}

	/* ------------------------------------------------------------------ the page */

	/** What the page is told (zdzData.mine): for the question at the start too, where somebody may have a file already. Null for whoever may not. */
	public static function for_js( int $uid ): ?array {
		if ( ! ZDZ_Setup::may( $uid ) ) {
			return null;
		}
		if ( ! ZDZ_Home_Start::alone() && ! ZDZ_Home_Start::asks( $uid ) ) {
			return null;
		}
		return array( 'url' => esc_url_raw( rest_url( ZDZ_REST_NS . '/setup' ) ), 'text' => self::words() );
	}

	private static function words(): array {
		return array(
			'title'     => __( 'Your business so far', 'zorderz' ),
			'says'      => __( 'Everything you do here adds to it, and it is yours.', 'zorderz' ),
			'nothing'   => __( 'It begins with your first estimate.', 'zorderz' ),
			'yours'     => __( 'Your business', 'zorderz' ),
			'fill'      => __( 'Name, logo, prices, and more', 'zorderz' ),
			'take'      => __( 'Take it with you', 'zorderz' ),
			'takeSays'  => __( 'Your name, logo, prices, and how customers pay you, in one file. Open it in another Zorderz, and that one starts with all of it.', 'zorderz' ),
			'takeNot'   => __( 'Customers, estimates, and photos stay here.', 'zorderz' ),
			'takeGo'    => __( 'Save the file', 'zorderz' ),
			'took'      => __( 'Saved. Keep the file where you find it again.', 'zorderz' ),
			'bring'     => __( 'Bring in a setup file', 'zorderz' ),
			'bringAsk'  => __( 'I have a Zorderz file', 'zorderz' ),
			'bringSays' => __( 'Choose the file you saved under "Take it with you". You see what is in it before anything changes.', 'zorderz' ),
			'pick'      => __( 'Choose the file', 'zorderz' ),
			'inIt'      => __( 'In it:', 'zorderz' ),
			'use'       => __( 'Use it', 'zorderz' ),
			'first'     => __( 'Choose the file first.', 'zorderz' ),
			'brought'   => __( 'It is all here.', 'zorderz' ),
			/* translators: %s: what could not be taken from a file */
			'leftOut'   => __( 'It is here, without: %s', 'zorderz' ),
			'notOne'    => __( 'That is not a Zorderz setup file.', 'zorderz' ),
			'cancel'    => __( 'Cancel', 'zorderz' ),
			'close'     => __( 'Close', 'zorderz' ),
			'failed'    => __( 'That did not load. Try again.', 'zorderz' ),
			'loading'   => __( 'One moment…', 'zorderz' ),
		);
	}

	/* ------------------------------------------------------------------ what there is so far */

	/** { key, says, label, event or screen } of each, in order: money that came in, customers, prices, work that is done. */
	public static function so_far( int $uid ): array {
		$n    = count( array_filter( ZDZ_Setup::prices(), static function ( $p ) { return null !== $p['price']; } ) );
		$rows = $n > 0 ? array( array( 'key' => 'prices', 'says' => number_format_i18n( $n ), 'label' => _n( 'price', 'prices', $n, 'zorderz' ), 'screen' => 'prices', 'order' => 30 ) ) : array();
		try {
			/**
			 * What this business has built up here. Each app says its own part.
			 *
			 * @param array $rows { key, says: a figure as text, label, order, event: what opens it on the page, or screen: a part of the setup }
			 * @param int   $uid
			 */
			$rows = (array) apply_filters( 'zdz_business_so_far', $rows, $uid );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz, so far: ' . $e->getMessage() );
		}
		$rows = array_values( array_filter( $rows, static function ( $r ) { return is_array( $r ) && isset( $r['says'], $r['label'] ); } ) );
		usort( $rows, static function ( $a, $b ) { return (int) ( $a['order'] ?? 50 ) <=> (int) ( $b['order'] ?? 50 ); } );
		return $rows;
	}

	public static function rest_so_far() {
		$res = rest_ensure_response( array( 'name' => ZDZ_Setup::named() ? ZDZ_Business_Profile::name() : '', 'rows' => self::so_far( (int) get_current_user_id() ) ) );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/* ------------------------------------------------------------------ out */

	private static function typed( string $path ): string {
		$node = get_option( ZDZ_Business_Profile::OPTION, array() );
		foreach ( explode( '.', $path ) as $seg ) {
			$node = is_array( $node ) ? ( $node[ $seg ] ?? '' ) : '';
		}
		return is_scalar( $node ) ? trim( (string) $node ) : '';
	}

	private static function into( array &$to, string $path, $v ): void {
		$at = &$to;
		foreach ( explode( '.', $path ) as $seg ) {
			$at[ $seg ] = $at[ $seg ] ?? array();
			$at         = &$at[ $seg ];
		}
		$at = $v;
	}

	/** The logo as a data address, or '' (none, not on this server, or too large). */
	private static function logo(): string {
		$l    = ZDZ_Business_Profile::logo( 'wide', 'light' );
		$url  = is_array( $l ) ? (string) ( $l['url'] ?? '' ) : '';
		$up   = wp_get_upload_dir();
		$base = (string) ( $up['baseurl'] ?? '' );
		if ( '' === $url || '' === $base || 0 !== strpos( $url, $base . '/' ) || false !== strpos( $url, '..' ) ) {
			return '';
		}
		$file = $up['basedir'] . substr( strtok( $url, '?' ), strlen( $base ) );
		$is   = is_file( $file ) && filesize( $file ) <= self::LOGO ? @getimagesize( $file ) : false;   // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- "no" is an answer
		if ( ! $is || ! in_array( (int) $is[2], array( IMAGETYPE_PNG, IMAGETYPE_JPEG ), true ) ) {
			return '';
		}
		return 'data:' . $is['mime'] . ';base64,' . base64_encode( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions, WordPress.WP.AlternativeFunctions -- a picture of this site, inside a text file
	}

	public static function make( int $uid ): array {
		$profile = array();
		foreach ( self::FIELDS as $path ) {
			$v = self::typed( $path );
			if ( '' !== $v ) {
				self::into( $profile, $path, $v );
			}
		}
		$data = ZDZ_Setup::for_file();
		if ( $data['ways'] ) {
			self::into( $profile, 'documents.payment_methods', $data['ways'] );
		}
		if ( $data['tax'] ) {
			self::into( $profile, 'tax.rates', $data['tax'] );
		}
		$options = array( 'zdz_business_profile' => $profile );
		if ( ZDZ_Home_Start::alone() ) {
			$options += array( ZDZ_Home_Start::SOLO => 1, ZDZ_Home_Start::CHOICE => 'alone', ZDZ_Home_Start::APPS => ZDZ_Home_Start::apps(), ZDZ_Home_Start::DAY => '1' );
		}
		foreach ( array( self::DUE, self::HOURS ) as $o ) {
			$v = get_option( $o, '' );
			if ( is_scalar( $v ) && '' !== (string) $v ) {
				$options[ $o ] = (string) $v;
			}
		}
		$wp   = array_filter( array( 'blogname' => self::typed( 'identity.trading_name' ), 'timezone_string' => ZDZ_Site_Clock::unset_yet() ? '' : (string) get_option( 'timezone_string', '' ) ), 'strlen' );
		$user = get_userdata( $uid );
		return array(
			'zorderz_data_bundle' => array( 'format_version' => 1, 'generated_at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'source_url' => '', 'zorderz_version' => (string) wp_get_theme( get_template() )->get( 'Version' ), 'made_with' => self::MADE ),
			'options'             => $options,
			'wp_settings'         => $wp,
			'tables'              => $data['tables'],
			'mine'                => array_filter( array( 'first_name' => $user ? trim( (string) $user->first_name ) : '', 'logo' => self::logo() ), 'strlen' ),
		);
	}

	public static function rest_make() {
		$res = rest_ensure_response( array( 'file' => self::make( (int) get_current_user_id() ), 'name' => self::file_name( self::typed( 'identity.trading_name' ) ) ) );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/** "Oak Street Handyman - Zorderz setup.json": letters, digits, and spaces of the name. PURE. */
	public static function file_name( string $business ): string {
		$n = trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/[^\pL\d ._-]+/u', ' ', $business ) ), ' .-_' );
		return ( '' !== $n ? mb_substr( $n, 0, 60 ) . ' - ' : '' ) . 'Zorderz setup.json';
	}

	/* ------------------------------------------------------------------ in */

	/**
	 * What a file says, every part in the shape this site takes it in; or null when it is no setup file. PURE.
	 *
	 * @return ?array{ fields: string[], ways: string[], tax: array, due: ?int, hours: string, zone: string, first: string, logo: string, prices: array[] }
	 */
	public static function understand( $b ): ?array {
		if ( ! is_array( $b ) || ! is_array( $b['zorderz_data_bundle'] ?? null ) || ! empty( $b['users'] ) ) {
			return null;
		}
		$text = static function ( $v, int $most = 200 ): string { return is_scalar( $v ) ? mb_substr( trim( (string) $v ), 0, $most ) : ''; };
		$o    = is_array( $b['options'] ?? null ) ? $b['options'] : array();
		$p    = is_array( $o['zdz_business_profile'] ?? null ) ? $o['zdz_business_profile'] : array();
		$out  = array( 'fields' => array(), 'ways' => array(), 'tax' => array(), 'due' => null, 'hours' => '', 'zone' => '', 'first' => '', 'logo' => '', 'prices' => array() );
		foreach ( self::FIELDS as $k => $path ) {
			$node = $p;
			foreach ( explode( '.', $path ) as $seg ) {
				$node = is_array( $node ) ? ( $node[ $seg ] ?? '' ) : '';
			}
			$v = $text( $node );
			if ( '' !== $v ) {
				$out['fields'][ $k ] = $v;
			}
		}
		foreach ( array_slice( (array) ( $p['documents']['payment_methods'] ?? array() ), 0, 10 ) as $w ) {
			if ( '' !== $text( $w, 40 ) ) {
				$out['ways'][] = $text( $w, 40 );
			}
		}
		foreach ( array_slice( (array) ( $p['tax']['rates'] ?? array() ), 0, 10 ) as $r ) {
			if ( is_array( $r ) ) {
				$out['tax'][] = $r;
			}
		}
		if ( is_numeric( $o[ self::DUE ] ?? null ) && (int) $o[ self::DUE ] >= 0 && (int) $o[ self::DUE ] <= 365 ) {
			$out['due'] = (int) $o[ self::DUE ];
		}
		$out['hours'] = in_array( (string) $text( $o[ self::HOURS ] ?? '' ), array( '0', '1' ), true ) ? (string) $o[ self::HOURS ] : '';
		$out['zone']  = $text( $b['wp_settings']['timezone_string'] ?? '', 64 );
		$out['first'] = $text( $b['mine']['first_name'] ?? '', 60 );
		$logo         = is_string( $b['mine']['logo'] ?? null ) ? $b['mine']['logo'] : '';
		$out['logo']  = strlen( $logo ) <= self::LOGO * 1.4 && 1 === preg_match( '#\Adata:image/(?:png|jpeg);base64,[A-Za-z0-9+/=]+\z#', $logo ) ? $logo : '';
		$rates        = array();
		foreach ( (array) ( $b['tables']['zdz_pricing_schemes'] ?? array() ) as $s ) {
			$with = is_array( $s ) ? ( is_array( $s['params'] ?? null ) ? $s['params'] : json_decode( (string) ( $s['params'] ?? '' ), true ) ) : null;
			$rate = is_array( $with ) ? ( $with['rate'] ?? $with['amount'] ?? null ) : null;
			if ( is_array( $s ) && in_array( $s['method'] ?? '', array( 'per_unit', 'flat' ), true ) && is_numeric( $rate ) && (float) $rate >= 0 ) {
				$rates[ $text( $s['id'] ?? '', 190 ) ] = round( (float) $rate, 2 );
			}
		}
		foreach ( array_slice( (array) ( $b['tables']['zdz_items'] ?? array() ), 0, self::MOST ) as $i ) {
			$name = is_array( $i ) ? $text( $i['display_name'] ?? '', ZDZ_Setup::LONGEST ) : '';
			$sid  = is_array( $i ) ? $text( $i['pricing_scheme_id'] ?? '', 190 ) : '';
			if ( '' !== $name && isset( $rates[ $sid ] ) && ( ! array_key_exists( 'active', $i ) || (int) $i['active'] ) ) {
				$out['prices'][] = array( 'name' => $name, 'price' => $rates[ $sid ] );
			}
		}
		return $out;
	}

	/** In one line each, for "Is this yours?". PURE of everything but words. */
	private static function says( array $in ): array {
		$n = count( $in['prices'] );
		return array_values( array_filter( array(
			$in['fields']['name'] ?? '',
			/* translators: %d: how many prices */
			$n > 0 ? sprintf( _n( '%d price', '%d prices', $n, 'zorderz' ), $n ) : '',
			'' !== $in['logo'] ? __( 'your logo', 'zorderz' ) : '',
			isset( $in['fields']['street'] ) || isset( $in['fields']['locality'] ) ? __( 'your address', 'zorderz' ) : '',
			$in['ways'] ? implode( ', ', $in['ways'] ) : '',
		), 'strlen' ) );
	}

	public static function rest_read( WP_REST_Request $r ) {
		$in = self::understand( $r->get_param( 'file' ) );
		if ( ! $in || ! ( $in['fields'] || $in['prices'] || $in['ways'] || '' !== $in['logo'] ) ) {
			return new WP_Error( 'zdz_setup_file', __( 'That is not a Zorderz setup file, or nothing is in it.', 'zorderz' ), array( 'status' => 400 ) );
		}
		if ( rest_sanitize_boolean( $r->get_param( 'dry' ) ) ) {
			return rest_ensure_response( array( 'success' => true, 'says' => self::says( $in ) ) );
		}
		$left = self::take( $in, (int) get_current_user_id() );
		return rest_ensure_response( array( 'success' => true, 'says' => self::says( $in ), 'left' => $left ) );
	}

	/** Takes it in. Also what a practice copy calls when it starts with a file. @return string[] what could not be taken, in words */
	public static function take( array $in, int $uid ): array {
		$left = ZDZ_Setup::from_file( $in, $uid );
		if ( '' === (string) get_option( ZDZ_Home_Start::CHOICE, '' ) ) {
			ZDZ_Home_Start::choose( 'alone' );   // the file is one person's
		}
		if ( '' !== $in['hours'] && '' === (string) get_option( self::HOURS, '' ) ) {
			update_option( self::HOURS, $in['hours'] );
		}
		return $left;
	}
}
