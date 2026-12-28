<?php
/**
 * Receipts: a receipt's photos load through the receipt's own link (ZRCPT_Photo_Route).
 *
 *   1. which files are routed: the Camera's own names, every photo, or none;
 *   2. every way a receipt writes an address maps to its file inside uploads, and nothing else does;
 *   3. the page as sent: each routed photo becomes /receipt/<token>/?photo=<id>; the rest, and the stored receipt, stay;
 *   4. a photo request: the page's own checks, only a file that page shows, and misses that look the same;
 *   5. Review & Approve shows the same, and still names a photo by its stored address.
 *
 * Runs in its own process.
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/receipts-wp-doubles.php';
$root = dirname( __DIR__, 2 );
require $root . '/zorderz/inc/class-zdz-share-link.php';
require $root . '/zorderz-apps/apps/receipts/app.php';

$R  = ZRCPT_Receipt::get_instance();
$W  = 'ZRCPT_Test_WP';
$up = zrcpt_test_uploads();
$MO = '2026/03';
$N  = 1772000000000;
$A  = "photo-{$N}.jpg";                       // the Camera's, on the CDN in the receipt
$B  = 'photo-' . ( $N + 1 ) . '-scaled.jpg';  // another, on this site, with a query
$C  = 'photo-' . ( $N + 2 ) . '.jpg';         // named in the receipt, not on disk
$D  = 'photo-' . ( $N + 3 ) . '.jpg';         // on disk, not in the receipt
$PH = "IMG_{$N}.jpg";                         // a phone's photo
foreach ( array( $A => 'JPEG-A', $B => 'JPEG-B', $D => 'JPEG-D', $PH => 'JPEG-PH' ) as $f => $bytes ) {
	file_put_contents( "$up/$MO/$f", $bytes );
}
$CDN  = 'https://cdn.example.com';
$SITE = 'https://app.example.com';
$UP   = '/wp-content/uploads';
ZRCPT_Test_WP::$options['zrcpt_options']           = array( 'cdn_base_url' => $CDN );
ZRCPT_Test_WP::$options['zrcpt_approval_cutoff_gmt'] = '2026-01-01 00:00:00';
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$RL = 'zdz_share_rl_' . md5( 'receipt|203.0.113.7' );
$id = static function ( string $f, int $post = 101 ) use ( $MO ) { return ZRCPT_Photo_Route::id_for( "$MO/$f", ZRCPT_Receipt::photo_key( $post ) ); };

/* 1. the routed names */
$names = array(
	"$MO/photo-{$N}.jpg" => true, "$MO/photo-{$N}-300x225.jpg" => true, "$MO/photo-{$N}-scaled.jpg" => true, "$MO/photo-{$N}-1.JPG" => true,
	"$MO/photo-{$N}.png" => true, "$MO/photo-{$N}.webp" => true, "$MO/photo-{$N}.HEIC" => true, "$MO/IMG_1234.jpg" => false, "$MO/photo-123.jpg" => false,
	"$MO/xphoto-{$N}.jpg" => false, "$MO/sub/photo-{$N}.jpg" => false, "other/photo-{$N}.jpg" => false, "$MO/photo-{$N}.gif" => false, "$MO/photo-{$N}.jpg.php" => false,
	"$MO/zdz-" . str_repeat( 'a1', 16 ) . '.jpg' => true, "$MO/zdz-" . str_repeat( 'a1', 16 ) . '-300x225.jpg' => true, "$MO/zdz-a1a1.jpg" => false, "$MO/xzdz-" . str_repeat( 'a1', 16 ) . '.jpg' => false,
);
foreach ( $names as $rel => $want ) {
	check( $want === (bool) preg_match( ZRCPT_Photo_Route::pattern(), $rel ), "the stored names: $rel" );
}
ZRCPT_Test_WP::$options['zrcpt_options']['photo_route'] = 'all';
check( 1 === preg_match( ZRCPT_Photo_Route::pattern(), "$MO/IMG_1234.jpg" ) && 0 === preg_match( ZRCPT_Photo_Route::pattern(), "$MO/invoice.pdf" ), 'every photo, and only photos' );
ZRCPT_Test_WP::$options['zrcpt_options']['photo_route'] = 'off';
check( null === ZRCPT_Photo_Route::env(), 'off: nothing is routed' );
ZRCPT_Test_WP::$options['zrcpt_options']['photo_route'] = 'nonsense';
check( 'camera' === ZRCPT_Photo_Route::mode(), 'an unknown choice is the default one' );
unset( ZRCPT_Test_WP::$options['zrcpt_options']['photo_route'] );
$broken = static function () { return '#unclosed'; };
add_filter( 'zrcpt_photo_route_pattern', $broken );
check( ZRCPT_Photo_Route::PATTERN === ZRCPT_Photo_Route::pattern(), 'a broken pattern from the filter falls back to our own' );
remove_filter( 'zrcpt_photo_route_pattern', $broken );

/* 2. addresses to files */
$env = ZRCPT_Photo_Route::env();
$H   = $env['hosts'];
check( $UP === $env['base_path'] && isset( $H['app.example.com'], $H['www.app.example.com'], $H['cdn.example.com'] ), 'the site, with www, and the CDN count', array_keys( $H ) );
foreach ( array(
	"$SITE$UP/$MO/$A", "http://app.example.com$UP/$MO/$A", "//app.example.com$UP/$MO/$A", "$UP/$MO/$A", "$CDN$UP/$MO/$A", "https://APP.example.com:443$UP/$MO/$A",
	"$SITE$UP/$MO/$A?ver=2#top", "$SITE$UP/$MO/$A?a=1&amp;b=2", str_replace( '/', '\\/', "$SITE$UP/$MO/$A" ), "https://www.app.example.com$UP/$MO/$A", "$SITE$UP/$MO/photo-{$N}%2Ejpg",
) as $u ) {
	check( "$MO/$A" === ZRCPT_Photo_Route::rel_path( $u, $H, $UP ), "maps to its file: $u" );
}
foreach ( array(
	"https://other.example.net$UP/$MO/$A", "https://app.example.com.example.net$UP/$MO/$A", "https://user@app.example.com$UP/$MO/$A", "$SITE$UP/../wp-config.php",
	"$SITE$UP/$MO/%2e%2e/%2e%2e/x.jpg", "$SITE$UP//$MO/$A", "$SITE$UP/$MO/./$A", "$SITE/wp-content/uploadsX/$MO/$A", "javascript:$UP/$MO/$A", "$MO/$A", '', "$SITE$UP/", "$SITE$UP/$MO/a%5Cb.jpg", "$SITE$UP/$MO/a%00b.jpg",
) as $u ) {
	check( '' === ZRCPT_Photo_Route::rel_path( $u, $H, $UP ), "maps to nothing: $u" );
}
$H2 = ZRCPT_Photo_Route::env( "$CDN/shop" )['hosts'];
check( "$MO/$A" === ZRCPT_Photo_Route::rel_path( "$CDN/shop$UP/$MO/$A", $H2, $UP ) && '' === ZRCPT_Photo_Route::rel_path( "$CDN$UP/$MO/$A", $H2, $UP ), 'a CDN address with a path: that path is taken off, and needed' );
$hosts = static function ( $h ) { $h[] = 'site-on-its-host.example.org'; $h[] = 'bad host!'; return $h; };
add_filter( 'zrcpt_photo_route_hosts', $hosts );
check( isset( ZRCPT_Photo_Route::env()['hosts']['site-on-its-host.example.org'] ) && ! isset( ZRCPT_Photo_Route::env()['hosts']['bad host!'] ), 'the hosting\'s own name for the site can be added' );
remove_filter( 'zrcpt_photo_route_hosts', $hosts );
check( '' === ZRCPT_Photo_Route::disk_path( "$MO/$C", $up ) && '' !== ZRCPT_Photo_Route::disk_path( "$MO/$A", $up ) && '' === ZRCPT_Photo_Route::disk_path( '../../../../../../etc/hostname', $up ), 'a real file inside uploads only' );

/* 3. the page as sent */
$a    = "$SITE$UP/$MO/$A";
$HTML = '<!doctype html><html><head><meta property="og:image" content="' . "$CDN$UP/$MO/$A" . '"></head><body><div class="gallery">'
	. '<div class="gallery-item"><img src="' . "$CDN$UP/$MO/$A" . '" alt="1"></div><div class="gallery-item"><img src="' . "$SITE$UP/$MO/$B" . '?ver=1&amp;x=2" alt="2"></div>'
	. '<div class="gallery-item"><img src="' . "$SITE$UP/$MO/$PH" . '" alt="3"></div><div class="gallery-item"><img src="' . "$SITE$UP/$MO/$C" . '" alt="4"></div></div><div class="gallery-note">4 photos</div>'
	. '<img srcset="' . "$CDN$UP/$MO/$A 1x, $UP/$MO/$B" . ' 2x"><div style="background:url(' . "$UP/$MO/$A" . ')"></div><div style="background:url(&quot;' . $a . '?v=1&quot;)"></div>'
	. '<script type="application/json">["' . str_replace( '/', '\\/', $a ) . '"]</script>';
$KEEP = '<a href="https://other.example.net' . "$UP/$MO/$A" . '">x</a><a href="https://other.example.net/mirror' . "$UP/$MO/$A" . '">y</a>'
	. '<img src="https://proxy.example.net/?url=' . $a . '&amp;w=300"><a href="https://share.example.net/s?u=' . $a . '">s</a><a href="https://other.example.net/#' . $a . '">f</a>'
	. '<img src="https://collage.example.net/?photos=x.jpg,' . $a . '"><a href="https://share.example.net/?u=(' . $a . ')">p</a><a href="https://share.example.net/?u=&quot;' . $a . '&quot;">q</a>'
	. "<a href=\"https://share.example.net/?u='" . $a . "'\">r</a><p>see " . $a . '@example.net</p><img src=' . $a . ' alt="unquoted"></body></html>';
$TOK = 'amber-river-stone-lake';
ZRCPT_Test_WP::post( 101, array( '_receipt_html' => $HTML . $KEEP, '_share_token' => $TOK, '_approved_at' => '2026-03-02 12:00:00', '_approved_html_hash' => hash( 'sha256', $HTML . $KEEP ) ) );
$to  = "$SITE/receipt/$TOK/?photo=";
$out = $R->receipt_page_photos( 101, $HTML . $KEEP );
$exp = strtr( $HTML, array(
	'"' . "$CDN$UP/$MO/$A" . '"'                    => '"' . $to . $id( $A ) . '"',
	"$SITE$UP/$MO/$B?ver=1&amp;x=2"                 => $to . $id( $B ),
	"\"$CDN$UP/$MO/$A 1x, $UP/$MO/$B 2x\""          => '"' . $to . $id( $A ) . ' 1x, ' . $to . $id( $B ) . ' 2x"',
	"url($UP/$MO/$A)"                               => 'url(' . $to . $id( $A ) . ')',
	"&quot;$a?v=1&quot;"                            => '&quot;' . $to . $id( $A ) . '&quot;',
	'"' . str_replace( '/', '\\/', $a ) . '"'       => '"' . str_replace( '/', '\\/', $to . $id( $A ) ) . '"',
) );
check( $exp . $KEEP === $out, 'each routed photo becomes the receipt\'s own link; an address inside another address, another site\'s, a phone\'s photo and a missing file stay as they were', $out );
check( $HTML . $KEEP === get_post_meta( 101, '_receipt_html', true ), 'the stored receipt is untouched: its approval still matches' );
check( '' === $R->receipt_page_photos( 101, '' ), 'an empty page stays empty' );

/* 4. a photo request */
$page = '<div class="gallery"><div class="gallery-item"><img src="' . "$CDN$UP/$MO/$A" . '"></div><div class="gallery-item"><img src="' . "$SITE$UP/$MO/$B" . '"></div>'
	. '<div class="gallery-item"><img src="' . "$SITE$UP/$MO/$PH" . '"></div><div class="gallery-item"><img src="' . "$SITE$UP/$MO/$C" . '"></div></div><div class="gallery-note">x</div>';
$page = ZRCPT_Finalize::sanitize( $page );
$make = static function ( int $post, string $token, array $meta = array(), array $fields = array() ) use ( $page ) {
	ZRCPT_Test_WP::post( $post, $meta + array( '_receipt_html' => $page, '_share_token' => $token, '_zrcpt_sanitized' => ZRCPT_Receipt::SANITIZE_REV . ':' . hash( 'sha256', $page ), '_approved_at' => '2026-03-02 12:00:00' ), $fields );
};
$make( 101, $TOK );
$ask   = static function ( string $token, string $pid ) use ( $R ) { return $R->receipt_photo_answer( $token, $pid )['status']; };
$count = static function () use ( $RL ) { return (int) get_transient( $RL ); };
check( array( 'status' => 200, 'file' => realpath( "$up/$MO/$A" ) ) === $R->receipt_photo_answer( $TOK, $id( $A ) ), 'a photo of this receipt: its file' );
check( 200 === $ask( $TOK, strtoupper( $id( $B ) ) ) && 0 === $count(), 'the id in capitals works too, and an answered photo is not counted' );
check( $id( $A, 101 ) !== $id( $A, 102 ) && 404 === $ask( $TOK, substr( hash( 'sha256', "$MO/$A" ), 0, 16 ) ), 'an id belongs to its receipt, and is not worked out from the file\'s name' );
check( 404 === $ask( $TOK, $id( $PH ) ) && 404 === $ask( $TOK, $id( $D ) ) && 404 === $ask( $TOK, $id( $C ) ) && 404 === $ask( $TOK, '../../x' ), 'a photo that is not routed, not on this receipt, not on disk, or no id at all: 404' );
check( 5 === $count(), 'each miss is counted, as a wrong link is', $count() );
for ( $i = 0; $i < 45; $i++ ) { $ask( $TOK, $id( $A ) ); }
check( 5 === $count(), 'a receipt with many photos never trips the limit' );
check( 404 === $ask( 'wrong-river-stone-lake', $id( $A ) ) && 6 === $count(), 'a link that does not resolve: the same 404, counted' );
set_transient( $RL, 30 );
check( 200 === $ask( $TOK, $id( $A ) ), 'at the limit a real photo is still answered' );
check( 429 === $ask( 'wrong-river-stone-lake', $id( $A ) ) && 429 === $ask( $TOK, $id( $PH ) ) && 30 === $count(), 'at the limit every miss is 429, real link or not' );
delete_transient( $RL );
$make( 102, 'birch-river-stone-lake', array( '_approved_at' => '' ) );
check( 404 === $ask( 'birch-river-stone-lake', $id( $A, 102 ) ), 'a receipt nobody approved or sent: 404 for the public' );
ZRCPT_Test_WP::$uid = 9;
ZRCPT_Test_WP::$caps[9] = array( 'manage_options' );
check( 200 === $ask( 'birch-river-stone-lake', $id( $A, 102 ) ), 'and shown to a person with Receipts, for Review & Approve' );
ZRCPT_Test_WP::$uid = 0;
$make( 103, 'cedar-river-stone-lake', array( '_share_expires_at' => time() - 60 ) );
check( 404 === $ask( 'cedar-river-stone-lake', $id( $A, 103 ) ), 'an expired link opens no photo' );
$make( 104, 'maple-river-stone-lake', array( '_zrcpt_sanitized' => '' ) );
check( 404 === $ask( 'maple-river-stone-lake', $id( $A, 104 ) ), 'a stored page not yet cleaned: none, until its page is opened' );
$make( 105, 'olive-river-stone-lake', array(), array( 'post_name' => '12-example-lane', 'post_date_gmt' => '2025-06-01 10:00:00' ) );
check( 0 === ZRCPT_Receipt::receipt_id_for_token( '12-example-lane' ) && 404 === $ask( '12-example-lane', $id( $A, 105 ) ) && 200 === $ask( 'olive-river-stone-lake', $id( $A, 105 ) ), 'the customer\'s street opens nothing, however old the receipt; its own link does' );

/* 5. Review & Approve */
$json = static function ( callable $fn ) { list( $k, $d ) = ZRCPT_Test_WP::run( $fn ); return 'ok' === $k ? $d : array( 'failed' => $k, 'data' => $d ); };
ZRCPT_Test_WP::$uid = 9;
delete_transient( $RL );
$_POST = array( 'post_id' => 101, 'nonce' => 'nonce' );
$d     = $json( array( $R, 'ajax_receipt_detail' ) );
check( $page === ( $d['html'] ?? null ) && $R->receipt_page_photos( 101, $page ) === ( $d['display_html'] ?? null ), 'the detail carries the stored page (for the approval) and the page as sent (to look at)', array_keys( $d ) );
check( "$CDN$UP/$MO/$A" === ( ( (array) $d['photo_raw'] )[ $to . $id( $A ) ] ?? '' ) && in_array( "$SITE$UP/$MO/$PH", $d['photos'], true ), 'each shown address gives back the stored one' );
$_POST['order'] = wp_json_encode( array_reverse( $d['photos'] ) );
$_POST          = wp_slash( $_POST );
$d2             = $json( array( $R, 'ajax_reorder_photos' ) );
check( true === ( $d2['reordered'] ?? null ) && false !== strpos( (string) ( $d2['display_html'] ?? '' ), $to . $id( $A ) ) && isset( $d2['photo_raw'] ), 'reordering by the stored addresses works, and its answer carries both', array_keys( $d2 ) );
$_POST = wp_slash( array( 'post_id' => 101, 'nonce' => 'nonce', 'urls' => wp_json_encode( array( "$CDN$UP/$MO/$A" ) ) ) );
$d3    = $json( array( $R, 'ajax_remove_photos' ) );
check( 1 === ( $d3['removed_count'] ?? 0 ) && ! in_array( "$CDN$UP/$MO/$A", $d3['photos'], true ) && isset( $d3['display_html'] ), 'so does removing one', array_keys( $d3 ) );
check( 404 === $ask( $TOK, $id( $A ) ), 'a removed photo is not answered any more' );
$plain = ZRCPT_Finalize::sanitize( '<div class="gallery"><div class="gallery-item"><img src="' . "$SITE$UP/$MO/$PH" . '"></div></div><div class="gallery-note">x</div>' );
$make( 106, 'elder-river-stone-lake', array( '_receipt_html' => $plain, '_zrcpt_sanitized' => ZRCPT_Receipt::SANITIZE_REV . ':' . hash( 'sha256', $plain ) ) );
$_POST = array( 'post_id' => 106, 'nonce' => 'nonce' );
$d4    = $json( array( $R, 'ajax_receipt_detail' ) );
check( $d4['html'] === $d4['display_html'] && '{}' === json_encode( $d4['photo_raw'] ), 'no routed photo: the same page, and an empty map' );

check( array() === ZRCPT_Test_WP::$http, 'nothing asked the web' );
finish();
