<?php
/**
 * ZDZ_Visitor_Door — what WordPress itself tells somebody who is not signed in.
 *
 * WordPress is built to publish. Several of its own pages hand a stranger the site's files, its people, and its pages, and
 * they answer before, or without, the sign-in page this theme puts in front of everything (functions.php, "Access
 * Control"; a request that asks for JSON walks past that page):
 *
 *   /wp-json/wp/v2/…                   every stored file with its address, everybody who wrote a page or a comment, and
 *                                      the pages' text
 *   /wp-json/oembed/1.0/…              the title, the writer, or the file behind a link to it
 *   /?attachment_id=<n>, /?p=<n>, /<title>/, a renamed file's old name     on to the file's own address
 *   /author/<name>/, /?author=<n>      the person's name, in the page's title
 *   the feeds                          a file by its number or its name, the writers, and the address of whatever has a
 *                                      comment on it; wp-signup.php and wp-activate.php print them too, and never get to
 *                                      the sign-in page
 *   /wp-trackback.php?/<n>             the address of ANY item by its number: where an app gives its item a secret link as
 *                                      its address, that link
 *   /wp-comments-post.php              a comment is answered with the address of the page it was left on
 *   the sitemap                        the pages, and the writers again
 *
 * ONE RULE FOR ALL OF THEM, AND FOR THE SIGN-IN PAGE. What the business shows to visitors is one decision, open():
 *
 *   'pages'   the published pages and posts. No, until the business says so: Zorderz → Business Profile → Web, "Pages for
 *             visitors" (web.public_pages). Then a visitor's browser opens them, and the feeds, the sitemap, the embed
 *             data and the REST lists tell of them. The home address stays the app's sign-in page.
 *   'files'   the media items: their list, their pages, their numbers. No.
 *   'people'  who wrote a page or a comment: their list, their pages, their feeds, and leaving a comment. No.
 *
 * A site that wants more says so with the filter zdz_visitors_may_see( false, 'pages' | 'files' | 'people', $post ). It can
 * only open; $post is the item asked about, or null for a whole list, so a site can also open one page. What is no public
 * type of WordPress (a receipt, a bug report, anything an app keeps), a draft, and a private item are told to no visitor,
 * whatever is open.
 *
 * What WordPress FOUND decides, not how it was asked: a file asked for by a type and a name, or past its last page, is not
 * called an attachment by WordPress and is still printed.
 *
 * Whoever is signed in gets what WordPress gives them; the apps have rules of their own, and an account in Privacy View
 * has ZDZ_Privacy_View. Two things are the same for everybody: the trackback page is closed, and the sitemap, which is
 * written for strangers. To REST a sign-in cookie alone is a visitor; with the page's nonce, as every app asks, it is
 * somebody signed in. The links customers are sent (a receipt, an estimate, an agreement, a payment, a shared document)
 * have pages of their own and are not touched; neither is a file's own address, so a logo shows as before (who may open
 * one, where the business's server asks: ZDZ_File_Door).
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Visitor_Door {

	/** WordPress' own REST lists, all of them and whatever a later WordPress adds, and what it tells other sites about a link. */
	const LISTS = '#^/*(wp/+v2|oembed/+1\.0)(?![\w-])/*([^/\s]*)#i';

	/** Pages of the sign-in itself: always a visitor's to open. */
	const OWN = array( 'login', 'register' );

	/** This request was told that there is nothing: it is not sent on to another page either. */
	private static $nothing = false;

	public static function boot(): void {
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'lists' ), 1, 3 );       // after ZDZ_Privacy_View (0)
		add_action( 'parse_request', array( __CLASS__, 'no_trackbacks' ) );         // wp-trackback.php never gets to template_redirect
		add_action( 'wp', array( __CLASS__, 'pages' ), 0 );                         // the query has run, nothing is printed yet: every road passes here
		add_filter( 'redirect_canonical', array( __CLASS__, 'the_same_page_only' ), PHP_INT_MAX, 2 );
		add_filter( 'do_redirect_guess_404_permalink', array( __CLASS__, 'no_guessing' ) );
		add_filter( 'old_slug_redirect_post_id', array( __CLASS__, 'old_name' ) );
		add_filter( 'comments_open', array( __CLASS__, 'may_comment' ), 10, 2 );
		add_filter( 'pings_open', array( __CLASS__, 'may_comment' ), 10, 2 );
		add_filter( 'xmlrpc_methods', array( __CLASS__, 'no_pings' ) );
		add_filter( 'the_author', array( __CLASS__, 'feed_author' ) );
		add_filter( 'get_the_author_url', array( __CLASS__, 'feed_author_address' ) );
		add_filter( 'oembed_response_data', array( __CLASS__, 'embed_data' ), 20, 2 );
		add_filter( 'wp_sitemaps_enabled', array( __CLASS__, 'sitemap' ) );
		add_filter( 'wp_sitemaps_add_provider', array( __CLASS__, 'no_people_in_the_sitemap' ), 10, 2 );
		add_filter( 'zdz_business_profile_choices', array( __CLASS__, 'choices' ) );
	}

	/* ================================================================== the decision */

	/** Does this site show visitors $what ('pages', 'files', 'people')? $post: the item asked about; null for a list. */
	public static function open( string $what, $post = null ): bool {
		if ( 'pages' === $what && class_exists( 'ZDZ_Business_Profile' ) && self::yes( ZDZ_Business_Profile::get( 'web.public_pages', '' ) ) ) {
			return true;
		}
		/**
		 * May somebody who is not signed in be told of the site's published pages ('pages'), its media items ('files'), or
		 * the people who wrote its pages and comments ('people')? Only a plain true opens it.
		 *
		 * @param bool         $may  false.
		 * @param string       $what 'pages', 'files', or 'people'.
		 * @param WP_Post|null $post The item asked about; null for a whole list.
		 */
		return true === apply_filters( 'zdz_visitors_may_see', false, $what, $post );
	}

	/** The setting's two answers, as the Business Profile's page offers them. */
	public static function choices( $choices ) {
		$choices                     = is_array( $choices ) ? $choices : array();
		$choices['web.public_pages'] = array(
			''    => __( 'None: whoever is not signed in sees the sign-in page', 'zorderz' ),
			'yes' => __( 'Your published pages and posts', 'zorderz' ),
		);
		return $choices;
	}

	private static function yes( $v ): bool {
		return is_scalar( $v ) && in_array( strtolower( trim( (string) $v ) ), array( '1', 'yes', 'true', 'on' ), true );
	}

	/** Is somebody asking who is not signed in? (Not the site's own work: WP-Cron and the command line.) */
	private static function a_visitor(): bool {
		return ! is_user_logged_in() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/** May a visitor be told of this item? */
	private static function shown( $post ): bool {
		$post = $post ? get_post( $post ) : null;
		if ( ! $post instanceof WP_Post ) {
			return false;
		}
		if ( self::is_own( $post ) ) {
			return true;
		}
		return is_post_publicly_viewable( $post ) && self::open( 'attachment' === $post->post_type ? 'files' : 'pages', $post );
	}

	/** Is it the sign-in page, or the register page? */
	private static function is_own( $post ): bool {
		return $post instanceof WP_Post && 'page' === $post->post_type && in_array( $post->post_name, self::OWN, true );
	}

	/**
	 * The front gate asks: did WordPress find something here that the business shows to visitors? Then the page opens
	 * without signing in. Never the home address, which is the app's; nor an app's own address, where WordPress finds
	 * nothing but its home query.
	 */
	public static function opens(): bool {
		if ( is_404() ) {
			return false;
		}
		if ( is_robots() || is_favicon() || '' !== (string) get_query_var( 'sitemap' ) || '' !== (string) get_query_var( 'sitemap-stylesheet' ) ) {
			return self::open( 'pages' );
		}
		if ( is_front_page() && ! is_feed() ) {
			return false;
		}
		if ( is_singular() ) {
			return ! self::is_own( get_queried_object() ) && self::shown( get_queried_object() );
		}
		global $wp_query;
		return self::open( 'pages' ) && ( is_feed() || is_archive() || is_search() || ! empty( $wp_query->is_posts_page ) );
	}

	/* ================================================================== REST */

	/**
	 * The lists, whatever is asked of them: the list, one item, a search, HEAD, a batch, an item set inside a page's reply
	 * (_embed). The route is read the way WordPress matches it: any case.
	 *
	 * A response, not a WP_Error: inside POST /batch/v1 WordPress asks the answer for its status without looking what it
	 * is, and a WP_Error there ends the request in a fatal error.
	 */
	public static function lists( $result, $server, $request ) {
		if ( null !== $result || ! is_object( $request ) || ! method_exists( $request, 'get_route' ) || ! self::a_visitor() ) {
			return $result;
		}
		if ( ! preg_match( self::LISTS, (string) $request->get_route(), $m ) || self::may_read( strtolower( $m[1] ), strtolower( $m[2] ) ) ) {
			return $result;
		}
		$no = rest_convert_error_to_response( new WP_Error( 'rest_not_logged_in', __( 'You need to be signed in to see this.', 'zorderz' ), array( 'status' => 401 ) ) );
		foreach ( wp_get_nocache_headers() as $name => $value ) {
			if ( is_string( $value ) ) {
				$no->header( $name, $value );   // no cache keeps it for somebody who is signed in
			}
		}
		return $no;
	}

	/** May a visitor ask WordPress for this list? $name is the word after the namespace: "media", "posts", "embed". */
	private static function may_read( string $space, string $name ): bool {
		if ( 'o' === $space[0] ) {
			return 'embed' === $name && ( self::open( 'pages' ) || self::open( 'files' ) );   // embed_data() looks at the item
		}
		if ( 'media' === $name ) {
			return self::open( 'files' );
		}
		if ( 'users' === $name ) {
			return self::open( 'people' );
		}
		if ( '' === $name || ! self::open( 'pages' ) ) {
			return false;
		}
		if ( 'comments' === $name ) {
			return self::open( 'people' );
		}
		return 'search' === $name || in_array( $name, self::public_lists(), true );
	}

	/** The lists of the site's own public types and of what they are filed under: "posts", "pages", "categories", "tags", … */
	private static function public_lists(): array {
		$names = array();
		foreach ( get_post_types( array( 'public' => true, 'show_in_rest' => true ), 'objects' ) as $type ) {
			if ( 'attachment' !== $type->name && is_post_type_viewable( $type ) ) {
				$names[] = strtolower( (string) ( $type->rest_base ? $type->rest_base : $type->name ) );
			}
		}
		foreach ( get_taxonomies( array( 'public' => true, 'show_in_rest' => true ), 'objects' ) as $tax ) {
			if ( is_taxonomy_viewable( $tax ) ) {
				$names[] = strtolower( (string) ( $tax->rest_base ? $tax->rest_base : $tax->name ) );
			}
		}
		return $names;
	}

	/**
	 * The data another site shows for a link to a page of this one: of what a visitor may see only, and the business, not
	 * the person who wrote it.
	 */
	public static function embed_data( $data, $post = null ) {
		if ( ! self::a_visitor() ) {
			return $data;
		}
		if ( ! self::shown( $post ) ) {
			return false;
		}
		if ( is_array( $data ) && ! self::open( 'people' ) ) {
			$data['author_name'] = get_bloginfo( 'name' );
			$data['author_url']  = home_url( '/' );
		}
		return $data;
	}

	/* ================================================================== pages, feeds, and embeds */

	/**
	 * Trackbacks, from wp-trackback.php or ?tb=1: nothing here takes them, and with no trackback in it the page answers a
	 * number with that item's address, whatever the item is and whoever asks (it works as nobody, by design). So it is
	 * closed for everybody. The test is WP_Query's own: "tb" is there and is not empty ("0" counts).
	 */
	public static function no_trackbacks( $wp ): void {
		if ( is_object( $wp ) && '' !== ( $wp->query_vars['tb'] ?? '' ) ) {
			wp_die( esc_html__( 'There is nothing at this address.', 'zorderz' ), esc_html__( 'Not found', 'zorderz' ), array( 'response' => 404 ) );
		}
	}

	/**
	 * What the main query found is looked at before anything is printed: what a visitor may not be told of is taken out,
	 * and when nothing is left the address is "not found", like one that does not exist.
	 *
	 * On "wp", not on template_redirect: wp-signup.php, wp-activate.php, and wp-blog-header.php asked for directly run the
	 * same query and print its feed, and never get to template_redirect (WP_USE_THEMES is not set there).
	 */
	public static function pages(): void {
		global $wp_query;
		self::$nothing = false;
		if ( ! is_object( $wp_query ) || ! self::a_visitor() || self::plain_home( $wp_query ) ) {
			return;
		}
		if ( ! self::open( 'people' ) && ( self::given( 'author' ) || self::given( 'author_name' ) || is_comment_feed() ) ) {
			self::nothing( $wp_query );
			return;
		}
		// A number is looked up here because redirect_canonical() would look it up, found or not.
		foreach ( array( 'p', 'page_id', 'attachment_id' ) as $var ) {
			$id = get_query_var( $var );
			if ( is_scalar( $id ) && (int) $id > 0 && ( 'page_id' !== $var || ! empty( $wp_query->query[ $var ] ) ) && get_post( (int) $id ) && ! self::shown( (int) $id ) ) {
				self::nothing( $wp_query );
				return;
			}
		}
		$found = (array) $wp_query->posts;
		$keep  = array_values( array_filter( $found, array( __CLASS__, 'shown' ) ) );
		$about = $wp_query->get_queried_object();
		if ( ( $about instanceof WP_Post && ! self::shown( $about ) ) || ( ! $keep && ( $found || ! self::open( 'pages' ) ) ) ) {
			self::nothing( $wp_query );
			return;
		}
		if ( count( $keep ) < count( $found ) ) {
			$wp_query->posts      = $keep;
			$wp_query->post       = $keep[0];
			$wp_query->post_count = count( $keep );
			$GLOBALS['post']      = $keep[0]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WP::register_globals() set it to the first item found
		}
		if ( ! empty( $wp_query->comments ) ) {
			$wp_query->comments      = array_values( array_filter( (array) $wp_query->comments, static function ( $c ) { return self::shown( (int) ( $c->comment_post_ID ?? 0 ) ); } ) );
			$wp_query->comment_count = count( $wp_query->comments );
		}
	}

	/**
	 * The home address, and every address an app answers itself (WordPress knows no page there and runs its home query):
	 * nothing is printed from what the query found, and the app sets the page's status. The same holds for robots.txt and
	 * the site's icon. Each only when nothing else was asked with it.
	 */
	private static function plain_home( $query ): bool {
		if ( ! ( is_home() || is_front_page() || is_robots() || is_favicon() ) || is_feed() || is_embed() || is_archive() || is_search() ) {
			return false;
		}
		foreach ( array( 'p', 'page_id', 'attachment_id', 'pagename', 'name', 'attachment', 'author', 'author_name' ) as $var ) {
			if ( ! empty( $query->query[ $var ] ) ) {
				return false;
			}
		}
		return true;
	}

	private static function given( string $var ): bool {
		$v = get_query_var( $var );
		return is_scalar( $v ) ? '' !== (string) $v : ! empty( $v );
	}

	/** Not found, with nothing left of what was: the same as an address that does not exist. */
	private static function nothing( $query ): void {
		self::$nothing            = true;
		$query->posts             = array();
		$query->post              = null;
		$query->post_count        = 0;
		$query->found_posts       = 0;
		$query->comments          = array();
		$query->comment_count     = 0;
		$query->queried_object    = null;
		$query->queried_object_id = 0;
		foreach ( array( 'p', 'page_id', 'attachment_id', 'name', 'pagename', 'attachment', 'author', 'author_name' ) as $var ) {
			$query->set( $var, in_array( $var, array( 'p', 'page_id', 'attachment_id' ), true ) ? 0 : '' );   // redirect_canonical() goes by them, found or not
		}
		$query->set_404();
		$GLOBALS['post'] = null;   // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WP::register_globals() set it to the item
		unset( $GLOBALS['authordata'] );
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * After nothing(), redirect_canonical() may still bring a visitor from www.example.com to example.com, on the same page
	 * (signing in needs that), and to no other page.
	 */
	public static function the_same_page_only( $to, $from ) {
		if ( ! self::$nothing || ! is_string( $to ) ) {
			return $to;
		}
		$page = static function ( $url ) {
			return wp_parse_url( (string) $url, PHP_URL_PATH ) . '?' . wp_parse_url( (string) $url, PHP_URL_QUERY );
		};
		return $page( $to ) === $page( $from ) ? $to : false;
	}

	/** WordPress completes half a name ("/pri" to "/price-list/"): not for a visitor who may not read the pages. */
	public static function no_guessing( $guess ) {
		return self::a_visitor() && ! self::open( 'pages' ) ? false : $guess;
	}

	/** An old name does not lead a visitor to the new one of what is not shown. */
	public static function old_name( $id ) {
		return self::a_visitor() && ! self::shown( (int) $id ) ? 0 : $id;
	}

	/* ================================================================== comments, feeds, and the sitemap */

	/** A visitor's comment or pingback is a person's word on a page: only where both are shown. */
	public static function may_comment( $open, $post = 0 ) {
		return ! self::a_visitor() || ( self::open( 'people' ) && self::shown( $post ) ) ? $open : false;
	}

	/** What XML-RPC tells about trackbacks and pingbacks without a sign-in. */
	public static function no_pings( $methods ) {
		if ( is_array( $methods ) ) {
			unset( $methods['mt.getTrackbackPings'] );
			if ( ! ( self::open( 'people' ) && self::open( 'pages' ) ) ) {
				unset( $methods['pingback.ping'], $methods['pingback.extensions.getPingbacks'] );
			}
		}
		return $methods;
	}

	/** In a feed the author is the business. */
	public static function feed_author( $name ) {
		return self::in_a_strangers_feed() ? get_bloginfo( 'name' ) : $name;
	}

	/** And the author's own web address is not in it. */
	public static function feed_author_address( $url ) {
		return self::in_a_strangers_feed() ? '' : $url;
	}

	private static function in_a_strangers_feed(): bool {
		return did_action( 'wp' ) && is_feed() && self::a_visitor() && ! self::open( 'people' );
	}

	/** A sitemap is written for everybody, so who asks for it makes no difference: there is one where visitors have pages. */
	public static function sitemap( $on ) {
		return $on && self::open( 'pages' );
	}

	public static function no_people_in_the_sitemap( $provider, $name ) {
		return 'users' === $name && ! self::open( 'people' ) ? false : $provider;
	}
}

ZDZ_Visitor_Door::boot();
