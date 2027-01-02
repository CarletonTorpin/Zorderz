<?php
/**
 * ZDZ_Setup: what a business tells Zorderz about itself, on the front and as it goes.
 *
 * Nobody fills in a form before the first estimate. Each thing is asked for at the moment it matters, one short sheet with a
 * way past it, and only once:
 *
 *   - the clock comes with the answer "Just me": the device's own time zone, while the site has none (ZDZ_Site_Clock)
 *   - the name and the phone, the first time something goes to a customer (assets/js/zdz-setup.js, need())
 *   - the prices, from the estimates somebody writes: "Remember these prices for next time" (keep())
 *
 * Whoever would rather do it all at once has "Fill it all in": the same sheets one after the other, on home until all are done
 * and under Settings for good. The Business Profile and the Item Engine in wp-admin keep every other setting; both write
 * to the same places.
 *
 * A price put in here is an ordinary item of the price list with a price for each one (method per_unit, as in a setup file),
 * known by its own words: "door trim repair $80" stays what it says, also when "Door" is in the list.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Setup {

	const OWN_WORDS = 'own_words';   // on an item: made here, so it is known by whole words only (ZDZ_Item_Engine::alias_index())
	const MOST      = 40;            // prices taken in one go
	const LONGEST   = 120;           // letters in a name

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( ZDZ_Home_Start::DAY, array( __CLASS__, 'say' ), 5, 2 );
	}

	/** Who may: whoever may choose what home looks like. */
	public static function may( int $uid ): bool {
		return ZDZ_Home_Start::may_choose( $uid );
	}

	/* ------------------------------------------------------------------ what is there already */

	/** What was typed into the profile itself, without what stands in for an empty field. */
	private static function typed( string $path ): string {
		$node = get_option( ZDZ_Business_Profile::OPTION, array() );
		foreach ( explode( '.', $path ) as $seg ) {
			$node = is_array( $node ) ? ( $node[ $seg ] ?? '' ) : '';
		}
		return is_scalar( $node ) ? trim( (string) $node ) : '';
	}

	/** Did somebody say what the business is called? Then no sheet asks for it before an email goes. */
	public static function named(): bool {
		return '' !== self::typed( 'identity.trading_name' ) . self::typed( 'identity.legal_name' ) . self::typed( 'contact.phone' );
	}

	/** The name the site itself carries, to start from: not the one WordPress gives a site nobody named. */
	private static function from_site(): string {
		$name = trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		return in_array( strtolower( $name ), array( '', 'wordpress', 'my wordpress website', 'my wordpress site', 'my site', 'my website', 'my blog', 'just another wordpress site' ), true ) ? '' : $name;
	}

	/** Every part of the setup: { key, label, done, says }. */
	public static function parts(): array {
		$logo = false;
		foreach ( array( 'wide.dark', 'wide.light', 'square.dark', 'square.light' ) as $p ) {
			$logo = $logo || '' !== self::typed( 'brand.logo.' . $p );
		}
		$ways  = self::ways();
		$n     = self::price_count();
		$named = self::named();
		$clock = ! ZDZ_Site_Clock::unset_yet();
		return array(
			array( 'key' => 'business', 'label' => __( 'Your business name and phone', 'zorderz' ), 'done' => $named, 'says' => $named ? ZDZ_Business_Profile::name() : '' ),
			array( 'key' => 'address', 'label' => __( 'Your address', 'zorderz' ), 'done' => '' !== self::typed( 'contact.address.street' ) . self::typed( 'contact.address.locality' ), 'says' => self::typed( 'contact.address.locality' ) ),
			array( 'key' => 'logo', 'label' => __( 'Your logo', 'zorderz' ), 'done' => $logo, 'says' => '' ),
			/* translators: %d: how many prices */
			array( 'key' => 'prices', 'label' => __( 'Your prices', 'zorderz' ), 'done' => $n > 0, 'says' => $n > 0 ? sprintf( _n( '%d price', '%d prices', $n, 'zorderz' ), $n ) : '' ),
			array( 'key' => 'pay', 'label' => __( 'How customers pay you', 'zorderz' ), 'done' => (bool) $ways, 'says' => implode( ', ', $ways ) ),
			array( 'key' => 'clock', 'label' => __( 'Your clock', 'zorderz' ), 'done' => $clock, 'says' => $clock ? self::zone_name( (string) wp_timezone_string() ) : '' ),
		);
	}

	private static function zone_name( string $zone ): string {
		$at = strrpos( $zone, '/' );
		return str_replace( '_', ' ', false === $at ? $zone : substr( $zone, $at + 1 ) );
	}

	private static function price_count(): int {
		try {
			return class_exists( 'ZDZ_Item_Engine' ) && ZDZ_Item_Engine::item_count() > 0 ? count( ZDZ_Item_Engine::all() ) : 0;
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/** @return string[] */
	private static function ways(): array {
		$w = get_option( ZDZ_Business_Profile::OPTION, array() );
		$w = is_array( $w ) ? ( $w['documents']['payment_methods'] ?? array() ) : array();
		$w = array_values( array_filter( array_map( 'strval', is_array( $w ) ? array_filter( $w, 'is_scalar' ) : array() ), 'strlen' ) );
		if ( ! $w && class_exists( 'ZEST_Doc_Renderer' ) && method_exists( 'ZEST_Doc_Renderer', 'pay_names' ) ) {
			$w = array_map( 'strval', ZEST_Doc_Renderer::pay_names() );   // named in Estimates' own settings: the paper has them already
		}
		return $w;
	}

	/** Filter zdz_home_day: the parts, for whoever may fill them in. */
	public static function say( $day, $uid = 0 ) {
		if ( ! is_array( $day ) || ! self::may( (int) $uid ) ) {
			return $day;
		}
		foreach ( self::parts() as $i => $p ) {
			$day['steps'][] = $p + array( 'screen' => $p['key'], 'order' => 10 + $i );
		}
		return $day;
	}

	/* ------------------------------------------------------------------ the prices */

	/** The list as the sheet shows it: { id, name, price, plain }. Not plain: its price is worked out, so it is changed in the Item Engine. */
	public static function prices(): array {
		$out = array();
		foreach ( ZDZ_Item_Engine::all() as $item ) {
			$s     = '' !== (string) $item['pricing_scheme_id'] ? ZDZ_Item_Engine::pricing_scheme( $item['pricing_scheme_id'] ) : null;
			$rate  = is_array( $s ) && in_array( $s['method'] ?? '', array( 'per_unit', 'flat' ), true ) ? ( $s['params']['rate'] ?? $s['params']['amount'] ?? null ) : null;
			$plain = self::plain( $s );
			$out[] = array(
				'id'    => (string) $item['id'],
				'name'  => (string) $item['display_name'],
				'price' => is_numeric( $rate ) && ( $plain || 'flat' === $s['method'] ) ? (float) $rate : null,
				'plain' => $plain,
			);
		}
		usort( $out, static function ( $a, $b ) { return strcasecmp( $a['name'], $b['name'] ); } );
		return $out;
	}

	/** Is this price one number for each, or none yet? One with a least, a most, or steps is more than this screen can say. */
	private static function plain( ?array $s ): bool {
		if ( null === $s ) {
			return true;
		}
		$more = array_filter( array_diff_key( (array) $s['params'], array( 'rate' => 1, 'unit' => 1 ) ), static function ( $v ) { return ! in_array( $v, array( null, '', 0, '0', false, array() ), true ); } );
		return 'per_unit' === ( $s['method'] ?? '' ) && is_numeric( $s['params']['rate'] ?? null ) && ! $more;
	}

	/** Money as somebody types it ("$1,250.00"), or null. */
	public static function amount( $typed ): ?float {
		$t = ZDZ_Business_Profile::read_number( is_scalar( $typed ) ? (string) $typed : '', 2 );
		if ( null === $t ) {
			return null;
		}
		$s = (string) preg_replace( '/\s+/u', '', str_replace( array( ZDZ_Business_Profile::sign(), '$' ), '', $t ) );
		if ( 1 === preg_match( '/^\d{1,3}(?:,\d{3})+(?:\.\d*)?$/', $s ) ) {
			$s = str_replace( ',', '', $s );
		}
		return 1 === preg_match( '/^(?=.*\d)\d{0,9}(?:\.\d{0,2})?$/', $s ) ? (float) $s : null;
	}

	/**
	 * Put one price in the list, or change one that is there.
	 *
	 * @param string $id An item to change; '' for a new one. A new one with the name of one that is there changes that one.
	 * @return array|WP_Error { id, name, price, plain }
	 */
	public static function save_price( string $name, float $price, string $id = '' ) {
		$name = self::name_of( $name );
		if ( '' === $name ) {
			return new WP_Error( 'zdz_setup_name', __( 'Type what it is, like "TV mount".', 'zorderz' ), array( 'status' => 400 ) );
		}
		if ( $price < 0 ) {
			return new WP_Error( 'zdz_setup_price', __( 'Type a price, like 150.', 'zorderz' ), array( 'status' => 400 ) );
		}
		$has = '' !== $id ? ZDZ_Item_Engine::get( $id ) : self::called( $name );
		if ( '' !== $id && ! $has ) {
			return new WP_Error( 'zdz_setup_gone', __( 'That one is not in the list any more.', 'zorderz' ), array( 'status' => 404 ) );
		}
		$sid = $has ? (string) $has['pricing_scheme_id'] : '';
		$old = '' !== $sid ? ZDZ_Item_Engine::pricing_scheme( $sid ) : null;
		if ( ! self::plain( $old ) ) {
			return new WP_Error( 'zdz_setup_worked_out', __( 'This price has rules of its own, so it is not changed here.', 'zorderz' ), array( 'status' => 409 ) );
		}
		$item  = $has ? $has : array( 'id' => self::free_id( $name ), 'type' => 'service', 'subtype' => '', 'aliases' => array(), 'attributes' => array( self::OWN_WORDS => true ), 'countable' => false, 'sort_order' => 500 );
		$other = ! $has || $name !== (string) $has['display_name'];
		$twin  = $has && $other ? self::called( $name ) : null;
		if ( $twin && (string) $twin['id'] !== (string) $has['id'] ) {
			/* translators: %s: the name of something in the price list */
			return new WP_Error( 'zdz_setup_twice', sprintf( __( '"%s" is in the list already.', 'zorderz' ), (string) $twin['display_name'] ), array( 'status' => 409, 'field' => 'what' ) );
		}
		if ( $other ) {   // what it was called before is another thing from here on
			$gone                 = $has && ! empty( $has['attributes'][ self::OWN_WORDS ] ) ? array_column( self::forms( (string) $has['display_name'] ), 'value' ) : array();   // words that somebody chose in the Item Engine stay
			$item['aliases']      = array_merge( array_values( array_filter( (array) $item['aliases'], static function ( $a ) use ( $gone ) { return ! in_array( mb_strtolower( trim( (string) ( is_array( $a ) ? ( $a['value'] ?? '' ) : $a ) ) ), $gone, true ); } ) ), self::forms( $name ) );
			$item['display_name'] = $name;
		}
		// Two items may share one price in the Item Engine: this one gets its own, so that the other stays as it is.
		if ( null === $old || self::shared( $sid, (string) $item['id'] ) ) {
			$sid = 'price-' . $item['id'];
			$old = ZDZ_Item_Engine::pricing_scheme( $sid );
		}
		$ok = ZDZ_Item_Engine::save_scheme( array( 'id' => $sid, 'method' => 'per_unit', 'params' => array( 'rate' => $price ) + (array) ( $old['params'] ?? array() ) ) + ( 'price-' . $item['id'] === $sid ? array( 'name' => $name ) : array() ) + (array) $old + array( 'name' => $name, 'currency' => (string) ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) ) );
		if ( ! is_wp_error( $ok ) && ( $other || $sid !== (string) ( $item['pricing_scheme_id'] ?? '' ) ) ) {
			$item['pricing_scheme_id'] = $sid;
			$ok                        = self::save_as_it_is( $item );
		}
		if ( is_wp_error( $ok ) ) {
			error_log( 'Zorderz setup, a price: ' . $ok->get_error_message() );
			return new WP_Error( 'zdz_setup_failed', __( 'That did not save. Try again.', 'zorderz' ), array( 'status' => 500 ) );
		}
		return array( 'id' => (string) $item['id'], 'name' => $name, 'price' => $price, 'plain' => true );
	}

	/** Save an item without a change to the kind it belongs to: the Item Engine writes a kind's name and rank anew with each item. */
	private static function save_as_it_is( array $item ) {
		foreach ( '' !== (string) ( $item['subtype'] ?? '' ) ? ZDZ_Item_Engine::subtypes() : array() as $k ) {
			if ( $k['slug'] === $item['subtype'] ) {
				$rank = (int) $k['match_priority'];
				$ok   = ZDZ_Item_Engine::save_item( array( 'subtype_label' => $k['label'], 'subtype_scope' => $k['scope'] ) + $item );
				if ( ! is_wp_error( $ok ) && ( $rank !== (int) ( $item['match_priority'] ?? 50 ) || $k['type'] !== $item['type'] ) ) {
					ZDZ_Item_Engine::ensure_subtype( $k['slug'], $k['label'], $k['scope'], $k['type'], $rank );
				}
				return $ok;
			}
		}
		return ZDZ_Item_Engine::save_item( $item );
	}

	/**
	 * Take one out of the list. Estimates that have it keep it. One that was made in the Item Engine, or came with a setup
	 * file, is only switched off there: it may carry more than a price.
	 */
	public static function remove_price( string $id ): bool {
		$item = ZDZ_Item_Engine::get( $id );
		if ( ! $item ) {
			return false;
		}
		if ( empty( $item['attributes'][ self::OWN_WORDS ] ) ) {
			return ! is_wp_error( self::save_as_it_is( array( 'active' => false ) + $item ) );
		}
		if ( ! ZDZ_Item_Engine::delete_item( $id ) ) {
			return false;
		}
		$sid = (string) $item['pricing_scheme_id'];
		if ( 'price-' . $id === $sid && ! self::shared( $sid, $id ) ) {
			ZDZ_Item_Engine::delete_scheme( $sid );
		}
		return true;
	}

	/**
	 * "Remember these prices for next time": what stood on an estimate with a price that was typed. What is in the list
	 * already keeps its price there: an estimate may well cost less once.
	 *
	 * @param array $rows { name, price } of each
	 * @return int how many are new
	 */
	public static function keep( array $rows ): int {
		$n = 0;
		foreach ( array_slice( $rows, 0, self::MOST ) as $r ) {
			$name  = is_array( $r ) ? self::name_of( $r['name'] ?? '' ) : '';
			$price = is_array( $r ) && is_numeric( $r['price'] ?? null ) ? (float) $r['price'] : 0.0;
			if ( '' === $name || $price <= 0 || self::called( $name ) ) {
				continue;
			}
			$is = ZDZ_Item_Engine::match( $name );
			if ( $is && ( empty( $is['attributes'][ self::OWN_WORDS ] ) || self::says_only( $name, $is ) ) ) {
				continue;   // the list has a price for it, by a part of its name: this one was for once
			}
			$n += is_wp_error( self::save_price( $name, round( $price, 2 ) ) ) ? 0 : 1;
		}
		return $n;
	}

	/**
	 * What costs something else from now on: a price of the list that was changed on an estimate, and whoever changed it said so.
	 * Only what is there already, with a price that is one number.
	 *
	 * @param array $rows { id, price } of each
	 * @return int how many were changed
	 */
	public static function usual( array $rows ): int {
		$n = 0;
		foreach ( array_slice( $rows, 0, self::MOST ) as $r ) {
			$has   = is_array( $r ) && is_string( $r['id'] ?? null ) ? ZDZ_Item_Engine::get( $r['id'] ) : null;
			$price = is_array( $r ) && is_numeric( $r['price'] ?? null ) ? (float) $r['price'] : 0.0;
			if ( $has && $price > 0 ) {
				$n += is_wp_error( self::save_price( (string) $has['display_name'], round( $price, 2 ), (string) $has['id'] ) ) ? 0 : 1;
			}
		}
		return $n;
	}

	private static function name_of( $v ): string {
		$v = is_scalar( $v ) ? trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( (string) $v ) ) ) : '';
		$v = function_exists( 'mb_substr' ) ? mb_substr( $v, 0, self::LONGEST ) : substr( $v, 0, self::LONGEST );
		return 1 === preg_match( '/\pL/u', $v ) ? $v : '';
	}

	/** The item with exactly this name, or one of its forms, or null. */
	private static function called( string $name ): ?array {
		$want = array_map( 'mb_strtolower', array_merge( array( $name ), array_column( self::forms( $name ), 'value' ) ) );
		foreach ( ZDZ_Item_Engine::all() as $item ) {
			if ( in_array( mb_strtolower( (string) $item['display_name'] ), $want, true ) ) {
				return $item;
			}
		}
		return null;
	}

	private static function shared( string $scheme, string $but ): bool {
		foreach ( ZDZ_Item_Engine::all() + ZDZ_Item_Engine::all( array( 'active' => false ) ) as $item ) {   // one that is switched off keeps its price too
			if ( $scheme === (string) $item['pricing_scheme_id'] && $but !== (string) $item['id'] ) {
				return true;
			}
		}
		return false;
	}

	private static function free_id( string $name ): string {
		$base = (string) ZDZ_Item_Engine::slug( $name );
		$base = '' !== $base ? substr( $base, 0, 60 ) : 'item-' . substr( md5( $name ), 0, 8 );
		for ( $i = 1, $id = $base; ZDZ_Item_Engine::get( $id ); ) {
			$id = $base . '-' . ( ++$i );
		}
		return $id;
	}

	/**
	 * One of it and several of it, as aliases by whole words: "2 shelves" today and "1 shelf" next week are one thing. English only;
	 * in any other language the name itself.
	 */
	public static function forms( string $name ): array {
		$out = array( mb_strtolower( $name ) );
		if ( 0 === strpos( strtolower( (string) get_locale() ), 'en' ) && 1 === preg_match( "/^(.*?)([a-z]{3,})$/iu", mb_strtolower( $name ), $m ) ) {
			$w   = $m[2];
			$one = $w;
			if ( preg_match( '/(?:shel|hal|cal|wol|scar|lea|loa|thie)ves$/', $w ) ) {   // shelves, halves, leaves; not valves, eaves, sleeves
				$one = substr( $w, 0, -3 ) . 'f';
			} elseif ( preg_match( '/[^aeiou]ies$/', $w ) ) {                  // batteries
				$one = substr( $w, 0, -3 ) . 'y';
			} elseif ( preg_match( '/(?:ch|sh|ss|x|zz)es$/', $w ) ) {          // switches, boxes
				$one = substr( $w, 0, -2 );
			} elseif ( preg_match( '/.{2}[^siu]s$/', $w ) ) {   // doors; not gas, glass, status, chassis
				$one = substr( $w, 0, -1 );
			}
			if ( preg_match( '/(?:shel|hal|cal|wol|scar|lea|loa|thie)f$/', $one ) ) {
				$many = substr( $one, 0, -1 ) . 'ves';
			} elseif ( preg_match( '/[^aeiou]y$/', $one ) ) {
				$many = substr( $one, 0, -1 ) . 'ies';
			} elseif ( preg_match( '/(?:ch|sh|s|x|z)$/', $one ) ) {
				$many = $one . 'es';
			} else {
				$many = $one . 's';
			}
			$out[] = $m[1] . $one;
			$out[] = $m[1] . $many;
		}
		return array_map( static function ( $v ) { return array( 'value' => $v, 'match_mode' => 'word_boundary' ); }, array_values( array_unique( $out ) ) );
	}

	/** Do these words say this item and nothing more? */
	public static function says_only( string $words, array $item ): bool {
		$w = mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $words ) ) );
		foreach ( array_merge( array( (string) ( $item['display_name'] ?? '' ) ), (array) ( $item['aliases'] ?? array() ) ) as $a ) {
			if ( $w === mb_strtolower( trim( (string) ( is_array( $a ) ? ( $a['value'] ?? '' ) : $a ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------ the page */

	/** What the page is told (zdzData.setup), or null for whoever may not. */
	public static function for_js( int $uid ): ?array {
		if ( ! self::may( $uid ) ) {
			return null;
		}
		return array(
			'url'   => esc_url_raw( rest_url( ZDZ_REST_NS . '/setup' ) ),
			'named' => self::named(),
			'pays'  => '' === (string) get_option( ZDZ_Home_Start::CHOICE, '' ) || (bool) self::ways(),   // asked before the first invoice, on a site that began with the question on home
			'left'  => self::left(),
			'empty' => self::empty_parts(),
			'parts' => array_column( self::parts(), 'label', 'key' ),
			'text'  => self::words(),
		);
	}

	private static function words(): array {
		return array(
			'all'        => __( 'Fill it all in', 'zorderz' ),
			'allSays'    => __( 'One short screen at a time. Skip what you like, and change anything later.', 'zorderz' ),
			/* translators: 1: how many parts are done, 2: how many there are */
			'progress'   => __( '%1$d of %2$d done', 'zorderz' ),
			'go'         => __( 'Go through them', 'zorderz' ),
			'ready'      => __( 'Everything is filled in.', 'zorderz' ),
			'hide'       => __( 'Take this off my home screen', 'zorderz' ),
			'hideSays'   => __( 'It stays under Settings.', 'zorderz' ),
			'start'      => __( 'You can start right away', 'zorderz' ),
			'startSays'  => __( 'Write an estimate. Zorderz asks for the rest when you need it.', 'zorderz' ),
			'settings'   => __( 'Your business', 'zorderz' ),
			'skip'       => __( 'Skip', 'zorderz' ),
			'later'      => __( 'Not now', 'zorderz' ),
			'back'       => __( 'Back', 'zorderz' ),
			'save'       => __( 'Save', 'zorderz' ),
			'done'       => __( 'Done', 'zorderz' ),
			'close'      => __( 'Close', 'zorderz' ),
			'saved'      => __( 'Saved', 'zorderz' ),
			'failed'     => __( 'That did not save. Check the signal and try again.', 'zorderz' ),
			'loading'    => __( 'One moment…', 'zorderz' ),
			'optional'   => __( 'optional', 'zorderz' ),
			// the name and the phone
			'whoTitle'   => __( 'Who is it from?', 'zorderz' ),
			'whoSays'    => __( 'Your customer sees this at the top of the paper and in the email.', 'zorderz' ),
			'name'       => __( 'Your business name', 'zorderz' ),
			'me'         => __( 'Your first name', 'zorderz' ),
			'meLike'     => __( 'Zorderz greets you by it', 'zorderz' ),
			'nameLike'   => __( 'Oak Street Handyman', 'zorderz' ),
			'phone'      => __( 'Phone', 'zorderz' ),
			'email'      => __( 'Email for customers', 'zorderz' ),
			// the address
			'addressSays' => __( 'It stands at the top of your estimates and invoices. Leave out what you do not want on paper. The money sign and the way dates are written go by the country.', 'zorderz' ),
			'street'     => __( 'Street', 'zorderz' ),
			'city'       => __( 'City', 'zorderz' ),
			'country'    => __( 'Country', 'zorderz' ),
			// the logo
			'logoSays'   => __( 'It goes on your paper and the sign-in page. A picture from your phone is fine.', 'zorderz' ),
			'logoPick'   => __( 'Choose a picture', 'zorderz' ),
			'logoOther'  => __( 'Choose another', 'zorderz' ),
			'logoFirst'  => __( 'Choose a picture first, or skip this.', 'zorderz' ),
			// the prices
			'pricesSays' => __( 'Start with the few things you do most. Estimates find them by name, and prices you type on an estimate are remembered too.', 'zorderz' ),
			'what'       => __( 'What you do', 'zorderz' ),
			'whatLike'   => __( 'TV mount', 'zorderz' ),
			'price'      => __( 'Price', 'zorderz' ),
			'add'        => __( 'Add it', 'zorderz' ),
			'change'     => __( 'Change it', 'zorderz' ),
			'remove'     => __( 'Remove', 'zorderz' ),
			'cancel'     => __( 'Cancel', 'zorderz' ),
			/* translators: %s: something the business does, "TV mount" */
			'edit'       => __( 'Change %s', 'zorderz' ),
			'none'       => __( 'Nothing in it yet.', 'zorderz' ),
			'worked'     => __( 'by its own rules', 'zorderz' ),
			'unpriced'   => __( 'no price yet', 'zorderz' ),
			'removeSure' => __( 'Yes, remove it', 'zorderz' ),
			'unsaved'    => __( 'This is not saved yet. Press it once more to leave it out.', 'zorderz' ),
			// how customers pay
			'paySays'    => __( 'They stand on your estimates and invoices.', 'zorderz' ),
			'payOther'   => __( 'Another way', 'zorderz' ),
			'payLike'    => __( 'Zelle to 555 0100', 'zorderz' ),
			'due'        => __( 'An invoice is due', 'zorderz' ),
			'dueNow'     => __( 'When the customer gets it', 'zorderz' ),
			/* translators: %d: how many days */
			'dueIn'      => __( 'In %d days', 'zorderz' ),
			'dueIn1'     => __( 'In 1 day', 'zorderz' ),
			'ways'       => array( __( 'Check', 'zorderz' ), __( 'Cash', 'zorderz' ), __( 'Card', 'zorderz' ), __( 'Bank transfer', 'zorderz' ) ),
			// the clock
			'clockSays'  => __( 'Hours, visits, and "today" go by it.', 'zorderz' ),
			'clockMoves' => __( 'If you change it, look over the visits you have already set.', 'zorderz' ),
			'zone'       => __( 'Time zone', 'zorderz' ),
			'clockAsk'   => __( 'Set your clock. This site goes by world time.', 'zorderz' ),
			// from an estimate
			'yours'      => __( 'Add your logo and details', 'zorderz' ),
			'keep'       => __( 'Remember these prices for next time', 'zorderz' ),
			/* translators: %d: how many prices */
			'kept'       => __( 'Prices remembered: %d', 'zorderz' ),
			/* translators: %s: something the business does and its price, "TV mount $160.00" */
			'usual'      => __( 'This is my price from now on: %s', 'zorderz' ),
			// one small question after something went well
			'afterLogo'    => __( 'Want your logo on the next one?', 'zorderz' ),
			'afterLogoGo'  => __( 'Add my logo', 'zorderz' ),
			'afterAddress' => __( 'Want your address on the next one?', 'zorderz' ),
			'afterAddressGo' => __( 'Add my address', 'zorderz' ),
			'afterPay'     => __( 'How can customers pay you? It stands on your papers.', 'zorderz' ),
			'afterPayGo'   => __( 'Choose the ways', 'zorderz' ),
			/* translators: %s: a way to pay, "Zelle" */
			'afterWay'     => __( 'Put %s on your papers as a way to pay you?', 'zorderz' ),
			'afterWayGo'   => __( 'Yes, add it', 'zorderz' ),
		);
	}

	/* ------------------------------------------------------------------ its address */

	public static function routes(): void {
		$may = static function () { return self::may( (int) get_current_user_id() ); };
		foreach ( array(
			array( '', 'GET', 'rest_all' ),
			array( '/business', 'POST', 'rest_business' ),
			array( '/address', 'POST', 'rest_address' ),
			array( '/pay', 'POST', 'rest_pay' ),
			array( '/clock', 'POST', 'rest_clock' ),
			array( '/logo', 'POST', 'rest_logo' ),
			array( '/price', 'POST', 'rest_price' ),
			array( '/price/remove', 'POST', 'rest_remove' ),
			array( '/prices', 'POST', 'rest_keep' ),
			array( '/pay/add', 'POST', 'rest_pay_add' ),
			array( '/tax', 'POST', 'rest_tax' ),
		) as $r ) {
			register_rest_route( ZDZ_REST_NS, '/setup' . $r[0], array( 'methods' => $r[1], 'callback' => array( __CLASS__, $r[2] ), 'permission_callback' => $may ) );
		}
	}

	/** The things that stand on an estimate and are still empty, as they are asked for one at a time after something went well. */
	private static function empty_parts(): array {
		$done = array_column( self::parts(), 'done', 'key' );
		return array_values( array_filter( array( 'business', 'logo', 'address', 'pay' ), static function ( $k ) use ( $done ) { return empty( $done[ $k ] ); } ) );
	}

	/** How many of them. */
	private static function left(): int {
		return count( self::empty_parts() );
	}

	private static function answer( array $more = array() ) {
		$res = rest_ensure_response( array( 'success' => true, 'steps' => self::parts(), 'named' => self::named(), 'left' => self::left(), 'empty' => self::empty_parts(), 'initials' => ZDZ_Business_Profile::initials() ) + $more );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	public static function rest_all() {
		$logo = ZDZ_Business_Profile::logo( 'wide', 'light' );
		$zone = (string) wp_timezone_string();
		return self::answer( array(
			'business' => array( 'me' => (string) ( wp_get_current_user()->first_name ?? '' ), 'name' => '' !== self::typed( 'identity.trading_name' ) ? self::typed( 'identity.trading_name' ) : self::from_site(), 'phone' => self::typed( 'contact.phone' ), 'email' => self::typed( 'contact.email' ) ),
			'address'  => array(
				'street'   => self::typed( 'contact.address.street' ),
				'locality' => self::typed( 'contact.address.locality' ),
				'region'   => self::typed( 'contact.address.region' ),
				'postal'   => self::typed( 'contact.address.postal' ),
				'country'  => self::typed( 'contact.address.country' ),
			),
			'labels'   => array( 'region' => ZDZ_Business_Profile::region_label(), 'postal' => ZDZ_Business_Profile::postcode_label() ),
			'logo'     => is_array( $logo ) ? (string) ( $logo['url'] ?? '' ) : '',
			'prices'   => self::prices(),
			'pay'      => self::ways(),
			'due'      => self::due(),
			'zone'     => ZDZ_Site_Clock::unset_yet() ? '' : $zone,
		) );
	}

	/**
	 * Fields of the profile, each looked over as the Business Profile does it.
	 *
	 * @param array $paths what the request calls it => its path
	 * @return true|WP_Error
	 */
	private static function put( WP_REST_Request $r, array $paths ) {
		$set = array();
		foreach ( $paths as $k => $path ) {
			if ( null === $r->get_param( $k ) ) {
				continue;
			}
			$raw = $r->get_param( $k );
			$v   = is_scalar( $raw ) ? trim( sanitize_text_field( (string) $raw ) ) : '';
			$v   = function_exists( 'mb_substr' ) ? mb_substr( $v, 0, 200 ) : substr( $v, 0, 200 );
			$why = ZDZ_Business_Profile::refusal( $path, $v );
			if ( '' === $why && 'contact.address.country' === $path && '' !== $v && '' === (string) ZDZ_Business_Profile::known_country( $v ) ) {
				/* translators: %s: what was typed */
				$why = sprintf( __( '"%s" is not a country Zorderz knows. Type it like "United States".', 'zorderz' ), $v );
			}
			if ( '' !== $why ) {
				return new WP_Error( 'zdz_setup_value', $why, array( 'status' => 400, 'field' => $k ) );
			}
			$at = &$set;
			foreach ( explode( '.', $path ) as $seg ) {
				$at[ $seg ] = $at[ $seg ] ?? array();
				$at         = &$at[ $seg ];
			}
			$at = $v;
			unset( $at );
		}
		if ( $set ) {
			ZDZ_Business_Profile::set( $set, 'setup' );
		}
		return true;
	}

	public static function rest_business( WP_REST_Request $r ) {
		$name = $r->get_param( 'name' );
		if ( ! is_scalar( $name ) || '' === trim( sanitize_text_field( (string) $name ) ) ) {   // without it the customer would read the site's own name
			return new WP_Error( 'zdz_setup_empty', __( 'Type what your business is called. Your own name is fine too.', 'zorderz' ), array( 'status' => 400, 'field' => 'name' ) );
		}
		$ok = self::put( $r, array( 'name' => 'identity.trading_name', 'phone' => 'contact.phone', 'email' => 'contact.email' ) );
		if ( ! is_wp_error( $ok ) && is_string( $r->get_param( 'me' ) ) ) {
			self::call_me( (int) get_current_user_id(), $r->get_param( 'me' ) );
		}
		return is_wp_error( $ok ) ? $ok : self::answer( array( 'me' => (string) ( wp_get_current_user()->first_name ?? '' ), 'called' => (string) ZDZ_Business_Profile::name() ) );   // the page says it at once
	}

	public static function rest_address( WP_REST_Request $r ) {
		$ok = self::put( $r, array( 'street' => 'contact.address.street', 'locality' => 'contact.address.locality', 'region' => 'contact.address.region', 'postal' => 'contact.address.postal', 'country' => 'contact.address.country' ) );
		return is_wp_error( $ok ) ? $ok : self::answer( array( 'labels' => array( 'region' => ZDZ_Business_Profile::region_label(), 'postal' => ZDZ_Business_Profile::postcode_label() ) ) );
	}

	/** In how many days an invoice is due, or null where this site makes none (Estimates is not there). */
	private static function due(): ?int {
		return class_exists( 'ZEST_Doc_Renderer' ) && method_exists( 'ZEST_Doc_Renderer', 'due_days' ) ? (int) ZEST_Doc_Renderer::due_days() : null;
	}

	public static function rest_pay( WP_REST_Request $r ) {
		$due = $r->get_param( 'due' );
		if ( null !== self::due() && is_numeric( $due ) && (int) $due >= 0 && (int) $due <= 365 && (int) $due !== self::due() ) {
			update_option( ZEST_Doc_Renderer::DUE_DAYS_OPT, (string) (int) $due );   // Estimates' own setting, Zorderz → Estimates → When it is due
		}
		$ways = array();
		foreach ( (array) $r->get_param( 'ways' ) as $w ) {
			$w = is_scalar( $w ) ? trim( sanitize_text_field( (string) $w ) ) : '';
			if ( '' !== $w ) {
				$ways[ mb_strtolower( $w ) ] = mb_substr( $w, 0, 40 );
			}
		}
		ZDZ_Business_Profile::set( array( 'documents' => array( 'payment_methods' => array_slice( array_values( $ways ), 0, 10 ) ) ), 'setup' );
		return self::answer( array( 'pay' => self::ways(), 'due' => self::due() ) );
	}

	/** Here the zone may be changed as well: it is the person's own choice from a list, as under Settings → General. */
	public static function rest_clock( WP_REST_Request $r ) {
		$zone = ZDZ_Business_Profile::known_timezone( (string) $r->get_param( 'zone' ) );
		if ( '' === $zone ) {
			return new WP_Error( 'zdz_clock_zone', __( 'That is not a time zone.', 'zorderz' ), array( 'status' => 400 ) );
		}
		ZDZ_Business_Profile::share_timezone( $zone );
		if ( '' !== self::typed( 'locale.timezone' ) ) {
			ZDZ_Business_Profile::set( array( 'locale' => array( 'timezone' => $zone ) ), 'setup' );   // the profile's own would go before it
		}
		return self::answer( array( 'zone' => $zone, 'name' => self::zone_name( $zone ) ) );
	}

	public static function rest_price( WP_REST_Request $r ) {
		$price = self::amount( $r->get_param( 'price' ) );
		if ( null === $price ) {
			return new WP_Error( 'zdz_setup_price', __( 'Type a price, like 150.', 'zorderz' ) . ZDZ_Business_Profile::type_it_like(), array( 'status' => 400, 'field' => 'price' ) );
		}
		$row = self::save_price( (string) $r->get_param( 'name' ), $price, (string) $r->get_param( 'id' ) );
		return is_wp_error( $row ) ? $row : self::answer( array( 'row' => $row, 'prices' => self::prices() ) );
	}

	public static function rest_remove( WP_REST_Request $r ) {
		self::remove_price( (string) $r->get_param( 'id' ) );   // gone already is gone
		return self::answer( array( 'prices' => self::prices() ) );
	}

	public static function rest_keep( WP_REST_Request $r ) {
		return self::answer( array( 'kept' => self::keep( (array) $r->get_param( 'list' ) ) + self::usual( (array) $r->get_param( 'usual' ) ) ) );
	}

	/** One more way to pay, beside those that stand on the papers already: it was just used. */
	public static function rest_pay_add( WP_REST_Request $r ) {
		$way  = $r->get_param( 'way' );
		$way  = is_scalar( $way ) ? mb_substr( trim( sanitize_text_field( (string) $way ) ), 0, 40 ) : '';
		$ways = self::ways();
		if ( '' !== $way && count( $ways ) < 10 && ! in_array( mb_strtolower( $way ), array_map( 'mb_strtolower', $ways ), true ) ) {
			$ways[] = $way;
			ZDZ_Business_Profile::set( array( 'documents' => array( 'payment_methods' => $ways ) ), 'setup' );
		}
		return self::answer( array( 'pay' => self::ways() ) );
	}

	/** The first tax this business charges, as somebody typed it on an estimate. A list that is there is kept in the Business Profile, and not changed here. */
	public static function rest_tax( WP_REST_Request $r ) {
		if ( ZDZ_Business_Profile_Paper::rates() ) {
			return new WP_Error( 'zdz_setup_tax_there', __( 'You charge a tax already. Change it in the Business Profile, under "On your paper".', 'zorderz' ), array( 'status' => 409 ) );
		}
		$is = ZDZ_Business_Profile_Paper::check_rates( array( array( 'name' => $r->get_param( 'name' ), 'percent' => $r->get_param( 'percent' ), 'usual' => true ) ) );
		if ( '' !== $is['why'] || ! $is['rows'] ) {
			return new WP_Error( 'zdz_setup_tax', '' !== $is['why'] ? $is['why'] : __( 'Type a percent, like 8.', 'zorderz' ), array( 'status' => 400 ) );
		}
		ZDZ_Business_Profile::set( array( 'tax' => array( 'rates' => $is['rows'] ) ), 'setup' );
		return self::answer( array( 'tax' => $is['rows'][0] ) );
	}

	/** A picture for the paper and the sign-in page, kept in WordPress's own media library. */
	public static function rest_logo( WP_REST_Request $r ) {
		$url = self::keep_logo( $r->get_file_params()['logo'] ?? null );
		return is_wp_error( $url ) ? $url : self::answer( array( 'logo' => $url ) );
	}

	/** @param ?array $f as PHP has an uploaded file: { tmp_name, error } @return string|WP_Error its address */
	private static function keep_logo( $f ) {
		if ( ! is_array( $f ) || UPLOAD_ERR_OK !== (int) ( $f['error'] ?? 1 ) || ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'zdz_setup_logo', __( 'The picture did not arrive. It may be too large. Try a smaller one.', 'zorderz' ), array( 'status' => 400 ) );
		}
		$is = @getimagesize( (string) $f['tmp_name'] );   // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- "no" is an answer
		if ( ! $is || ! in_array( (int) $is[2], array( IMAGETYPE_PNG, IMAGETYPE_JPEG ), true ) || $is[0] < 1 || $is[1] < 1 ) {
			return new WP_Error( 'zdz_setup_logo', __( 'That is not a picture Zorderz can use. Choose a PNG or a JPEG.', 'zorderz' ), array( 'status' => 400 ) );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		// Kept as every picture of the app is: no page of its own, and a name nobody guesses. ZDZ_File_Door lets everybody see the one the profile names.
		$f['name'] = 'logo-' . bin2hex( random_bytes( 16 ) ) . image_type_to_extension( (int) $is[2] );
		$id        = media_handle_sideload( $f, 0, __( 'Logo', 'zorderz' ), array( 'post_status' => 'private' ) );
		$url       = is_wp_error( $id ) ? '' : (string) wp_get_attachment_url( $id );
		if ( '' === $url ) {
			error_log( 'Zorderz setup, the logo: ' . ( is_wp_error( $id ) ? $id->get_error_message() : 'no address' ) );
			return new WP_Error( 'zdz_setup_logo', __( 'The picture could not be kept. Try again, or another one.', 'zorderz' ), array( 'status' => 500 ) );
		}
		$now = @getimagesize( (string) get_attached_file( $id ) );   // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- WordPress turns a photo that was taken sideways
		$is  = $now && $now[1] > 0 ? $now : $is;
		// Paper asks for the wide one first. So the new one takes its place, whatever its own shape; one that came from here before goes.
		$shape = ( $is[0] / $is[1] ) >= 1.3 ? 'wide' : 'square';
		$other = 'wide' === $shape ? 'square' : 'wide';
		$there = self::typed( "brand.logo.$other.dark" );
		$set   = array( $shape => array( 'dark' => $url ) );
		if ( 1 === preg_match( '#/logo-[0-9a-f]{32}(?:-\w+)?\.\w+$#', $there ) ) {
			$set[ $other ] = array( 'dark' => '' );
		}
		if ( 'wide' === $other && ( '' !== self::typed( 'brand.logo.wide.light' ) || ( '' !== $there && ! isset( $set[ $other ] ) ) ) ) {
			$set = array( 'wide' => array( 'dark' => $url ) );   // one from the Business Profile stands there, or a pale one that would be next
		}
		ZDZ_Business_Profile::set( array( 'brand' => array( 'logo' => $set ) ), 'setup' );
		return $url;
	}

	/* ------------------------------------------------------------------ taken along, and brought in (ZDZ_Setup_File) */

	/** The ways to pay, the tax, and the whole rows of the prices, as a setup file has them. */
	public static function for_file(): array {
		$items   = array();
		$schemes = array();
		$rows    = self::price_count() > 0 ? ZDZ_Item_Engine::stored() : array( 'items' => array(), 'schemes' => array() );
		$by      = array_column( $rows['schemes'], null, 'id' );
		foreach ( $rows['items'] as $item ) {
			$s = $by[ (string) $item['pricing_scheme_id'] ] ?? null;
			if ( $s && in_array( (string) $s['method'], array( 'per_unit', 'flat' ), true ) ) {
				$items[]                         = $item;
				$schemes[ (string) $s['id'] ]    = $s;
			}
		}
		return array( 'ways' => self::ways(), 'tax' => class_exists( 'ZDZ_Business_Profile_Paper' ) ? array_values( (array) ZDZ_Business_Profile_Paper::rates() ) : array(), 'tables' => $items ? array( 'zdz_pricing_schemes' => array_values( $schemes ), 'zdz_items' => $items ) : new stdClass() );
	}

	/**
	 * What a file brought (ZDZ_Setup_File::understand()), through the same doors as if somebody typed it here.
	 *
	 * @return string[] what was left out, in words
	 */
	public static function from_file( array $in, int $uid ): array {
		$left = array();
		foreach ( $in['fields'] as $k => $v ) {   // one by one: a phone that does not pass takes nothing else with it
			$one = new WP_REST_Request( 'POST' );
			$one->set_param( $k, $v );
			$ok = self::put( $one, array( $k => ZDZ_Setup_File::FIELDS[ $k ] ) );
			if ( is_wp_error( $ok ) ) {
				$left[] = $v;
			}
		}
		$r = new WP_REST_Request( 'POST' );
		if ( $in['ways'] ) {
			$r->set_param( 'ways', array_merge( self::ways(), $in['ways'] ) );
			$r->set_param( 'due', $in['due'] );
			self::rest_pay( $r );
		} elseif ( null !== $in['due'] && null !== self::due() ) {
			update_option( ZDZ_Setup_File::DUE, (string) $in['due'] );
		}
		if ( $in['tax'] && class_exists( 'ZDZ_Business_Profile_Paper' ) && ! ZDZ_Business_Profile_Paper::rates() ) {
			$is = ZDZ_Business_Profile_Paper::check_rates( $in['tax'] );
			if ( '' === $is['why'] && $is['rows'] ) {
				ZDZ_Business_Profile::set( array( 'tax' => array( 'rates' => $is['rows'] ) ), 'setup' );
			}
		}
		if ( '' !== $in['zone'] && ZDZ_Site_Clock::unset_yet() && '' !== ZDZ_Business_Profile::known_timezone( $in['zone'] ) ) {
			ZDZ_Business_Profile::share_timezone( ZDZ_Business_Profile::known_timezone( $in['zone'] ) );
		}
		foreach ( $in['prices'] as $p ) {
			$row = self::save_price( $p['name'], (float) $p['price'] );
			if ( is_wp_error( $row ) ) {
				$left[] = $p['name'];
			}
		}
		if ( '' !== $in['first'] ) {
			self::call_me( $uid, $in['first'] );
		}
		if ( '' !== $in['logo'] ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			$tmp = wp_tempnam( 'zdz-logo' );
			$raw = base64_decode( substr( $in['logo'], (int) strpos( $in['logo'], ',' ) + 1 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- a picture inside a text file; keep_logo() looks at what it is
			if ( ! $tmp || false === $raw || strlen( $raw ) > ZDZ_Setup_File::LOGO || false === file_put_contents( $tmp, $raw ) || is_wp_error( self::keep_logo( array( 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen( $raw ) ) ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- a temporary file
				$left[] = __( 'the logo', 'zorderz' );
			}
			if ( $tmp && is_file( $tmp ) ) {
				wp_delete_file( $tmp );
			}
		}
		return $left;
	}

	/** What Zorderz calls the person: their own first name, and on lists too while the account has only the name it signs in with. */
	public static function call_me( int $uid, string $first ): void {
		$first = mb_substr( trim( sanitize_text_field( $first ) ), 0, 60 );
		$u     = get_userdata( $uid );
		if ( ! $u || '' === $first || $first === (string) $u->first_name ) {
			return;
		}
		$set = array( 'ID' => $uid, 'first_name' => $first );
		if ( $u->display_name === $u->user_login || $u->display_name === (string) $u->first_name ) {
			$set['display_name'] = $first;
		}
		wp_update_user( $set );
	}
}
