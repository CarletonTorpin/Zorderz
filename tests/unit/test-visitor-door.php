<?php
/**
 * What WordPress itself tells somebody who is not signed in, decision by decision: zorderz/inc/class-zdz-visitor-door.php
 * with a small stand-in for WordPress. (Asked of a real WordPress, by number, by name, and by list:
 * tests/integration/VisitorDoorTest.php.)
 *
 * Run: php tests/unit/test-visitor-door.php
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL );
set_error_handler( static function ( $no, $what, $file, $line ) { throw new ErrorException( $what, 0, $no, $file, $line ); } ); // a warning on a visitor's page is a fault
define( 'ABSPATH', __DIR__ . '/' );
$ROOT = dirname( __DIR__, 2 );
$fail = 0;
$n    = 0;
function check( $ok, string $what ): void {
	global $fail, $n;
	$n++;
	if ( true !== $ok ) {
		$fail++;
		echo "FAIL $what\n";
	}
}

/* ------------------------------------------------------------------ a small WordPress */

final class VD_WP {
	public static $user = 0, $setting = '', $filters = array(), $flags = array(), $status = 0, $cron = false;
	/** id => [ type, status, name ] */
	public static $posts = array();
}
final class VD_Died extends Exception {}
class WP_Post {
	public $ID, $post_type, $post_status, $post_name;
	public function __construct( $id, $row ) { $this->ID = $id; list( $this->post_type, $this->post_status, $this->post_name ) = $row; }
}
final class WP_Error {
	public $code, $message, $data;
	public function __construct( $c = '', $m = '', $d = null ) { $this->code = $c; $this->message = $m; $this->data = $d; }
}
final class WP_REST_Response {
	public $error, $headers = array();
	public function __construct( $e ) { $this->error = $e; }
	public function header( $k, $v ) { $this->headers[ $k ] = $v; }
}
final class ZDZ_Business_Profile {
	public static function get( $path, $default = '' ) { return 'web.public_pages' === $path ? VD_WP::$setting : $default; }
}
final class VD_Request {
	private $r;
	public function __construct( $r ) { $this->r = $r; }
	public function get_route() { return $this->r; }
}
/** The main query: what was asked, what it was read as, and what was found. */
final class VD_Query {
	public $query, $query_vars, $posts, $post, $post_count, $found_posts, $comments, $comment_count, $queried_object, $queried_object_id = 0, $is_posts_page = false, $is404 = false;
	public function __construct( array $asked, array $found, $about = null, array $comments = array() ) {
		$this->query = $this->query_vars = $asked;
		$this->posts = array_map( 'get_post', $found );
		$this->post  = $this->posts[0] ?? null;
		$this->post_count     = $this->found_posts = count( $found );
		$this->comments       = $comments;
		$this->comment_count  = count( $comments );
		$this->queried_object = is_int( $about ) ? get_post( $about ) : $about;
	}
	public function get_queried_object() { return $this->queried_object; }
	public function set( $k, $v ) { $this->query_vars[ $k ] = $v; }
	public function set_404() { $this->is404 = true; VD_WP::$flags = array_intersect_key( VD_WP::$flags, array( 'feed' => 1 ) ) + array( '404' => 1 ); }
}
function add_filter( $h, $cb, $p = 10, $n = 1 ) { VD_WP::$filters[ $h ][] = array( $cb, $n, $p ); return true; }
function add_action( $h, $cb, $p = 10, $n = 1 ) { return add_filter( $h, $cb, $p, $n ); }
function apply_filters( $h, $v, ...$a ) { foreach ( VD_WP::$filters[ $h ] ?? array() as $f ) { $v = call_user_func_array( $f[0], array_slice( array_merge( array( $v ), $a ), 0, $f[1] ) ); } return $v; }
function did_action( $h ) { return 1; }
function is_user_logged_in() { return VD_WP::$user > 0; }
function wp_doing_cron() { return VD_WP::$cron; }
function get_post( $p ) { return $p instanceof WP_Post ? $p : ( isset( VD_WP::$posts[ (int) $p ] ) ? new WP_Post( (int) $p, VD_WP::$posts[ (int) $p ] ) : null ); }
function is_post_publicly_viewable( $p ) { return in_array( $p->post_type, array( 'post', 'page', 'attachment', 'product' ), true ) && in_array( $p->post_status, array( 'publish', 'inherit' ), true ); }
function get_query_var( $k, $d = '' ) { global $wp_query; return $wp_query->query_vars[ $k ] ?? $d; }
foreach ( array( 'robots', 'favicon', '404', 'front_page', 'home', 'feed', 'embed', 'singular', 'archive', 'search', 'comment_feed' ) as $flag ) {
	eval( "function is_{$flag}() { return ! empty( VD_WP::\$flags['{$flag}'] ); }" ); // sentinel:allow fixed names from the line above; a test's stand-ins
}
function get_queried_object() { global $wp_query; return $wp_query->queried_object; }
function get_post_types( $a, $o = 'names' ) { return array( (object) array( 'name' => 'post', 'rest_base' => 'posts' ), (object) array( 'name' => 'page', 'rest_base' => 'pages' ), (object) array( 'name' => 'attachment', 'rest_base' => 'media' ), (object) array( 'name' => 'product', 'rest_base' => false ), (object) array( 'name' => 'odd', 'rest_base' => 'odds' ) ); }
function is_post_type_viewable( $t ) { return 'odd' !== $t->name; }
function get_taxonomies( $a, $o = 'names' ) { return array( (object) array( 'name' => 'category', 'rest_base' => 'categories' ), (object) array( 'name' => 'post_tag', 'rest_base' => 'tags' ) ); }
function is_taxonomy_viewable( $t ) { return true; }
function status_header( $s ) { VD_WP::$status = $s; }
function nocache_headers() {}
function wp_get_nocache_headers() { return array( 'Cache-Control' => 'no-cache', 'Last-Modified' => false ); }
function rest_convert_error_to_response( $e ) { return new WP_REST_Response( $e ); }
function wp_die( $m = '', $t = '', $a = array() ) { throw new VD_Died( $m, (int) ( $a['response'] ?? 0 ) ); }
function get_bloginfo( $w ) { return 'Example Co'; }
function home_url( $p = '' ) { return 'https://example.com' . $p; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function __( $s, $d = '' ) { return $s; }
function esc_html__( $s, $d = '' ) { return $s; }

VD_WP::$posts = array(
	1 => array( 'page', 'publish', 'hours' ), 2 => array( 'attachment', 'inherit', 'lamp' ), 3 => array( 'post', 'publish', 'news' ), 4 => array( 'page', 'draft', 'plan' ),
	5 => array( 'secret_paper', 'publish', 'paper' ), 6 => array( 'page', 'publish', 'login' ), 7 => array( 'attachment', 'private', 'team-photo' ), 8 => array( 'page', 'private', 'inside' ),
);
require $ROOT . '/zorderz/inc/class-zdz-visitor-door.php';
$boot = VD_WP::$filters;

/** Somebody ($user) opens an address; true when it is "not found" and nothing is left of what was. */
$ask = static function ( array $flags, array $asked, array $found, $about = null, int $user = 0, array $comments = array() ): bool {
	global $wp_query;
	VD_WP::$flags    = array_fill_keys( $flags, 1 );
	VD_WP::$user     = $user;
	VD_WP::$status   = 200;
	$wp_query        = new VD_Query( $asked, $found, $about, $comments );
	$GLOBALS['post'] = $wp_query->post;
	$GLOBALS['authordata'] = 'Pat Example';
	$wp_query->queried_object_id = 1;
	ZDZ_Visitor_Door::pages();
	$gone = $wp_query->is404 && 404 === VD_WP::$status && array() === $wp_query->posts && array() === $wp_query->comments && null === $wp_query->queried_object && null === $GLOBALS['post']
		&& null === $wp_query->post && array( 0, 0, 0, 0 ) === array( $wp_query->post_count, $wp_query->found_posts, $wp_query->comment_count, $wp_query->queried_object_id ) && ! isset( $GLOBALS['authordata'] );
	check( $gone || ( ! $wp_query->is404 && 200 === VD_WP::$status ), 'not found is whole or not at all' );
	return $gone;
};
$site = static function ( $setting, ...$open ) use ( $boot ) {
	VD_WP::$setting = $setting;
	VD_WP::$filters = $boot;
	if ( $open ) {
		add_filter( 'zdz_visitors_may_see', static function ( $may, $what ) use ( $open ) { return in_array( $what, $open, true ); }, 10, 2 );
	}
};

/* ------------------------------------------------------------------ where it stands */

$at = static function ( string $hook, string $method ) use ( $boot ) { foreach ( $boot[ $hook ] ?? array() as $f ) { if ( array( 'ZDZ_Visitor_Door', $method ) === $f[0] ) { return $f[2]; } } return null; };
foreach ( array(
	'redirect_canonical' => 'the_same_page_only', 'do_redirect_guess_404_permalink' => 'no_guessing', 'old_slug_redirect_post_id' => 'old_name', 'comments_open' => 'may_comment', 'pings_open' => 'may_comment',
	'xmlrpc_methods' => 'no_pings', 'the_author' => 'feed_author', 'get_the_author_url' => 'feed_author_address', 'oembed_response_data' => 'embed_data', 'wp_sitemaps_enabled' => 'sitemap',
	'wp_sitemaps_add_provider' => 'no_people_in_the_sitemap', 'zdz_business_profile_choices' => 'choices',
) as $hook => $method ) {
	check( null !== $at( $hook, $method ), "it stands on $hook" );
}
check( PHP_INT_MAX === $at( 'redirect_canonical', 'the_same_page_only' ), 'and has the last word on where a visitor is sent' );
check( 0 === $at( 'wp', 'pages' ), 'the query is looked at on "wp": wp-signup.php and wp-activate.php never get to template_redirect' );
check( 10 === $at( 'parse_request', 'no_trackbacks' ) && 1 === $at( 'rest_pre_dispatch', 'lists' ), 'before anything is answered, and after the account in Privacy View (0)' );
$gate = (string) file_get_contents( $ROOT . '/zorderz/functions.php' );
check( 1 === preg_match( '/if \( ! is_user_logged_in\(\) \) \{\s+\/\/[^\n]*\s+if \( class_exists\( \'ZDZ_Visitor_Door\' \) && ZDZ_Visitor_Door::opens\(\) \) \{\s+return;/', $gate ), 'the sign-in gate asks the same class' );
check( 1 === substr_count( $gate, 'if ( zdz_is_well_known_request() )' ) && false === strpos( $gate, "'/.well-known/'" ), 'and lets a check by at the start of an address only' );
require $ROOT . '/zorderz/inc/request-path.php';
check( zdz_is_well_known_request( '/.well-known/acme-challenge/x' ) && ! zdz_is_well_known_request( '/?x=/.well-known/' ) && ! zdz_is_well_known_request( '/hours/.well-known/' ) && ! zdz_is_well_known_request( '' ), 'a well-known address' );

/* ------------------------------------------------------------------ the decision */

foreach ( array( '' => false, 'no' => false, '0' => false, 'maybe' => false, 'yes' => true, ' Yes ' => true, 'on' => true, '1' => true ) as $v => $want ) {
	$site( $v );
	check( $want === ZDZ_Visitor_Door::open( 'pages' ), 'the setting says "' . $v . '"' );
	check( ! ZDZ_Visitor_Door::open( 'files' ) && ! ZDZ_Visitor_Door::open( 'people' ), 'and never opens files or people' );
}
$site( true );
check( ZDZ_Visitor_Door::open( 'pages' ), 'a pack may say true' );
$site( array( 'yes' ) );
check( ! ZDZ_Visitor_Door::open( 'pages' ), 'a list is no answer' );
$site( '', 'files' );
check( ZDZ_Visitor_Door::open( 'files' ) && ! ZDZ_Visitor_Door::open( 'pages' ), 'the filter opens one thing' );
$site( 'yes', 'people' );
check( ZDZ_Visitor_Door::open( 'pages' ), 'and closes nothing the setting opened' );
VD_WP::$filters['zdz_visitors_may_see'] = array( array( static function () { return 1; }, 1, 10 ) );
check( ! ZDZ_Visitor_Door::open( 'files' ), 'only a plain yes opens it' );
check( array( '', 'yes' ) === array_keys( ZDZ_Visitor_Door::choices( null )['web.public_pages'] ), 'two answers on the page, none first' );

/* ------------------------------------------------------------------ REST */

$rest = static function ( string $route, int $user = 0 ) { VD_WP::$user = $user; return ZDZ_Visitor_Door::lists( null, null, new VD_Request( $route ) ); };
$all  = array( '/wp/v2', '/wp/v2/', '/wp/v2/media', '/wp/v2/media/2', '/WP/V2/Media', '//wp/v2//media', "/wp/v2/media\n", '/wp/v2/users', '/wp/v2/users/me', '/wp/v2/comments', '/wp/v2/posts', '/wp/v2/pages/1', '/wp/v2/search', '/wp/v2/categories', '/wp/v2/types', '/wp/v2/statuses', '/wp/v2/something-new', '/oembed/1.0', '/oembed/1.0/embed', '/oembed/1.0/proxy' );
$site( '' );
foreach ( $all as $r ) {
	$no = $rest( $r );
	check( $no instanceof WP_REST_Response && 401 === $no->error->data['status'] && array( 'Cache-Control' => 'no-cache' ) === $no->headers, 'a closed site refuses ' . trim( $r ) );
	check( null === $rest( $r, 7 ), 'somebody signed in asks WordPress itself: ' . trim( $r ) );
}
foreach ( array( '/', '', '/zorderz/v1/media', '/wp/v2x/media', '/wp/v20', '/batch/v1', '/wp-site-health/v1', '/oembed/1.00' ) as $r ) {
	check( null === $rest( $r ), "not one of the lists: $r" );
}
check( 'x' === ZDZ_Visitor_Door::lists( 'x', null, new VD_Request( '/wp/v2/media' ) ), 'an answer somebody else gave stands' );
VD_WP::$cron = true;
check( null === $rest( '/wp/v2/media' ), 'the site\'s own work is no visitor' );
VD_WP::$cron = false;
$left = static function () use ( $all, $rest ) { return array_values( array_filter( $all, static function ( $r ) use ( $rest ) { return null === $rest( $r ); } ) ); };
$site( 'yes' );
check( array( '/wp/v2/posts', '/wp/v2/pages/1', '/wp/v2/search', '/wp/v2/categories', '/oembed/1.0/embed' ) === $left(), 'public pages open their own lists and no more: ' . json_encode( $left() ) );
check( null === $rest( '/wp/v2/product/9' ) && null !== $rest( '/wp/v2/odds' ), 'and those of another public type' );
$site( '', 'files' );
check( array( '/wp/v2/media', '/wp/v2/media/2', '/WP/V2/Media', '//wp/v2//media', "/wp/v2/media\n", '/oembed/1.0/embed' ) === $left(), 'a gallery opens the files: ' . json_encode( $left() ) );
$site( '', 'people' );
check( array( '/wp/v2/users', '/wp/v2/users/me' ) === $left(), 'the writers, without the comments on closed pages: ' . json_encode( $left() ) );

/* ------------------------------------------------------------------ what the main query found */

$hidden_always = array(
	'a file\'s page'                          => array( array( 'singular' ), array( 'attachment' => 'lamp' ), array( 2 ), 2 ),
	'a file by its number'                    => array( array( 'singular' ), array( 'attachment_id' => 2 ), array( 2 ), 2 ),
	'a file as ?p='                           => array( array( '404' ), array( 'p' => 2 ), array() ),
	'a file past its last page'               => array( array( '404' ), array( 'attachment_id' => '2', 'page' => 9 ), array() ),
	'a file by type and name in a feed'       => array( array( 'feed' ), array( 'post_type' => 'attachment', 'name' => 'lamp' ), array( 2 ) ),
	'a file\'s embed'                         => array( array( 'embed', 'singular' ), array( 'attachment' => 'lamp' ), array( 2 ), 2 ),
	'a person by number'                      => array( array( 'archive' ), array( 'author' => '1' ), array( 3 ) ),
	'a person by name, who wrote nothing'     => array( array( '404' ), array( 'author_name' => 'pat' ), array() ),
	'"0" is a question too'                   => array( array( 'archive' ), array( 'author' => '0' ), array( 3 ) ),
	'people in a list'                        => array( array( 'archive' ), array( 'author' => array( 1 ) ), array( 3 ) ),
	'the comments'                            => array( array( 'feed', 'comment_feed' ), array( 'feed' => 'comments-rss2' ), array( 3 ) ),
	'an app\'s own post, however it is found' => array( array( 'singular' ), array( 'p' => 5 ), array( 5 ), 5 ),
	'a draft\'s number'                       => array( array( '404' ), array( 'page_id' => 4 ), array() ),
	'a private page'                          => array( array( 'singular' ), array( 'pagename' => 'inside' ), array( 8 ), 8 ),
	'the team\'s photo'                       => array( array( 'singular' ), array( 'attachment_id' => 7 ), array( 7 ), 7 ),
);
$website = array(
	'a page'                  => array( array( 'singular' ), array( 'pagename' => 'hours' ), array( 1 ), 1 ),
	'a page by its number'    => array( array( 'singular' ), array( 'page_id' => 1 ), array( 1 ), 1 ),
	'a post\'s feed'          => array( array( 'feed' ), array( 'feed' => 'rss2' ), array( 3 ) ),
	'a category'              => array( array( 'archive' ), array( 'category_name' => 'news' ), array( 3 ) ),
	'a search'                => array( array( 'search' ), array( 's' => 'x' ), array( 1, 3 ) ),
);
foreach ( array( '' => 'a closed site', 'yes' => 'a site with public pages' ) as $setting => $which ) {
	$site( $setting );
	foreach ( $hidden_always as $what => $q ) {
		check( $ask( $q[0], $q[1], $q[2], $q[3] ?? null ), "$which: $what is not found" );
		check( ! $ask( $q[0], $q[1], $q[2], $q[3] ?? null, 7 ), "$which: $what is WordPress' own business for somebody signed in" );
	}
	foreach ( $website as $what => $q ) {
		check( ( '' === $setting ) === $ask( $q[0], $q[1], $q[2], $q[3] ?? null ), "$which: $what" );
	}
	foreach ( array( 'the home address' => array( 'home', 'front_page' ), 'an app\'s address, with a front page of the website\'s own' => array( 'home' ), 'that front page' => array( 'front_page', 'singular' ) ) as $what => $flags ) {
		check( ! $ask( $flags, array( 'zorderz_app_var' => 'x' ), array( 1, 3 ) ), "$which: $what is left to the app that answers it" );
	}
	check( ! $ask( array( 'robots' ), array( 'robots' => 1 ), array() ) && ! $ask( array( 'favicon' ), array( 'favicon' => 1 ), array() ), "$which: robots.txt and the icon are no items" );
	foreach ( array( 'robots', 'favicon' ) as $file ) {
		check( $ask( array( $file, 'singular' ), array( $file => 1, 'attachment_id' => 2 ), array( 2 ), 2 ) && $ask( array( $file, 'feed', 'comment_feed' ), array( $file => 1, 'feed' => 'rss2' ), array( 3 ) ), "$which: $file with a file or a feed asked beside it hides nothing" );
		check( ( '' === $setting ) === $ask( array( $file, 'archive' ), array( $file => 1, 'cat' => 2 ), array( 3 ) ), "$which: $file with a category" );
	}
	check( ! $ask( array( 'singular' ), array( 'pagename' => 'login' ), array( 6 ), 6 ), "$which: the sign-in page is there" );
}
$site( '' );
check( $ask( array( 'home' ), array( 'pagename' => 'news' ), array( 3 ), 1 ), 'a closed site: the page of the posts is a page, not the home address' );
check( $ask( array( '404' ), array( 'pagename' => 'nothing-here' ), array() ), 'a closed site: an address that does not exist is the same "not found"' );
check( array( 0, 0, 0, '', '', '', '', '' ) === array_map( 'get_query_var', array( 'p', 'page_id', 'attachment_id', 'name', 'pagename', 'attachment', 'author', 'author_name' ) ), 'nothing is left to look up' );
check( false === ZDZ_Visitor_Door::the_same_page_only( 'https://example.com/lamp/', 'https://example.com/lamp' ) && false === ZDZ_Visitor_Door::the_same_page_only( 'https://example.com/lamp.jpg', 'https://example.com/?attachment_id=2' ), 'it is not sent on to another page, not even with a slash more' );
check( 'https://example.com/lamp?a=1' === ZDZ_Visitor_Door::the_same_page_only( 'https://example.com/lamp?a=1', 'http://www.example.com/lamp?a=1' ), 'only from www to the site\'s own name' );
$ask( array( 'home', 'front_page' ), array(), array( 3 ) );
check( 'https://example.com/x/' === ZDZ_Visitor_Door::the_same_page_only( 'https://example.com/x/', 'https://example.com/x' ), 'every other redirect is WordPress\' own' );

$site( 'yes' );
check( $ask( array( 'feed', 'comment_feed' ), array( 'feed' => 'comments-rss2' ), array( 3 ), null, 0, array( (object) array( 'comment_post_ID' => 3 ) ) ), 'no comment is left either' );
check( ! $ask( array( 'search' ), array( 's' => 'lamp' ), array( 2, 3, 5, 1 ) ) && array( 3, 1 ) === array_column( $wp_query->posts, 'ID' ) && 2 === $wp_query->post_count && 3 === $wp_query->post->ID && 3 === $GLOBALS['post']->ID, 'a mixed list keeps the pages and loses the file and the paper' );
check( $ask( array( 'search' ), array( 's' => 'lamp' ), array( 2, 5 ) ), 'a list with nothing else in it is not found' );
check( ! $ask( array( 'search' ), array( 's' => 'zzz' ), array() ), 'an empty search is an empty search' );
$site( 'yes', 'people' );
check( ! $ask( array( 'feed', 'comment_feed' ), array( 'feed' => 'comments-rss2' ), array( 3 ), null, 0, array( (object) array( 'comment_post_ID' => 3 ), (object) array( 'comment_post_ID' => 5 ), (object) array( 'comment_post_ID' => 2 ) ) ) && 1 === count( $wp_query->comments ) && 1 === $wp_query->comment_count, 'a blog\'s comments, and not the ones on a paper or a file' );
check( ! $ask( array( 'archive' ), array( 'author' => '1' ), array( 3 ) ), 'and its writers' );

/* ------------------------------------------------------------------ what opens without signing in */

$opens = static function ( array $flags, array $asked, array $found, $about = null, bool $posts_page = false ) use ( $ask ): bool {
	global $wp_query;
	$ask( $flags, $asked, $found, $about );
	$wp_query->is_posts_page = $posts_page;
	return ZDZ_Visitor_Door::opens();
};
foreach ( array( '' => false, 'yes' => true ) as $setting => $want ) {
	$site( $setting );
	foreach ( $website as $what => $q ) {
		check( $want === $opens( $q[0], $q[1], $q[2], $q[3] ?? null ), "$what opens: " . json_encode( $want ) );
	}
	check( $want === $opens( array( 'robots' ), array(), array() ) && $want === $opens( array( 'home' ), array( 'sitemap' => 'index' ), array( 3 ) ) && $want === $opens( array( 'home' ), array( 'pagename' => 'news' ), array( 3 ), 1, true ), 'robots.txt, the sitemap, and the page of the posts' );
	foreach ( $hidden_always as $what => $q ) {
		check( ! $opens( $q[0], $q[1], $q[2], $q[3] ?? null ), "$what does not open" );
	}
	check( ! $opens( array( 'home', 'front_page' ), array(), array( 3 ) ) && ! $opens( array( 'home' ), array( 'zorderz_app_var' => 1 ), array( 3 ) ) && ! $opens( array( 'front_page', 'singular' ), array(), array( 1 ), 1 ) && ! $opens( array( '404' ), array(), array() ), 'never the home address, an app\'s, or one that is not there' );
	check( ! $opens( array( 'singular' ), array( 'pagename' => 'login' ), array( 6 ), 6 ), 'the sign-in page has a rule of its own' );
}

/* ------------------------------------------------------------------ the rest */

$site( '' );
VD_WP::$user = 0;
$dead        = static function ( array $vars ) { try { ZDZ_Visitor_Door::no_trackbacks( (object) array( 'query_vars' => $vars ) ); } catch ( VD_Died $e ) { return 404 === $e->getCode(); } return false; };
check( $dead( array( 'tb' => '1' ) ) && $dead( array( 'tb' => '0', 'p' => 5 ) ) && ! $dead( array( 'tb' => '' ) ) && ! $dead( array( 'p' => 5 ) ), 'a trackback ends there; nothing else does' );
VD_WP::$user = 1;
check( $dead( array( 'tb' => '1' ) ), 'for everybody' );
VD_WP::$user = 0;
check( 0 === ZDZ_Visitor_Door::old_name( 1 ) && 0 === ZDZ_Visitor_Door::old_name( 2 ) && 0 === ZDZ_Visitor_Door::old_name( 0 ) && false === ZDZ_Visitor_Door::no_guessing( true ), 'an old name and half a name lead nowhere' );
check( false === ZDZ_Visitor_Door::may_comment( true, 3 ) && false === ZDZ_Visitor_Door::may_comment( true ), 'no comment' );
check( false === ZDZ_Visitor_Door::sitemap( true ) && false === ZDZ_Visitor_Door::no_people_in_the_sitemap( 'P', 'users' ) && 'P' === ZDZ_Visitor_Door::no_people_in_the_sitemap( 'P', 'posts' ), 'no sitemap' );
check( array( 'wp.getPost' => 1 ) === ZDZ_Visitor_Door::no_pings( array( 'wp.getPost' => 1, 'mt.getTrackbackPings' => 1, 'pingback.ping' => 1, 'pingback.extensions.getPingbacks' => 1 ) ), 'no pings' );
$card = array( 'title' => 'T', 'author_name' => 'Pat Example', 'author_url' => 'https://example.com/author/pat/' );
check( false === ZDZ_Visitor_Door::embed_data( $card, get_post( 3 ) ), 'no embed data' );
VD_WP::$flags = array( 'feed' => 1 );
check( 'Example Co' === ZDZ_Visitor_Door::feed_author( 'Pat Example' ) && '' === ZDZ_Visitor_Door::feed_author_address( 'https://pat.example.com/' ), 'a feed names the business' );
VD_WP::$flags = array();
check( 'Pat Example' === ZDZ_Visitor_Door::feed_author( 'Pat Example' ), 'a page keeps its writer\'s name' );
$site( 'yes' );
check( 1 === ZDZ_Visitor_Door::old_name( 1 ) && 0 === ZDZ_Visitor_Door::old_name( 2 ) && true === ZDZ_Visitor_Door::no_guessing( true ), 'public pages: a page\'s old name leads to it, a file\'s does not' );
check( false === ZDZ_Visitor_Door::may_comment( true, 3 ) && true === ZDZ_Visitor_Door::sitemap( true ) && false === ZDZ_Visitor_Door::sitemap( false ), 'a sitemap, and still no comments' );
check( array( 'title' => 'T', 'author_name' => 'Example Co', 'author_url' => 'https://example.com/' ) === ZDZ_Visitor_Door::embed_data( $card, get_post( 3 ) ), 'embed data in the business\'s name' );
check( false === ZDZ_Visitor_Door::embed_data( $card, get_post( 2 ) ) && false === ZDZ_Visitor_Door::embed_data( $card, get_post( 5 ) ) && false === ZDZ_Visitor_Door::embed_data( $card, null ), 'and none of a file or a paper' );
$site( 'yes', 'files' );
VD_WP::$flags = array( 'feed' => 1 );
check( 'Example Co' === ZDZ_Visitor_Door::feed_author( 'Pat Example' ) && false === ZDZ_Visitor_Door::no_people_in_the_sitemap( 'P', 'users' ) && false === ZDZ_Visitor_Door::may_comment( true, 3 ) && null !== $rest( '/wp/v2/comments' ) && array() === ZDZ_Visitor_Door::no_pings( array( 'pingback.ping' => 1 ) ), 'files that are shown open no people' );
VD_WP::$flags = array();
$site( 'yes', 'people' );
check( 'P' === ZDZ_Visitor_Door::no_people_in_the_sitemap( 'P', 'users' ) && null === $rest( '/wp/v2/comments' ) && array( 'pingback.ping' => 1 ) === ZDZ_Visitor_Door::no_pings( array( 'pingback.ping' => 1, 'mt.getTrackbackPings' => 1 ) ), 'people that are shown' );
$site( '', 'people' );
check( array() === ZDZ_Visitor_Door::no_pings( array( 'pingback.ping' => 1 ) ), 'not on pages that are not' );
$site( 'yes', 'people' );
check( true === ZDZ_Visitor_Door::may_comment( true, 3 ) && false === ZDZ_Visitor_Door::may_comment( false, 3 ) && false === ZDZ_Visitor_Door::may_comment( true, 5 ) && $card === ZDZ_Visitor_Door::embed_data( $card, get_post( 3 ) ), 'a blog with its people shown' );
$site( '' );
VD_WP::$user = 7;
check( 2 === ZDZ_Visitor_Door::old_name( 2 ) && true === ZDZ_Visitor_Door::may_comment( true, 3 ) && $card === ZDZ_Visitor_Door::embed_data( $card, get_post( 2 ) ) && true === ZDZ_Visitor_Door::no_guessing( true ), 'somebody signed in gets what WordPress gives' );

echo $fail ? "FAILED: $fail of $n\n" : "OK, $n checks\n";
exit( $fail ? 1 : 0 );
