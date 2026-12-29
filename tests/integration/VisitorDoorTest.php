<?php
/**
 * What WordPress itself tells somebody who is not signed in: zorderz/inc/class-zdz-visitor-door.php, asked the way a
 * stranger asks a site.
 *
 * Every item here has a word of its own that nobody outside may ever read ("filecanary", "receiptcanary", …). scan() asks
 * WordPress by number, by name, and by list, as a page, a feed, and an embed, and through the REST lists (GET, HEAD, POST,
 * an item inside a page's reply, a batch); it looks at everything an answer would hold: the redirect, the title, the body's
 * classes, the feed, the reply. A closed site tells of nothing. A site with public pages tells of its published pages and
 * posts, and still of no file, no person, and nothing an app keeps.
 *
 * @package Zorderz\Tests
 */

final class VisitorDoorTest extends ZDZ_Database_Case {

	/** What no visitor is ever told, unless the site opens it: kind => pattern. */
	const NEVER = array(
		'file'     => '/filecanary|filewordscanary/i',
		'person'   => '/alexlogin|personcanary/i',
		'talk'     => '/talkcanary|commentwordscanary|casey@/i',
		'receipt'  => '/receiptcanary/i',
		'bug'      => '/bugcanary/i',
		'draft'    => '/draftcanary/i',
		'private'  => '/privcanary/i',
		'password' => '/passtextcanary/i',
	);

	/** What a site with public pages does tell. */
	const PUBLIC_WORDS = array(
		'page' => '/pagecanary|pagetextcanary/i',
		'post' => '/postcanary|posttextcanary/i',
	);

	/** @var array<string,int> */
	private $ids = array();

	/** @var array<string,string> the secret words of the receipt's own link */
	private $token = '';

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'default_comment_status', 'open' );
		$who   = self::factory()->user->create( array( 'user_login' => 'alexlogin', 'display_name' => 'Alex Personcanary', 'user_email' => 'alex@example.com', 'role' => 'zdz_sales' ) );
		$make  = static function ( array $a ) use ( $who ) {
			return self::factory()->post->create( $a + array( 'post_author' => $who, 'post_status' => 'publish', 'comment_status' => 'open', 'ping_status' => 'open' ) );
		};
		$ids   = array( 'user' => $who );
		$ids['page']    = $make( array( 'post_type' => 'page', 'post_title' => 'Pagecanary hours', 'post_name' => 'pagecanary-hours', 'post_content' => 'Pagetextcanary' ) );
		$ids['post']    = $make( array( 'post_type' => 'post', 'post_title' => 'Postcanary news', 'post_name' => 'postcanary-news', 'post_content' => 'Posttextcanary' ) );
		$ids['draft']   = $make( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Draftcanary', 'post_name' => 'draftcanary' ) );
		$ids['private'] = $make( array( 'post_type' => 'page', 'post_status' => 'private', 'post_title' => 'Privcanary', 'post_name' => 'privcanary' ) );
		$ids['locked']  = $make( array( 'post_type' => 'page', 'post_password' => 'opensesame', 'post_title' => 'Offer', 'post_name' => 'offer', 'post_content' => 'Passtextcanary' ) );
		$ids['bug']     = $make( array( 'post_type' => 'zdz_bug_report', 'post_title' => 'Bugcanary', 'post_name' => 'bugcanary' ) );
		$ids['receipt'] = $make( array( 'post_type' => ZRCPT_Receipt::POST_TYPE, 'post_title' => 'Receiptcanary', 'post_name' => 'receiptcanary' ) );
		$file           = static function ( string $name, string $status, int $parent ) use ( $who ) {
			$id = self::factory()->attachment->create_object( "2026/12/{$name}.png", $parent, array( 'post_title' => ucfirst( $name ), 'post_name' => $name, 'post_mime_type' => 'image/png', 'post_status' => $status, 'post_content' => 'Filewordscanary', 'post_author' => $who, 'comment_status' => 'open', 'ping_status' => 'open' ) );
			return (int) $id;
		};
		$ids['file']  = $file( 'filecanary-one', 'inherit', 0 );
		$ids['child'] = $file( 'filecanary-child', 'inherit', $ids['page'] );
		$ids['team']  = $file( 'filecanary-team', 'private', 0 );
		add_post_meta( $ids['file'], '_wp_old_slug', 'oldfilename' );
		add_post_meta( $ids['post'], '_wp_old_slug', 'oldpostname' );
		foreach ( array( 'page', 'post', 'file', 'receipt', 'private' ) as $on ) {
			self::factory()->comment->create( array( 'comment_post_ID' => $ids[ $on ], 'comment_author' => 'Casey Talkcanary', 'comment_author_email' => 'casey@example.com', 'comment_content' => "Commentwordscanary on {$on}", 'comment_approved' => 1 ) );
		}
		$this->ids   = $ids;
		$this->token = basename( untrailingslashit( ZRCPT_Receipt::receipt_share_url( (int) $ids['receipt'] ) ) );
		$this->public_pages( false );
		wp_set_current_user( 0 );
	}

	public function tear_down() {
		remove_all_filters( 'zdz_visitors_may_see' );
		ZDZ_Business_Profile::flush();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		parent::tear_down();
	}

	/** Zorderz → Business Profile → Web → Pages for visitors. */
	private function public_pages( bool $on ): void {
		update_option( ZDZ_Business_Profile::OPTION, array( 'web' => array( 'public_pages' => $on ? 'yes' : '' ) ) );
		ZDZ_Business_Profile::flush();
	}

	/* ================================================================== asking */

	/**
	 * Ask for an address and gather everything a visitor could read in the answer: where he is sent, the page's title and its
	 * body's classes, the feed (also through wp-signup.php and its like, which print it without a template), the embed.
	 */
	private function ask( string $url ): string {
		try {
			$this->go_to( $url );
		} catch ( WPDieException $e ) {
			return 'died: ' . $e->getMessage();
		}
		$to   = '';
		$stop = static function ( $location ) use ( &$to ) {
			$to = (string) $location;
			throw new WPDieException( 'redirect' );
		};
		add_filter( 'wp_redirect', $stop );
		try {
			redirect_canonical( home_url( $url ) );
			wp_old_slug_redirect();
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		remove_filter( 'wp_redirect', $stop );
		$said = 'Location: ' . $to . "\n";
		if ( is_feed() ) {
			$said .= self::feed();
		} elseif ( ZDZ_Visitor_Door::opens() || is_embed() ) {
			while ( have_posts() ) {   // what a template prints
				the_post();
				$said .= get_the_title() . "\n" . get_the_content() . "\n" . get_permalink() . "\n";
			}
		}
		$classes = is_singular() && ! get_queried_object() ? array() : get_body_class();   // WordPress asks for a post here without looking whether it found one
		return $said . 'Title: ' . wp_get_document_title() . "\nClasses: " . implode( ' ', $classes ) . "\n";
	}

	/** The feed WordPress prints now. (do_feed() loads each of its templates once a request, and a test is many.) */
	private static function feed(): string {
		$kind = (string) get_query_var( 'feed' );
		$kind = in_array( $kind, array( 'atom', 'rdf' ), true ) ? $kind : 'rss2';
		$file = ABSPATH . WPINC . '/feed-' . ( is_comment_feed() ? ( 'atom' === $kind ? 'atom-comments' : 'rss2-comments' ) : $kind ) . '.php';
		ob_start();
		@load_template( $file, false ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- it sends headers, and the suite has printed already
		return (string) ob_get_clean();
	}

	/** Ask REST. */
	private function rest( string $route, array $args = array(), string $method = 'GET', bool $embed = false ): array {
		$r = new WP_REST_Request( $method, $route );
		if ( 'POST' === $method ) {
			$r->set_body_params( $args );
		} else {
			$r->set_query_params( $args );
		}
		$a = rest_do_request( $r );
		return array( (int) $a->get_status(), (string) wp_json_encode( rest_get_server()->response_to_data( $a, $embed ) ) );
	}

	/** Every way of asking here: what was asked => what came back. */
	private function scan(): array {
		$out   = array();
		$names = array( 'page' => 'pagecanary-hours', 'post' => 'postcanary-news', 'draft' => 'draftcanary', 'private' => 'privcanary', 'bug' => 'bugcanary', 'receipt' => 'receiptcanary', 'file' => 'filecanary-one', 'child' => 'filecanary-child', 'team' => 'filecanary-team', 'old file' => 'oldfilename', 'old post' => 'oldpostname' );
		$urls  = array();
		foreach ( array_diff_key( $this->ids, array( 'user' => 1 ) ) as $id ) {
			foreach ( array( 'p', 'page_id', 'attachment_id' ) as $var ) {
				foreach ( array( '', '&feed=rss2', '&feed=atom&withcomments=1', '&embed=true', '&page=9', '&post_type=any', '&post_type=attachment', '&post_type=' . ZRCPT_Receipt::POST_TYPE, '&post_status=private', '&preview=true', '&feed=rss2&page=9' ) as $more ) {
					$urls[] = "/?{$var}={$id}{$more}";
				}
			}
			$urls[] = "/?tb=1&p={$id}";
			$urls[] = "/?tb=0&attachment_id={$id}";
			$out[ "REST by number {$id}" ] = $this->rest( "/wp/v2/media/{$id}" )[1] . $this->rest( "/wp/v2/pages/{$id}", array(), 'GET', true )[1] . $this->rest( "/wp/v2/posts/{$id}", array(), 'GET', true )[1];
			$out[ "embed data {$id}" ]     = $this->rest( '/oembed/1.0/embed', array( 'url' => home_url( "/?p={$id}" ) ) )[1];
		}
		foreach ( $names as $name ) {
			foreach ( array( '/%s/', '/%s', '/pagecanary-hours/%s/', '/%s/feed/', '/pagecanary-hours/%s/feed/', '/%s/embed/', '/%s/2/', '/%s/trackback/', '/%s/?x=/.well-known/', '/?name=%s', '/?pagename=%s', '/?attachment=%s', '/?attachment=%s&feed=rss2', '/?name=%s&post_type=attachment', '/?name=%s&post_type=attachment&feed=rss2', '/?name=%s&post_type=any&feed=atom', '/?attachment=%s&page=9&feed=rss2' ) as $shape ) {
				$urls[] = sprintf( $shape, $name );
			}
			$urls[] = '/' . substr( $name, 0, 6 ) . '/';   // WordPress completes half a name
			$out[ "embed data {$name}" ] = $this->rest( '/oembed/1.0/embed', array( 'url' => home_url( "/{$name}/" ) ) )[1];
		}
		$who = (int) $this->ids['user'];
		foreach ( array( "/?author={$who}", "/?author={$who}&feed=rss2", "/?author={$who}&embed=true", '/author/alexlogin/', '/author/alexlogin/feed/', '/?author_name=alexlogin&feed=atom', '/feed/', '/?feed=atom', '/?feed=rdf', '/comments/feed/', '/?feed=comments-rss2', '/?feed=rss2&withcomments=1', '/?feed=rss2&post_type=attachment&post_status=inherit', '/?feed=rss2&post_type=any&post_status=any', '/?feed=rss2&post_type[]=attachment&post_type[]=post', '/?feed=rss2&post_type=' . ZRCPT_Receipt::POST_TYPE, '/?s=canary', '/?s=canary&feed=rss2', '/?s=canary&feed=comments-rss2', '/?s=canary&post_type=attachment&feed=rss2', '/' . gmdate( 'Y' ) . '/feed/', '/?category_name=uncategorized', '/?category_name=uncategorized&feed=rss2', '/?post_type=attachment', '/', '/?feed=rss2&orderby=rand&post_type=attachment&post_status=inherit', '/?favicon=1&category_name=uncategorized', '/?robots=1&feed=rss2', '/?favicon=1&feed=comments-rss2', '/?robots=1&attachment_id=' . $this->ids['file'] ) as $u ) {
			$urls[] = $u;
		}
		foreach ( array_unique( $urls ) as $u ) {
			$out[ $u ] = $this->ask( $u );
		}
		foreach ( array( 'media', 'users', 'pages', 'posts', 'comments', 'search', 'categories', 'types', 'statuses' ) as $list ) {
			$args = 'search' === $list ? array( 'search' => 'canary' ) : array( 'per_page' => 100 );
			foreach ( array( 'GET', 'HEAD' ) as $method ) {
				$out[ "{$method} /wp/v2/{$list}" ] = $this->rest( "/wp/v2/{$list}", $args, $method, true )[1];
			}
			$out[ "/WP/V2/{$list}" ] = $this->rest( "/WP/V2/{$list}", $args )[1];
		}
		$batch = new WP_REST_Request( 'POST', '/batch/v1' );
		$batch->set_body_params( array( 'requests' => array( array( 'path' => '/wp/v2/media/' . $this->ids['file'], 'method' => 'PUT', 'body' => array() ), array( 'path' => '/wp/v2/users', 'method' => 'POST' ) ) ) );
		$out['a batch'] = (string) wp_json_encode( rest_do_request( $batch )->get_data() );
		return $out;
	}

	/** The answers that hold a word of one of these kinds the question did not hold itself: [ "kind: question", … ]. */
	private function told( array $answers, array $kinds ): array {
		$kinds['receipt link'] = '/' . preg_quote( $this->token, '/' ) . '/';
		$out                   = array();
		foreach ( $answers as $asked => $said ) {
			foreach ( $kinds as $kind => $pattern ) {
				preg_match_all( $pattern, html_entity_decode( str_replace( '\/', '/', (string) $said ) ), $m );
				if ( array_filter( $m[0], static function ( $word ) use ( $asked ) { return false === stripos( (string) $asked, $word ); } ) ) {
					$out[] = "{$kind}: {$asked}";
				}
			}
		}
		return $out;
	}

	/* ================================================================== a stranger */

	public function test_a_closed_site_tells_a_stranger_nothing(): void {
		$this->assertStringContainsString( '-', $this->token, 'the receipt has a link of its own' );
		$answers = $this->scan();
		$this->assertGreaterThan( 500, count( $answers ) );
		$this->assertSame( array(), $this->told( $answers, self::NEVER + self::PUBLIC_WORDS ) );
	}

	/** The scan sees what it looks for: to the team the same questions tell of everything WordPress keeps. */
	public function test_the_scan_is_not_blind(): void {
		wp_set_current_user( 1 );
		$told = $this->told( $this->scan(), self::NEVER + self::PUBLIC_WORDS );
		foreach ( array( 'file' => array( 'feed=', '/wp/v2/media', '/?p=' ), 'person' => array( '/feed/', '/wp/v2/users' ), 'talk' => array( '/comments/feed/', '/wp/v2/comments' ), 'receipt link' => array( '/comments/feed/' ), 'page' => array( '/?p=', '/pageca/', '/wp/v2/pages' ), 'post' => array( '/oldpostname/', '/feed/', '/wp/v2/posts', 'embed data' ) ) as $kind => $roads ) {
			foreach ( $roads as $road ) {
				$this->assertNotEmpty( array_filter( $told, static function ( $one ) use ( $kind, $road ) { return 0 === strpos( $one, "{$kind}: " ) && false !== strpos( $one, $road ); } ), "{$kind} by {$road}" );
			}
		}
	}

	public function test_a_hidden_item_reads_like_an_address_that_does_not_exist(): void {
		$none = str_replace( 'nothing-here', 'X', $this->ask( '/nothing-here/' ) );
		foreach ( array( 'pagecanary-hours', 'postcanary-news', 'filecanary-one', 'filecanary-team', 'privcanary', 'receiptcanary', 'oldfilename' ) as $name ) {
			$this->assertSame( $none, str_replace( $name, 'X', $this->ask( "/{$name}/" ) ), $name );
			$this->assertSame( 'Location: ', strtok( $this->ask( "/{$name}" ), "\n" ), "{$name}, without the slash: not even that" );
			$this->assertTrue( is_404() );
		}
	}

	public function test_a_site_with_public_pages_tells_of_them_and_of_nothing_else(): void {
		$this->public_pages( true );
		$answers = $this->scan();
		$this->assertSame( array(), $this->told( $answers, self::NEVER ) );
		foreach ( array(
			'/pagecanary-hours/' => 'Pagetextcanary', '/postcanary-news/' => 'Posttextcanary', '/feed/' => 'Posttextcanary', '/?category_name=uncategorized&feed=rss2' => 'Postcanary news', '/?s=canary&feed=rss2' => 'Pagecanary hours',
			'/?p=' . $this->ids['post'] => '/postcanary-news/', '/oldpostname/' => '/postcanary-news/', '/pageca/' => '/pagecanary-hours/', 'GET /wp/v2/pages' => 'Pagetextcanary', 'GET /wp/v2/posts' => 'Posttextcanary', 'GET /wp/v2/search' => 'Pagecanary hours',
			'embed data postcanary-news' => 'Postcanary news',
		) as $asked => $word ) {
			$this->assertStringContainsString( $word, str_replace( '\/', '/', $answers[ $asked ] ), "still there: {$asked}" );
		}
		$this->assertStringContainsString( get_bloginfo( 'name' ), $answers['embed data postcanary-news'], 'written by the business' );
		$this->assertStringContainsString( '<dc:creator><![CDATA[' . get_bloginfo( 'name' ) . ']]>', $answers['/feed/'] );
	}

	public function test_a_refused_list_says_so_with_a_status_in_a_batch_too(): void {
		foreach ( array( '/wp/v2', '/wp/v2/media', '/wp/v2/users/1', '/wp/v2/pages', '/wp/v2/comments', '/wp/v2/types', '/oembed/1.0/embed', '/oembed/1.0/proxy' ) as $route ) {
			list( $status, $said ) = $this->rest( $route, array( 'url' => home_url( '/' ) ) );
			$this->assertSame( 401, $status, $route );
			$this->assertStringContainsString( 'rest_not_logged_in', $said, $route );
		}
		$no = ZDZ_Visitor_Door::lists( null, null, new WP_REST_Request( 'GET', '/wp/v2/media' ) );
		$this->assertInstanceOf( WP_REST_Response::class, $no, 'a WP_Error would end a batch in a fatal error' );
		$this->assertStringContainsString( 'no-cache', $no->get_headers()['Cache-Control'], 'no cache keeps the refusal' );
		$this->assertNull( ZDZ_Visitor_Door::lists( null, null, new WP_REST_Request( 'GET', '/' . ZDZ_REST_NS . '/magic-link-status' ) ), 'the apps\' own routes have rules of their own' );
		$this->assertNull( ZDZ_Visitor_Door::lists( null, null, new WP_REST_Request( 'GET', '/wp/v2x/media' ) ) );
		$this->assertSame( 'x', ZDZ_Visitor_Door::lists( 'x', null, new WP_REST_Request( 'GET', '/wp/v2/media' ) ), 'an answer given before stands' );
	}

	public function test_the_trackback_page_is_closed_for_everybody(): void {
		foreach ( array( 0, 1, (int) $this->ids['user'] ) as $uid ) {
			wp_set_current_user( $uid );
			foreach ( array( '/?tb=1&p=' . $this->ids['receipt'], '/?tb=0', '/postcanary-news/trackback/' ) as $url ) {
				$this->assertSame( 'died: There is nothing at this address.', $this->ask( $url ), "{$uid}: {$url}" );
			}
		}
	}

	public function test_comments_and_pings(): void {
		$say = function ( string $on ) {
			$r = wp_handle_comment_submission( array( 'comment_post_ID' => $this->ids[ $on ], 'author' => 'Sam Example', 'email' => 'sam@example.com', 'comment' => 'Hello ' . wp_generate_password( 8, false ) ) );
			return is_wp_error( $r ) ? $r->get_error_code() : 'taken';
		};
		$has = static function () { return array_intersect( array( 'pingback.ping', 'pingback.extensions.getPingbacks', 'mt.getTrackbackPings' ), array_keys( apply_filters( 'xmlrpc_methods', array( 'pingback.ping' => 1, 'pingback.extensions.getPingbacks' => 1, 'mt.getTrackbackPings' => 1, 'wp.getPost' => 1 ) ) ) ); };
		$this->assertSame( array( 'comment_closed', 'comment_closed' ), array( $say( 'post' ), $say( 'file' ) ) );
		$this->assertFalse( pings_open( $this->ids['post'] ) );
		$this->assertSame( array(), $has() );
		$this->public_pages( true );
		$this->assertSame( 'comment_closed', $say( 'post' ), 'public pages alone take no comments' );
		add_filter( 'zdz_visitors_may_see', static function ( $may, $what ) { return 'people' === $what; }, 10, 2 );
		$this->assertSame( array( 'taken', 'comment_closed' ), array( $say( 'post' ), $say( 'file' ) ), 'a blog with its people shown' );
		$this->assertCount( 2, $has(), 'trackbacks stay closed' );
	}

	public function test_the_sitemap_is_where_the_public_pages_are(): void {
		$this->assertFalse( apply_filters( 'wp_sitemaps_enabled', true ) );
		$this->assertFalse( apply_filters( 'wp_sitemaps_add_provider', 'P', 'users' ) );
		$this->public_pages( true );
		$this->assertTrue( apply_filters( 'wp_sitemaps_enabled', true ) );
		$this->assertFalse( apply_filters( 'wp_sitemaps_enabled', false ), 'a site that asks not to be listed has none' );
		$this->assertFalse( apply_filters( 'wp_sitemaps_add_provider', 'P', 'users' ), 'never the people' );
		$this->assertSame( 'P', apply_filters( 'wp_sitemaps_add_provider', 'P', 'posts' ) );
	}

	/* ================================================================== the sign-in page asks the same */

	public function test_what_opens_without_signing_in(): void {
		$opens = function ( string $url ) { $this->go_to( $url ); return ZDZ_Visitor_Door::opens(); };
		$all   = array( '/', '/pagecanary-hours/', '/postcanary-news/', '/?category_name=uncategorized', '/feed/', '/?s=canary', '/robots.txt', '/filecanary-one/', '/author/alexlogin/', '/privcanary/', '/nothing-here/', '/vault/some-paper/', '/receipt/' . $this->token . '/', '/?zest_doc=5', '/?p=' . $this->ids['receipt'], '/comments/feed/' );
		$this->assertSame( array(), array_values( array_filter( $all, $opens ) ), 'a closed site opens nothing' );
		$this->public_pages( true );
		$this->assertSame( array( '/pagecanary-hours/', '/postcanary-news/', '/?category_name=uncategorized', '/feed/', '/?s=canary', '/robots.txt' ), array_values( array_filter( $all, $opens ) ), 'the published pages, never the home address or an app\'s' );
		self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Login', 'post_name' => 'login' ) );
		$this->go_to( '/login/' );
		$this->assertTrue( is_page( 'login' ), 'the sign-in page is found' );
		$this->public_pages( false );
		$this->go_to( '/login/' );
		$this->assertTrue( is_page( 'login' ), 'on a closed site too' );
	}

	/** A link that lost a letter on its way is known for one of ours: its reader is told, and does not meet the team's sign-in page. */
	public function test_a_link_to_a_document_that_was_cut_is_known(): void {
		$t   = str_repeat( 'a', 43 );
		$cut = function ( string $path ) { $this->go_to( $path ); $_SERVER['REQUEST_URI'] = $path; return ZKV_Ext_Links::is_cut(); };
		foreach ( array( '/vault/l/' . substr( $t, 1 ) . '/', "/vault/l/{$t}.", "/vault/l/{$t})/" ) as $path ) {
			$this->assertTrue( $cut( $path ), $path );
		}
		foreach ( array( "/vault/l/{$t}/", "/vault/l/{$t}/file", '/vault/some-paper/', '/nothing-here/', '/vault/l2/' . $t . '/x/' ) as $path ) {
			$this->assertFalse( $cut( $path ), $path );
		}
	}

	public function test_a_front_page_and_a_posts_page_of_the_websites_own(): void {
		$front = $this->ids['page'];
		$blog  = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Newscanary', 'post_name' => 'news' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );
		update_option( 'page_for_posts', $blog );
		$this->go_to( '/' );
		$this->assertSame( array( true, false, false ), array( is_front_page(), is_404(), ZDZ_Visitor_Door::opens() ), 'the home address is the app\'s, and an app may answer it itself' );
		$this->go_to( '/vault/some-paper/' );
		$this->assertSame( array( false, false ), array( is_404(), ZDZ_Visitor_Door::opens() ), 'so is an address of an app' );
		$this->assertStringNotContainsString( 'canary', str_replace( 'pagecanary-hours', '', $this->ask( '/pagecanary-hours/' ) ) );
		$this->assertStringNotContainsStringIgnoringCase( 'newscanary', $this->ask( '/news/' ) );
		$this->public_pages( true );
		$this->go_to( '/news/' );
		$this->assertTrue( ZDZ_Visitor_Door::opens(), 'the page of the posts' );
		$this->go_to( '/' );
		$this->assertFalse( ZDZ_Visitor_Door::opens(), 'still the app\'s' );
	}

	public function test_a_site_can_open_one_page_or_its_files(): void {
		$page = $this->ids['page'];
		add_filter( 'zdz_visitors_may_see', static function ( $may, $what, $post ) use ( $page ) { return 'pages' === $what && $post && $page === $post->ID; }, 10, 3 );
		$this->assertStringContainsString( 'Pagetextcanary', $this->ask( '/pagecanary-hours/' ) );
		$this->assertStringNotContainsString( 'ostcanary n', $this->ask( '/postcanary-news/' ) );
		$this->assertSame( 401, $this->rest( '/wp/v2/pages' )[0], 'one page is no list' );
		remove_all_filters( 'zdz_visitors_may_see' );
		add_filter( 'zdz_visitors_may_see', static function ( $may, $what ) { return 'files' === $what; }, 10, 2 );
		list( $status, $said ) = $this->rest( '/wp/v2/media', array( 'per_page' => 100 ) );
		$this->assertSame( array( 200, true, false ), array( $status, str_contains( $said, 'filecanary-one' ), str_contains( $said, 'filecanary-team' ) ), 'a gallery, without the team\'s own' );
		$this->assertSame( array( 401, 401 ), array( $this->rest( '/wp/v2/users' )[0], $this->rest( '/wp/v2/pages' )[0] ) );
		remove_all_filters( 'zdz_visitors_may_see' );
		add_filter( 'zdz_visitors_may_see', static function () { return 1; } );
		$this->assertSame( 401, $this->rest( '/wp/v2/media' )[0], 'only a plain yes opens it' );
	}

	/* ================================================================== somebody signed in */

	public function test_somebody_signed_in_gets_what_wordpress_gives(): void {
		wp_set_current_user( 1 );
		foreach ( array( '/wp/v2/media' => 'filecanary-one', '/wp/v2/users' => 'alexlogin', '/wp/v2/comments' => 'Talkcanary' ) as $route => $word ) {
			$this->assertStringContainsString( $word, $this->rest( $route, array( 'per_page' => 100 ) )[1], $route );
		}
		$this->assertStringContainsString( 'Pagecanary hours', $this->ask( '/pagecanary-hours/' ) );
		$this->go_to( '/author/alexlogin/' );
		$this->assertTrue( is_author() );
		$this->assertStringContainsString( 'Alex Personcanary', $this->ask( '/feed/' ), 'the writer is named to the team' );
		$this->assertTrue( comments_open( $this->ids['post'] ) );
		$this->go_to( '/?attachment_id=' . $this->ids['file'] );
		$this->assertFalse( is_404() );
	}

	/** WP-Cron and the command line are the site itself, not a visitor. */
	public function test_the_sites_own_work_is_no_visitor(): void {
		add_filter( 'wp_doing_cron', '__return_true' );
		$status = $this->rest( '/wp/v2/media' )[0];
		remove_filter( 'wp_doing_cron', '__return_true' );
		$this->assertSame( 200, $status );
		$this->assertSame( 401, $this->rest( '/wp/v2/media' )[0] );
	}
}
