<?php
/**
 * Receipts: a receipt as a PDF file, and the QR code of its invoice.
 *
 *   1. the QR code: a pinned one (read back by a scanner when it was made), its size by length, and none when too long;
 *   2. the invoice panel: the code of the same link, kept by the sanitizer, none without a link;
 *   3. what the file says: the page's words, in the page's order, its links, the photos, the count of those it lacks;
 *   4. photos: turned as the camera held it, made smaller, none from another site for a test receipt;
 *   5. the letters it can print, and a page it cannot;
 *   6. the file's name, the link beside "Print this page", and the kept copy.
 *
 * Also run by StandaloneScriptsTest.
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/receipts-wp-doubles.php';
$root = dirname( __DIR__, 2 );
require $root . '/zorderz/inc/class-zdz-share-link.php';
function wp_generate_password( $n = 12, $s = true ) { return substr( bin2hex( random_bytes( $n ) ), 0, $n ); }
require $root . '/zorderz-apps/apps/receipts/app.php';
$up = zrcpt_test_uploads();
$GLOBALS['zrcpt_test_temp'] = sys_get_temp_dir() . '/zrcptfile' . bin2hex( random_bytes( 4 ) ) . '/';
mkdir( $GLOBALS['zrcpt_test_temp'], 0700 );
register_shutdown_function( static function () {
	array_map( 'unlink', (array) glob( $GLOBALS['zrcpt_test_temp'] . '*' ) );
	@rmdir( $GLOBALS['zrcpt_test_temp'] );
} );

/** The text of a file as its lines show it, page by page: this writer never packs its text. */
function pdf_lines( string $pdf ): array {
	preg_match_all( '/Td \(((?:[^()\\\\]|\\\\.)*)\) Tj/', $pdf, $m );
	return array_map( static function ( $s ) { return (string) iconv( 'Windows-1252', 'UTF-8', stripslashes( $s ) ); }, $m[1] );
}

/* 1. the code */
$m = ZRCPT_QR::matrix( 'https://example.com/' );
check( 25 === count( $m ) && 'b495295b3511' === substr( hash( 'sha256', implode( "\n", array_map( 'implode', $m ) ) ), 0, 12 ), 'the code of a short address is the pinned one', substr( hash( 'sha256', implode( "\n", array_map( 'implode', $m ) ) ), 0, 12 ) );
check( 21 === count( ZRCPT_QR::matrix( str_repeat( 'a', 14 ) ) ) && 25 === count( ZRCPT_QR::matrix( str_repeat( 'a', 15 ) ) ) && 57 === count( ZRCPT_QR::matrix( str_repeat( 'a', 213 ) ) ) && 77 === count( ZRCPT_QR::matrix( str_repeat( 'a', 412 ) ) ), 'its size follows the length' );
check( array() === ZRCPT_QR::matrix( str_repeat( 'a', 413 ) ) && array() === ZRCPT_QR::matrix( '' ) && '' === ZRCPT_QR::svg( '', 100, 'x' ), 'no code for an empty text or one that is too long' );

/* 2. the invoice panel */
$link  = 'https://billing.example.com/#/link/abc123';
$panel = ZRCPT_Finalize::build_paid_panel( array( 'invoice_url' => $link, 'invoice_numbers' => array( '1001' ) ) );
check( false !== strpos( $panel, ZRCPT_QR::svg( $link, 132, 'Scan to open your invoice' ) ) && false !== strpos( $panel, '>Scan to open your invoice</p>' ), 'the panel has the code of its own link, and says what it is' );
check( ZRCPT_Finalize::sanitize( $panel ) === $panel, 'the sanitizer keeps it as it is' );
check( false === strpos( ZRCPT_Finalize::build_paid_panel( array( 'invoice_url' => 'https://billing.example.com/#/invoice/1', 'invoice_numbers' => array( '1001' ) ) ), '<svg' ), 'no code for an address that opens for no customer' );
check( false === strpos( ZRCPT_Finalize::build_paid_panel( array( 'invoice_url' => 'https://example.com/' . str_repeat( 'a', 500 ) ) ), 'Scan to open' ), 'an address too long for a code: the panel without one' );

/* 3. what the file says */
$pic = static function ( string $name, int $w, int $h ) use ( $up ) {
	$im = imagecreatetruecolor( $w, $h );
	imagefilledrectangle( $im, 0, 0, (int) ( $w / 2 ), (int) ( $h / 2 ), imagecolorallocate( $im, 255, 0, 0 ) ); // red at the top left
	imagejpeg( $im, "$up/2026/03/$name", 95 );
	return home_url( '/wp-content/uploads/2026/03/' . $name );
};
$urls = array( $pic( 'photo-1700000000001.jpg', 2400, 1800 ), $pic( 'photo-1700000000002.jpg', 600, 800 ), 'https://elsewhere.example.net/gone.jpg' );
$html = ZRCPT_Writer::page( array(
	'address_short' => '12 Sample Street',
	'headline'      => 'Completed for this job: 12 units.',
	'intro'         => 'Made with "oak" & café tiles, 3″ wide.',
	'photos_link'   => array( 'See the photos (', '3', ')' ),
	'sections'      => array( array( 'heading' => 'What was done', 'items' => array( 'Table', 'Chairs (4)' ) ) ),
	'cards'         => array( array( 'title' => 'Example rug', 'url' => 'https://example.com/rug', 'documents' => array( array( 'name' => 'Care sheet', 'note' => 'Hand wash only' ) ) ) ),
	'card_headings' => array( 'documents' => 'Documents' ),
), array( 'install_date' => 'March 20, 2026', 'photo_urls' => $urls, 'contact' => array( 'phone' => '555-0100' ), 'closing_line' => 'Tax included.' ) );
$html = ZRCPT_Finalize::sanitize( ZRCPT_Finalize::finalize_html( $html, array( 'photo_urls' => $urls, 'invoice_url' => $link, 'invoice_numbers' => array( '1001' ) ) ) );
$id   = wp_insert_post( array( 'post_type' => ZRCPT_Receipt::POST_TYPE, 'post_title' => 'A receipt', 'post_status' => 'publish' ) );
update_post_meta( $id, '_address_short', '12 Sample Street' );
$inst = ZRCPT_Receipt::get_instance();
$pdf  = $inst->receipt_file( $id, $html );
$all  = pdf_lines( $pdf );
check( 0 === strpos( $pdf, '%PDF-1.4' ) && "%%EOF\n" === substr( $pdf, -6 ), 'a PDF file' );
$order = array( 'Completed Work', '12 Sample Street', 'Work completed: March 20, 2026', 'Completed for this job: 12 units.', 'Made with "oak" & café tiles, 3" wide.', 'What was done', 'Table', 'Chairs (4)', 'Example rug', 'Care sheet: Hand wash only', 'Tax included.', '555-0100', 'Your Invoice', 'Invoice number: 1001', $link, 'Scan to open your invoice', 'Photos (full size)', '1 photo is not in this file. It is on the receipt\'s page.', 'This receipt online:', ZRCPT_Receipt::receipt_share_url( $id ) );
$at    = -1;
$lost  = '';
foreach ( $order as $want ) {
	$found = array_keys( array_slice( $all, $at + 1, null, true ), $want, true );
	if ( ! $found ) {
		$lost = $want;
		break;
	}
	$at = $found[0];
}
check( '' === $lost, 'the page\'s words in the page\'s order', array( $lost, $all ) );
check( ! array_filter( $all, static function ( $l ) { return false !== strpos( $l, 'See the photos' ) || false !== strpos( $l, 'Print this page' ) || false !== strpos( $l, 'Tap a photo' ); } ), 'nothing that only a screen can do' );
check( false !== strpos( $pdf, '/URI (' . $link . ')' ) && false !== strpos( $pdf, '/URI (https://example.com/rug)' ), 'its links open' );
check( 2 === substr_count( $pdf, '/Filter /DCTDecode' ) && false !== strpos( $pdf, '/Width 1100 /Height 825' ) && false !== strpos( $pdf, '/Width 600 /Height 800' ), 'each photo once, the large one made smaller' );
check( $all && 'Page 1 of ' === substr( array_values( preg_grep( '/^Page 1 of/', $all ) )[0] ?? '', 0, 10 ), 'its pages are numbered' );

/* 4. photos */
$raw = (string) file_get_contents( "$up/2026/03/photo-1700000000001.jpg" );
$mm  = "MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00%s\x00\x00\x00\x00\x00\x00";
$with = static function ( int $o ) use ( $raw, $mm ) {
	$e = "Exif\x00\x00" . sprintf( $mm, chr( $o ) );
	return substr( $raw, 0, 2 ) . "\xFF\xE1" . pack( 'n', strlen( $e ) + 2 ) . $e . substr( $raw, 2 );
};
// where the red quarter is once the photo is upright, by the camera's note
foreach ( array( 1 => 'tl', 2 => 'tr', 3 => 'br', 4 => 'bl', 5 => 'tl', 6 => 'tr', 7 => 'br', 8 => 'bl' ) as $o => $corner ) {
	$got = ZRCPT_Receipt_File::jpeg( $with( $o ), 400 );
	$im  = imagecreatefromstring( $got['data'] );
	$is  = '';
	foreach ( array( 'tl' => array( .2, .2 ), 'tr' => array( .8, .2 ), 'bl' => array( .2, .8 ), 'br' => array( .8, .8 ) ) as $k => $p ) {
		$c   = imagecolorat( $im, (int) ( $got['w'] * $p[0] ), (int) ( $got['h'] * $p[1] ) );
		$is .= ( $c >> 16 & 255 ) > 128 ? $k : '';
	}
	check( $corner === $is && ( $o > 4 ) === ( $got['h'] > $got['w'] ) && 400 === max( $got['w'], $got['h'] ), "a photo saved turned ($o) is upright", array( $is, $got['w'], $got['h'] ) );
}
check( null === ZRCPT_Receipt_File::jpeg( 'not a picture', 400 ), 'bytes that are no picture' );
$asked = array();
ZRCPT_Test_WP::$web = static function ( $method, $url ) use ( &$asked, $raw ) { $asked[] = $url; return array( 200, $raw ); };
$one = array( 'url' => '', 'name' => 'Example Co' );
$p   = '<body><div class="gallery"><div class="gallery-item"><img src="https://photos.example.net/a.jpg"></div></div></body>';
check( 1 === substr_count( ZRCPT_Receipt_File::make( $p, $one ), '/DCTDecode' ) && array( 'https://photos.example.net/a.jpg' ) === $asked, 'a photo of another address is fetched' );
$no = ZRCPT_Receipt_File::make( $p, $one + array( 'fetch' => false ) );
check( 1 === count( $asked ) && 0 === substr_count( $no, '/DCTDecode' ) && in_array( '1 photo is not in this file. It is on the receipt\'s page.', pdf_lines( $no ), true ), 'unless nothing may be fetched: then it says that one is missing' );
add_filter( 'zrcpt_pdf_max_photos', $few = static function () { return 1; } );
$two = ZRCPT_Receipt_File::make( str_replace( '</div></body>', '<div class="gallery-item"><img src="https://photos.example.net/b.jpg"></div></div></body>', $p ), $one );
remove_filter( 'zrcpt_pdf_max_photos', $few );
check( 1 === substr_count( $two, '/DCTDecode' ) && in_array( '1 photo is not in this file. It is on the receipt\'s page.', pdf_lines( $two ), true ), 'and so does a file with more photos than it takes' );
ZRCPT_Test_WP::$web = null;

/* 5. letters */
check( '' === ZRCPT_PDF::unprintable( 'Łódź, Ærø, 3 × 4 €, “quoted” … ☺ ≤ 5' ) && 'Ж' === ZRCPT_PDF::unprintable( 'Hello Жук' ) && '日' === ZRCPT_PDF::unprintable( '日本' ), 'which letters it can print' );
check( ZRCPT_Receipt_File::can( $html ) && ! ZRCPT_Receipt_File::can( str_replace( 'Chairs', 'Стулья', $html ) ) && ! ZRCPT_Receipt_File::can( '' ), 'a page in another script has no file' );
check( '' === $inst->receipt_file( $id, str_replace( 'Chairs', 'Стулья', $html ) ) && '' === ZRCPT_Receipt::receipt_file_url( $id, str_replace( 'Chairs', 'Стулья', $html ) ), 'none is made, and none is offered' );
check( array( 'one two', 'three' ) === ZRCPT_PDF::wrap( 'one two three', 10.0, false, 40.0 ) && 1 < count( ZRCPT_PDF::wrap( str_repeat( 'x', 50 ), 10.0, false, 100.0 ) ), 'lines break between words, and a long word is cut' );

/* 6. the name, the link, the kept copy */
check( 'example-co-receipt-12-sample-street.pdf' === ZRCPT_Receipt::receipt_file_name( $id ), 'the file\'s name', ZRCPT_Receipt::receipt_file_name( $id ) );
$tid = wp_insert_post( array( 'post_type' => ZRCPT_Receipt::TEST_POST_TYPE, 'post_title' => 'A test', 'post_status' => 'publish' ) );
update_post_meta( $tid, '_address_short', '12 Sample Street' );
check( "example-co-test-receipt-$tid.pdf" === ZRCPT_Receipt::receipt_file_name( $tid ), 'a test receipt\'s file never names the street' );
$url  = ZRCPT_Receipt::receipt_file_url( $id, $html );
$sent = ZRCPT_Receipt::with_file_link( $html, $url );
check( ZRCPT_Receipt::receipt_share_url( $id ) . '?download=pdf' === $url && 1 === substr_count( $sent, 'Download the PDF' ) && preg_match( '#data-zrcpt-print="1">Print this page</a> &middot; <a href="[^"]+\?download=pdf"#', $sent ), 'the page offers it beside Print' );
check( $html === ZRCPT_Receipt::with_file_link( $html, '' ) && false === strpos( $html, 'Download the PDF' ), 'the stored page has no such link' );
check( 1 === substr_count( ZRCPT_Receipt::with_file_link( '<html><body><p>Old page</p></body></html>', $url ), 'Download the PDF</a></p></body>' ), 'a page without the Print line gets it at its end' );
$kept = ZRCPT_Receipt_File::kept_as( $id, $html, ZRCPT_Receipt::receipt_share_url( $id ) );
check( is_file( $kept ) && $pdf === ZRCPT_Receipt_File::kept( $kept ) && '0600' === substr( sprintf( '%o', fileperms( $kept ) ), -4 ) && ! preg_match( '/12-sample|' . $id . '[^0-9a-f]/', basename( $kept ) ), 'a copy is kept for the next request, for this server only' );
file_put_contents( $kept, '%PDF-kept' );
check( '%PDF-kept' === $inst->receipt_file( $id, $html ), 'and answers it' );
touch( $kept, time() - DAY_IN_SECONDS - 5 );
clearstatcache();
$again = $inst->receipt_file( $id, $html );
check( $pdf === $again, 'for a day', array( strlen( $pdf ), strlen( $again ), substr( $again, 0, 12 ) ) );
$old = ZRCPT_Receipt::receipt_share_url( $id );
ZRCPT_Receipt::regenerate_share_token( $id );
$new = ZRCPT_Receipt::receipt_share_url( $id );
$has = pdf_lines( $inst->receipt_file( $id, $html ) );
check( $old !== $new && in_array( $new, $has, true ) && ! in_array( $old, $has, true ), 'after a new link the file prints the new one, not the one that was kept' );
check( 1 === count( glob( $GLOBALS['zrcpt_test_temp'] . '*.pdf' ) ), 'and the file with the old one is gone', glob( $GLOBALS['zrcpt_test_temp'] . '*' ) );
do_action( 'wp_trash_post', $id );
check( ! glob( $GLOBALS['zrcpt_test_temp'] . '*' ), 'a receipt in the trash leaves none', glob( $GLOBALS['zrcpt_test_temp'] . '*' ) );
$GLOBALS['zrcpt_test_temp'] .= '../' . basename( $GLOBALS['zrcpt_test_temp'] ) . '/';
$_SERVER['DOCUMENT_ROOT'] = dirname( rtrim( realpath( $GLOBALS['zrcpt_test_temp'] ), '/' ) );
check( '' === ZRCPT_Receipt_File::kept_as( $id, $html, ZRCPT_Receipt::receipt_share_url( $id ) ), 'nothing is kept where the web can reach' );
$_SERVER['DOCUMENT_ROOT'] = '';

finish();
