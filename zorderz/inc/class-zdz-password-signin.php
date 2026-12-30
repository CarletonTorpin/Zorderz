<?php
/**
 * ZDZ_Password_Signin: a password as the second way in, for when the emailed code does not come.
 *
 * The code by email stays the first way: nothing to remember, nothing to lose. But it needs a site that can send email and
 * a mailbox that works, and somebody who works alone has nobody to read them a one-time code. This is that second way.
 *
 *   ON OR OFF    option zdz_second_way_in: '1' on, off as it ships. "Just me" on a new home screen turns it on
 *                (ZDZ_Home_Start), and Zorderz → Settings does.
 *   WHO          everybody who may have a sign-in route at all (ZDZ_Signin_Routes::gets_routes): never the shared device,
 *                never an account in Privacy View.
 *   STRONG ONLY  weakness() says what is wrong with a password, in words. The rule follows NIST SP 800-63B-4 for a password
 *                that is the only thing asked for: at least 15 characters, checked against what is commonly used, and no
 *                rules about symbols or capitals, which make passwords harder to remember and no harder to guess. It is
 *                asked where a password is set here, on WordPress's own profile and reset pages while this is on, and again
 *                at every sign-in, so an old short one does not open this door.
 *   MADE FOR YOU suggest() puts five random words together: easy to type on a phone, and nobody's name or birthday.
 *   GUESSING     wrong tries are counted for the address that was typed (whether or not it has an account) from one connection,
 *                for the connection, and for the address from everywhere. Ten in fifteen minutes and this door rests for that
 *                connection: a stranger's guesses do not shut it for its owner. A hundred from everywhere and it rests for
 *                everybody; the emailed code is a different door and stays open. Every refusal reads the same and takes about as long. A try is
 *                counted before the password is weighed and taken back when it was right: a hundred sent in one moment are
 *                a hundred tries, not one.
 *
 * A new password is told to the person by email (WordPress's own notice) and ends their other sign-ins.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Password_Signin {

	const OPTION   = 'zdz_second_way_in';
	const META     = 'zdz_password_set';      // when the person set one here
	const MIN      = 15;
	const MAX      = 128;
	const TRIES    = 10;                      // wrong ones for one address from one connection ...
	const ALL      = 100;                     // ... and from everywhere (the most NIST SP 800-63B allows one account) ...
	const WINDOW_S = 900;                     // ... in this long
	const IP_TRIES = 40;                      // and from one connection: an office signs in from one

	/** What the most used passwords are made of. One of these plus little else is not a password. */
	const COMMON = array( '1qaz', '2wsx', '3edc', '4rfv', '5tgb', 'zaq1', 'xsw2', 'cde3', 'vfr4', 'zaq', 'wsx', 'edc', 'rfv', 'tgb', 'qaz', '1q2w', '3e4r', '5t6y', '7u8i', '9o0p', 'q1w2', 'e3r4', 't5y6', 'u7i8', 'qwer', 'asdf', 'zxcv', 'qwe', 'asd', 'zxc', 'thequickbrownfox', 'thisismy', 'thisisa', 'ihate', 'maythe4thbewithyou', 'maytheforcebewithyou', 'tobeornottobe', 'somuch', 'password', 'passwort', 'passw0rd', 'qwertyuiop', 'qwerty', 'asdfghjkl', 'zxcvbnm', 'letmein', 'welcome', 'iloveyou', 'admin', 'administrator', 'master', 'monkey', 'dragon', 'football', 'baseball', 'basketball', 'sunshine', 'princess', 'superman', 'batman', 'trustno', 'shadow', 'michael', 'jennifer', 'charlie', 'whatever', 'freedom', 'secret', 'login', 'access', 'hello', 'test', 'changeme', 'business', 'company', 'zorderz', 'wordpress', 'summer', 'winter', 'spring', 'autumn', 'january', 'february', 'march', 'april', 'june', 'july', 'august', 'september', 'october', 'november', 'december', 'correcthorsebatterystaple' );

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'user_profile_update_errors', array( __CLASS__, 'check_profile' ), 10, 3 );
		add_action( 'validate_password_reset', array( __CLASS__, 'check_reset' ), 10, 2 );
		add_filter( ZDZ_Home_Start::DAY, array( __CLASS__, 'step' ), 8, 2 );
		add_action( 'admin_init', array( __CLASS__, 'register_setting' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'row' ) );
	}

	/** Is this door open here? */
	public static function on(): bool {
		return '1' === (string) get_option( self::OPTION, '0' );
	}

	/** May this account come in by it? */
	public static function may( int $uid ): bool {
		return self::on() && $uid > 0 && class_exists( 'ZDZ_Signin_Routes' ) && ZDZ_Signin_Routes::gets_routes( $uid );
	}

	/** Has this person set one that opens it? */
	public static function has( int $uid ): bool {
		return (int) get_user_meta( $uid, self::META, true ) > 0;
	}

	/* ------------------------------------------------------------------ its row on Zorderz → Settings */

	public static function register_setting(): void {
		register_setting( 'zdz_core_settings_group', self::OPTION, array(
			'type'              => 'string',
			'default'           => '0',
			'sanitize_callback' => static function ( $v ) { return in_array( $v, array( '1', 1, true, 'on' ), true ) ? '1' : '0'; },
		) );
	}

	public static function row(): void {
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Sign in with a password', 'zorderz' ); ?></th>
			<td>
				<label><input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>" value="0"><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>" value="1" <?php checked( self::on() ); ?>> <?php esc_html_e( 'Let people sign in with a strong password when the emailed code does not come', 'zorderz' ); ?></label>
				<p class="description"><?php
					/* translators: %d: how many characters */
					echo esc_html( sprintf( __( 'The code by email stays the first way in. Each person sets a password in the app, under Settings: %d characters or more, and never one that is easy to guess. The shared device and accounts in Privacy View get none.', 'zorderz' ), self::MIN ) ); ?></p>
			</td>
		</tr>
		<?php
	}

	/* ------------------------------------------------------------------ strong or not */

	/**
	 * What is wrong with this password, in words for the person, or '' when it is strong enough. PURE.
	 *
	 * @param string[] $known what a stranger can know: the person's names and email, the business's name
	 */
	public static function weakness( string $pw, array $known = array() ): string {
		$n = mb_strlen( $pw );
		if ( $n < self::MIN ) {
			/* translators: %d: how many characters a password needs at least */
			return sprintf( __( 'Make it %d characters or more. A few words in a row are easy to remember.', 'zorderz' ), self::MIN );
		}
		if ( $n > self::MAX ) {
			/* translators: %d: how many characters a password may have */
			return sprintf( __( 'Make it %d characters or fewer.', 'zorderz' ), self::MAX );
		}
		$easy = __( 'That one is easy to guess. Use a few words that do not belong together.', 'zorderz' );
		// Looked at twice: as it is, and with the usual swaps undone ("P@ssw0rd" is "password").
		foreach ( array( false, true ) as $undo ) {
			$as   = static function ( string $s ) use ( $undo ): string { return self::plain( $s, $undo ); };
			$all  = $as( $pw );
			if ( count( array_unique( mb_str_split( $all ) ) ) < 6 || preg_match( '/^(.{1,12}?)\1+.{0,7}$/u', $all ) ) {
				return $easy;   // "aaaaaaaaaaaaaaa", "abcabcabcabcabc"
			}
			$left = $all;
			foreach ( self::words_of( $known, $undo ) as $w ) {
				$left = str_replace( $w, '', $left );
			}
			if ( $left !== $all && self::holds( $left ) < 8 ) {
				return __( 'That is mostly your name, your email, or your business. Use words that nobody would connect with you.', 'zorderz' );
			}
			foreach ( self::by_length( self::COMMON ) as $w ) {
				$left = str_replace( $as( $w ), '', $left );
			}
			if ( self::holds( $left ) < 8 ) {
				return $easy;
			}
		}
		return '';
	}

	/** How much is left that somebody would have to guess: the characters, a run of neighbors ("12345", "edcba", "4567") counted as two. */
	private static function holds( string $s ): int {
		$c = '' === $s ? array() : mb_str_split( $s );
		$n = 0;
		$r = 0;   // how many steps of the same size stand in a row
		$d = null;
		for ( $i = 0, $m = count( $c ); $i < $m; $i++ ) {
			$step = $i > 0 ? mb_ord( $c[ $i ] ) - mb_ord( $c[ $i - 1 ] ) : null;
			$r    = null !== $step && abs( $step ) <= 1 && $step === $d ? $r + 1 : 0;
			$d    = $step;
			$n   += $r > 0 ? 0 : 1;
		}
		return $n;
	}

	/** Lower case, without the marks that only stand between words; $undo: and letters for the signs people put in their place. */
	private static function plain( string $s, bool $undo ): string {
		$s = $undo ? strtr( $s, array( '@' => 'a', '4' => 'a', '3' => 'e', '1' => 'i', '!' => 'i', '0' => 'o', '$' => 's', '5' => 's', '7' => 't' ) ) : $s;
		return (string) preg_replace( '/[\s\-_.,\']+/u', '', mb_strtolower( $s ) );
	}

	/** @return string[] the words of what is known, four letters or more, the longest first */
	private static function words_of( array $known, bool $undo ): array {
		$out = array();
		foreach ( $known as $k ) {
			foreach ( array_merge( array( (string) $k ), (array) preg_split( '/[^\p{L}\p{N}]+/u', (string) $k ) ) as $w ) {
				$w = self::plain( (string) $w, $undo );
				if ( mb_strlen( $w ) >= 4 ) {
					$out[] = $w;
				}
			}
		}
		return self::by_length( array_unique( $out ) );
	}

	private static function by_length( array $words ): array {
		usort( $words, static function ( $a, $b ) { return mb_strlen( $b ) <=> mb_strlen( $a ); } );
		return $words;
	}

	/** What a stranger can know about this account. */
	public static function known( $user ): array {
		$out = array( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::name() : get_bloginfo( 'name' ), (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$out[] = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'identity.industry', '' ) : '';   // what it does: the first word a stranger tries
		foreach ( array( 'user_login', 'user_email', 'display_name', 'first_name', 'last_name', 'nickname' ) as $k ) {
			$out[] = is_object( $user ) ? (string) ( $user->$k ?? '' ) : '';
		}
		return array_values( array_filter( $out ) );
	}

	/** Five random words of about 256: 8 bits each, 40 in all, which ten tries in fifteen minutes never get through. */
	public static function suggest(): string {
		$words = self::words();
		do {
			$pick = array();
			while ( count( $pick ) < 5 ) {
				$pick[ random_int( 0, count( $words ) - 1 ) ] = true;
			}
			$pw = implode( ' ', array_map( static function ( $i ) use ( $words ) { return $words[ $i ]; }, array_keys( $pick ) ) );
		} while ( mb_strlen( $pw ) < self::MIN );
		return $pw;
	}

	/** Short, plain, everyday words, none that sounds like another. */
	public static function words(): array {
		return explode( ' ', 'acorn alley amber anchor apple apron arrow attic autumn badge bagel bamboo banjo barn basil basket beach bead bench berry bike birch biscuit blanket blossom boat bonnet book boot bottle bowl branch brass bread brick bridge broom brush bucket bugle butter button cabin cactus candle canoe canvas carrot cedar cello chain chalk cherry chess chest circle clay cliff clock clover coat cobble cocoa comet compass copper coral corner cotton cradle crane cricket crown cub cushion daisy denim desert dinner dock dolphin donkey door dove drum duck eagle easel echo elbow elm emerald engine fabric falcon fern fiddle finch flag flute fog forest fox frost garden garlic gate ginger glove goose grape gravel guitar hammer harbor hat hazel hedge heron hill honey hoop horn igloo indigo iris iron island ivory ivy jacket jam jar jelly jigsaw kayak kettle kite kitten ladder lagoon lantern lark laurel lemon lily linen lizard locket lotus magnet mango maple marble marsh meadow melon mint mirror mitten moon moss mountain muffin napkin nectar needle nest nickel noodle nutmeg oak oar oat ocean olive onion orbit orchard otter owl paddle paper parrot parsley pasture peach pebble pencil pepper piano picnic pigeon pillow pine planet plum pocket pond poplar pottery prairie puddle pumpkin quail quarry quilt rabbit radish raft rain raven ribbon river robin rocket rope saddle sail salad salmon sand scarf shell shovel silver slate snow soap socket spoon spruce squash stable star stone straw stream sugar swan table teapot thimble thunder tiger timber toast tomato trail tulip tunnel turtle umbrella valley velvet violin wagon walnut whistle' );
	}

	/* ------------------------------------------------------------------ WordPress's own pages, while this is on */

	/** Profile and Add User. */
	public static function check_profile( $errors, $update, $user ): void {
		if ( ! self::on() || empty( $user->user_pass ) || ! ( $errors instanceof WP_Error ) ) {
			return;
		}
		$why = self::weakness( (string) wp_unslash( $user->user_pass ), self::known( $user ) );
		if ( '' !== $why ) {
			$errors->add( 'zdz_weak_password', esc_html( $why ), array( 'form-field' => 'pass1' ) );
		} elseif ( $update && ! empty( $user->ID ) && ! $errors->has_errors() ) {
			update_user_meta( (int) $user->ID, self::META, time() );
		}
	}

	/** "Lost your password?". */
	public static function check_reset( $errors, $user ): void {
		$pw = isset( $_POST['pass1'] ) ? (string) wp_unslash( $_POST['pass1'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WordPress checked the reset key; a password is never changed by cleaning it, and it is only weighed here
		if ( ! self::on() || '' === $pw || ! ( $errors instanceof WP_Error ) || ! ( $user instanceof WP_User ) ) {
			return;
		}
		$why = self::weakness( $pw, self::known( $user ) );
		if ( '' !== $why ) {
			$errors->add( 'zdz_weak_password', esc_html( $why ) );
		} elseif ( ! $errors->has_errors() ) {
			update_user_meta( (int) $user->ID, self::META, time() );
		}
	}

	/* ------------------------------------------------------------------ its addresses */

	public static function routes(): void {
		$own = static function () { return is_user_logged_in() && self::may( (int) get_current_user_id() ) && ZDZ_Signin_Routes::acting_ok( (int) get_current_user_id() ); };
		register_rest_route( ZDZ_REST_NS, '/password/sign-in', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'rest_sign_in' ),
			'permission_callback' => '__return_true',   // sentinel:allow the sign-in door itself: nobody is signed in yet; tries are counted and only the app's own page is heard
		) );
		register_rest_route( ZDZ_REST_NS, '/password/suggest', array(
			'methods'             => 'POST',
			'callback'            => static function () { return self::unkept( array( 'password' => self::suggest() ) ); },
			'permission_callback' => $own,
		) );
		register_rest_route( ZDZ_REST_NS, '/password/set', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'rest_set' ),
			'permission_callback' => $own,
		) );
	}

	private static function unkept( array $data ) {
		$res = rest_ensure_response( $data );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	private static function count_key( string $of ): string {
		return 'zdz_pw_miss_' . md5( $of . '|' . wp_salt( 'nonce' ) );
	}

	/** Counts one more, unless there are $max already: is this try allowed? One request after the other. */
	private static function count_one( string $key, int $max ): bool {
		return (bool) ZDZ_One_At_A_Time::with( $key, static function () use ( $key, $max ) {
			$n = (int) get_transient( $key );
			return $n < $max && set_transient( $key, $n + 1, self::WINDOW_S );
		}, false );
	}

	/** Takes one back: it was right. */
	private static function uncount( string $key ): void {
		ZDZ_One_At_A_Time::with( $key, static function () use ( $key ) {
			wp_cache_delete( '_transient_' . $key, 'options' );   // others counted while this one was weighed: the row, not what this request remembers
			$n = (int) get_transient( $key );
			return $n > 1 ? set_transient( $key, $n - 1, self::WINDOW_S ) : delete_transient( $key );
		} );
	}

	private static function connection(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';   // the connection's own, never a header the caller writes
		return (string) apply_filters( 'zdz_magic_link_rate_limit_ip', $ip );
	}

	/** The password as WordPress keeps it: without a space before or after, which a phone's keyboard likes to add. */
	private static function typed( WP_REST_Request $r ): string {
		$pw = $r->get_param( 'password' );
		return is_string( $pw ) ? trim( $pw ) : '';
	}

	/** Does the page that asks stand on this host? A browser names it; WordPress itself lets a script of any site ask with cookies. */
	private static function from_here( WP_REST_Request $r ): bool {
		$at = static function ( $url ): string { return strtolower( wp_parse_url( (string) $url, PHP_URL_HOST ) . ':' . wp_parse_url( (string) $url, PHP_URL_PORT ) ); };
		$o  = (string) $r->get_header( 'origin' );
		return '' === $o || in_array( $at( $o ), array( $at( home_url() ), $at( site_url() ) ), true );
	}

	/** The one answer to every wrong try. */
	private static function wrong() {
		return new WP_Error( 'wrong', __( 'That email and password do not go together. Check both, or ask for a code instead.', 'zorderz' ), array( 'status' => 401 ) );
	}

	/** { email, password } */
	public static function rest_sign_in( WP_REST_Request $r ) {
		if ( ! self::on() ) {
			return new WP_Error( 'off', __( 'Signing in with a password is not turned on here. Ask for a code.', 'zorderz' ), array( 'status' => 403 ) );
		}
		if ( ! $r->is_json_content_type() || ! self::from_here( $r ) ) {   // the app's own page sends JSON; a form on somebody else's page cannot, so nobody is signed in to another's account without knowing
			return new WP_Error( 'incomplete', __( 'Enter your email and your password.', 'zorderz' ), array( 'status' => 400 ) );
		}
		$email = $r->get_param( 'email' );
		$email = is_string( $email ) ? strtolower( trim( $email ) ) : '';
		$pw    = self::typed( $r );
		if ( ! is_email( $email ) || '' === $pw || strlen( $pw ) > 4 * self::MAX ) {
			return new WP_Error( 'incomplete', __( 'Enter your email and your password.', 'zorderz' ), array( 'status' => 400 ) );
		}
		$for  = self::count_key( 'to:' . $email . '|' . self::connection() );   // a stranger's tries shut it for the stranger
		$all  = self::count_key( 'all:' . $email );                             // and many strangers' for everybody
		$from = self::count_key( 'ip:' . self::connection() );
		if ( ! self::count_one( $from, self::IP_TRIES ) || ! self::count_one( $for, self::TRIES ) || ! self::count_one( $all, self::ALL ) ) {
			return new WP_Error( 'rest', __( 'Too many tries. Wait 15 minutes, or ask for a code instead.', 'zorderz' ), array( 'status' => 429 ) );
		}
		$user  = class_exists( 'ZDZ_Magic_Link_Bridge' ) ? ZDZ_Magic_Link_Bridge::resolve_login_user( $email ) : get_user_by( 'email', $email ); // sentinel:allow the typed address only names whose password the typed one is weighed against; nobody is signed in by the address
		$right = false;
		foreach ( self::as_kept( $pw ) as $form ) {
			$right = ( $user instanceof WP_User ? wp_check_password( $form, $user->user_pass, $user->ID ) : self::take_as_long( $form ) ) || $right;   // both, whoever it is: the time tells nothing
			if ( $user instanceof WP_User && function_exists( 'wp_password_needs_rehash' ) && wp_password_needs_rehash( $user->user_pass, $user->ID ) ) {
				self::take_as_long( $form );   // one kept from before WordPress 6.8 is weighed in half the time
			}
		}
		if ( ! $right || ! ( $user instanceof WP_User ) || ! self::may( (int) $user->ID ) || is_wp_error( apply_filters( 'wp_authenticate_user', $user, $pw ) ) || ( is_multisite() && is_wp_error( wp_authenticate_spam_check( $user ) ) ) ) {   // the last two: whom WordPress or a plugin keeps out, this door does too
			return self::wrong();
		}
		self::uncount( $from );
		if ( '' !== self::weakness( $pw, self::known( $user ) ) ) {
			return new WP_Error( 'weak', __( 'That password is too easy to guess to open this app. Ask for a code, then set a stronger one in Settings.', 'zorderz' ), array( 'status' => 403 ) );
		}
		delete_transient( $for );
		self::uncount( $all );
		wp_clear_auth_cookie();
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, true, is_ssl() );
		do_action( 'wp_login', $user->user_login, $user );   // as WordPress says it: the audit log and the apps listen
		ZDZ_Signin_Routes::after_sign_in( $user, array( 'kind' => 'password' ) );
		return self::unkept( array(
			'success'  => true,
			'redirect' => class_exists( 'ZDZ_Login_Next' ) ? ZDZ_Login_Next::url_or( home_url( '/' ) ) : home_url( '/' ),
		) );
	}

	/**
	 * WordPress's own pages keep a password as PHP's old "magic quotes" hand it to them: with a backslash before ' and " and \,
	 * and wp-login.php weighs it so. One that was set there has that form; one that a program set may have the plain one.
	 *
	 * @return string[]
	 */
	private static function as_kept( string $pw ): array {
		return array_values( array_unique( array( (string) wp_slash( $pw ), $pw ) ) );
	}

	/** An address without an account costs the same work, so the time an answer takes tells nothing. */
	private static function take_as_long( string $pw ): bool {
		$other = (string) get_transient( 'zdz_pw_nobody' );
		if ( '' === $other ) {
			$other = wp_hash_password( wp_generate_password( 32, true, true ) );
			set_transient( 'zdz_pw_nobody', $other, MONTH_IN_SECONDS );
		}
		wp_check_password( $pw, $other );
		return false;
	}

	/** { password }: the signed-in person's own. */
	public static function rest_set( WP_REST_Request $r ) {
		$uid  = (int) get_current_user_id();
		$user = get_userdata( $uid );
		$pw   = self::typed( $r );
		$why  = self::weakness( $pw, self::known( $user ) );
		if ( '' !== $why ) {
			return new WP_Error( 'weak', $why, array( 'status' => 400 ) );
		}
		$done = wp_update_user( array( 'ID' => $uid, 'user_pass' => (string) wp_slash( $pw ) ) );   // as WordPress's own page keeps it (as_kept()), so that it opens both doors; tells the person by email, and gives this device a new sign-in
		if ( is_wp_error( $done ) ) {
			return new WP_Error( 'not_set', __( 'The password was not saved. Try again.', 'zorderz' ), array( 'status' => 500 ) );
		}
		update_user_meta( $uid, self::META, time() );
		return self::unkept( array( 'success' => true ) );
	}

	/* ------------------------------------------------------------------ the page */

	/** For the app's Settings (zdzData.password), or null: no such section. */
	public static function for_js( int $uid ): ?array {
		if ( ! self::may( $uid ) || ! ZDZ_Signin_Routes::acting_ok( $uid ) ) {
			return null;
		}
		return array(
			'has'  => self::has( $uid ),
			'min'  => self::MIN,
			'email' => (string) ( get_userdata( $uid )->user_email ?? '' ),
			'url'  => esc_url_raw( rest_url( ZDZ_REST_NS . '/password' ) ),
			'text' => array(
				'title'   => __( 'Password', 'zorderz' ),
				'why'     => __( 'You sign in with a code from your email. A password gets you in when email is down.', 'zorderz' ),
				'set'     => __( 'Set a password', 'zorderz' ),
				'change'  => __( 'Change the password', 'zorderz' ),
				'isSet'   => __( 'A password is set.', 'zorderz' ),
				'box'     => __( 'New password', 'zorderz' ),
				/* translators: %d: how many characters */
				'rule'    => __( '%d characters or more. A few words in a row work well.', 'zorderz' ),
				'make'    => __( 'Make one for me', 'zorderz' ),
				'keep'    => __( 'Write it down or save it in your phone before you go on.', 'zorderz' ),
				'show'    => __( 'Show', 'zorderz' ),
				'hide'    => __( 'Hide', 'zorderz' ),
				'save'    => __( 'Save the password', 'zorderz' ),
				'cancel'  => __( 'Cancel', 'zorderz' ),
				'saved'   => __( 'Password saved', 'zorderz' ),
			),
		);
	}

	/** A first step of the day on home: until there is a second way in. */
	public static function step( $day, $uid = 0 ) {
		if ( is_array( $day ) && self::may( (int) $uid ) ) {
			$day['steps'][] = array(
				'key'      => 'password',
				'label'    => __( 'Set a password, in case email is down', 'zorderz' ),
				'done'     => self::has( (int) $uid ),
				'settings' => 'settings-password',
				'order'    => 40,
			);
		}
		return $day;
	}
}
