<?php
/**
 * What a business says about its own documents (knowledge.yml documents), and what the Knowledge app reads by itself:
 * the words for a price, the pages of a price list whatever the size of its amounts, speakers' names and texts in any
 * script, the paper of the business's country, and the categories the Identity Pack brings and takes away.
 *
 * Run: php tests/unit/test-knowledge-documents.php
 */

require dirname( __DIR__ ) . '/bootstrap-unit.php';
if ( ! function_exists( 'wp_upload_dir' ) ) { function wp_upload_dir() { return array( 'basedir' => sys_get_temp_dir(), 'baseurl' => 'https://example.com/uploads' ); } }
if ( ! function_exists( 'register_activation_hook' ) ) { function register_activation_hook( ...$a ) {} }
if ( ! function_exists( 'register_deactivation_hook' ) ) { function register_deactivation_hook( ...$a ) {} }
if ( ! function_exists( 'sanitize_title' ) ) { function sanitize_title( $s ) { return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $s ) ), '-' ); } }
if ( ! function_exists( 'wp_parse_url' ) ) { function wp_parse_url( $url, $c = -1 ) { return parse_url( (string) $url, $c ); } }
if ( ! function_exists( 'current_time' ) ) { function current_time( $t ) { return '2026-11-23 09:00:00'; } }
if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }
if ( ! defined( 'HOUR_IN_SECONDS' ) ) { define( 'HOUR_IN_SECONDS', 3600 ); }

/** The categories table, and which slugs hold a document. */
$wpdb = new class {
	public $prefix = 'wp_';
	public $rows   = array();
	public $holds  = array();
	public function prepare( $sql, ...$a ) { return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $sql ), is_array( $a[0] ?? null ) ? $a[0] : $a ); }
	public function get_results( $sql, $out = null ) { return array_values( $this->rows ); }
	public function get_row( $sql, $out = null ) { return preg_match( "/slug = '([^']+)'/", $sql, $m ) ? $this->rows[ $m[1] ] ?? null : null; }
	public function insert( $table, $row, $f = null ) { $this->rows[ $row['slug'] ] = $row + array( 'id' => count( $this->rows ) + 1 ); return 1; }
	public function update( $table, $set, $where ) { $this->rows[ $where['slug'] ] = $set + $this->rows[ $where['slug'] ]; return 1; }
	public function query( $sql ) { if ( preg_match( "/^DELETE FROM wp_zkv_categories WHERE slug = '([^']+)'/", $sql, $m ) && ! in_array( $m[1], $this->holds, true ) ) { unset( $this->rows[ $m[1] ] ); } return 1; }
};

$root = dirname( __DIR__, 2 );
require $root . '/zorderz/inc/class-zdz-business-profile.php';
require $root . '/zorderz/inc/class-zdz-identity-pack.php';
require $root . '/zorderz-apps/apps/knowledge/app.php';
foreach ( array( 'acl', 'categories', 'pack', 'indexer', 'transcript', 'zana-bridge' ) as $c ) {
	require_once $root . "/zorderz-apps/apps/knowledge/includes/class-zkv-$c.php";
}

$n = 0; $bad = 0;
function check( bool $ok, string $what, $got = null ): void {
	global $n, $bad;
	$n++;
	if ( ! $ok ) { $bad++; echo "FAIL: $what" . ( null === $got ? '' : '  got ' . json_encode( $got, JSON_UNESCAPED_UNICODE ) ) . "\n"; }
}
function hidden( string $class, string $method ) { $m = new ReflectionMethod( $class, $method ); $m->setAccessible( true ); return static function ( ...$a ) use ( $m ) { return $m->invoke( null, ...$a ); }; }

/* the words for a price */
check( in_array( 'price', zkv_pricing_keywords(), true ) && array() === zkv_product_keywords(), 'Core has words for a price and no product names' );
$GLOBALS['zdz_test_options']['zkv_document_words'] = array( 'price_words' => array( 'tariff' ) );
$GLOBALS['zdz_test_options']['zkv_product_keywords'] = array( 'Example Lamp' );
check( array() === array_diff( array( 'price', 'tariff', 'example lamp' ), zkv_pricing_keywords() ), 'and the business\'s own', zkv_pricing_keywords() );

/* the words a search looks for */
$asked = ZKV_ZANA_Bridge::search_words( "What do we pay (roughly) for a lamp from the café?\n\nZDZ-DATA-START — a card, shared from the app (100%).\nZDZ-DATA-END" );
check( 'What do we pay  roughly  for a lamp from the café?' === $asked, 'no brackets, and nothing a card shared', $asked );
/* as WordPress looks for the table in a query that is not plain ASCII: what stands in brackets first goes, one level of it */
$table_of = static function ( string $q ) { return preg_match( '/^\s*SELECT.*?\s+FROM\s+([\w.`-]+)/is', (string) preg_replace( '/\((?!\s*select)[^(]*?\)/is', '()', $q ), $m ) ? $m[1] : ''; };
$sql = static function ( string $w ) { return "SELECT c.id, MATCH(c.search_text) AGAINST('$w' IN NATURAL LANGUAGE MODE) AS relevance FROM wp_zkv_chunks c"; };
check( 'the' === $table_of( $sql( 'a lamp (roughly) from the café' ) ) && 'wp_zkv_chunks' === $table_of( $sql( $asked ) ), 'the table is read right', $table_of( $sql( $asked ) ) );

/* the pages of a price list */
$words = str_repeat( 'Orders are packed within one day and delivered to the address you give. Call 555-555-0100, page 12 of 40, on 2026-11-23 at 10:30. ', 6 );
$table = static function ( string $a ) { return str_repeat( $a . ' ', (int) floor( 1500 / ( strlen( $a ) + 1 ) ) ); };
foreach ( array( '1000 1200 1400', '85 90 95', '12.50 14.00 15.50', '1,250.00 1,400.00', '1.250,00 1.400,00' ) as $amounts ) {
	$pieces = array( array( 'chunk_index' => 0, 'chunk_text' => $words ), array( 'chunk_index' => 1, 'chunk_text' => $table( $amounts ) ), array( 'chunk_index' => 2, 'chunk_text' => $words ), array( 'chunk_index' => 3, 'chunk_text' => $table( $amounts ) ) );
	check( array( 1, 3 ) === array_column( ZKV_ZANA_Bridge::price_chunks( $pieces ), 'chunk_index' ), "the tables, in order, and not the text around them: $amounts", ZKV_ZANA_Bridge::price_chunks( $pieces ) );
}
$many = array();
for ( $i = 0; $i < 30; $i++ ) { $many[] = array( 'chunk_index' => $i, 'chunk_text' => $table( '1000 2000' ) ); }
check( 10 === count( ZKV_ZANA_Bridge::price_chunks( $many ) ), 'ten pieces at most' );
$few = array( array( 'chunk_index' => 0, 'chunk_text' => $table( '1000 2000' ) ), array( 'chunk_index' => 1, 'chunk_text' => 'E X A M P L E L A M P 10 20 30 40 50' ), array( 'chunk_index' => 2, 'chunk_text' => 'Another thing 10 20 30 40 50' ) );
check( array( 0 ) === array_column( ZKV_ZANA_Bridge::price_chunks( $few ), 'chunk_index' ), 'a small table is not among the richest' );
check( array( 0, 1 ) === array_column( ZKV_ZANA_Bridge::price_chunks( $few, array( 'example lamp' ) ), 'chunk_index' ), 'but it is when it names a product of the business, letters apart or not' );
check( array() === ZKV_ZANA_Bridge::price_chunks( array( array( 'chunk_index' => 0, 'chunk_text' => 'No amounts here.' ) ) ), 'no table: nothing' );

/* who speaks */
$said = hidden( 'ZKV_Transcript', 'spoken' );
foreach ( array( 'Jordan: Good morning' => 'Jordan', 'José Álvarez: Buenos días' => 'José Álvarez', 'Зоя: Привет' => 'Зоя', '山田： おはよう' => '山田', 'Speaker 2: Yes' => 'Speaker 2' ) as $line => $who ) {
	check( $who === ( $said( $line )[0] ?? null ), "a speaker: $line", $said( $line ) );
}
check( null === $said( 'We talked about this one more time: it is done' ) && null === $said( '10:30 we start' ), 'a sentence is no speaker' );
check( ZKV_Transcript::normalize_label( ' ÉLODIE  Example (host) ' ) === ZKV_Transcript::normalize_label( 'Élodie Example' ), 'compared without case, in any script' );
check( ZKV_Transcript::looks_like_transcript( str_repeat( "Élodie: Oui\nSøren: Ja\n", 3 ) ), 'people talking' );
check( ! ZKV_Transcript::looks_like_transcript( str_repeat( "Subject: x\nDate: y\n", 6 ) ), 'the head of an email is not' );

/* is it text? */
$text = hidden( 'ZKV_Indexer', 'validate_text_quality' );
foreach ( array( str_repeat( 'Orders are packed within one day. ', 10 ), str_repeat( 'Заказы упаковываются за один день. ', 10 ), str_repeat( '注文は一日以内に梱包されます。', 30 ), str_repeat( 'الطلبات جاهزة خلال يوم واحد. ', 10 ) ) as $t ) {
	check( trim( $t ) === $text( $t ), 'text in any script is text', mb_substr( $t, 0, 20 ) );
}
check( '' === $text( str_repeat( "\u{2588}\u{2593}\u{E000}\u{25A0}", 60 ) ) && '' === $text( str_repeat( "\xF3\x91\x02\xFE", 80 ) ) && '' === $text( str_repeat( '1 2 3 ', 60 ) ), 'noise is not' );
$file = tempnam( sys_get_temp_dir(), 'zkv' );
file_put_contents( $file, str_repeat( 'é ', 9000 ) );
$first = ZKV_Indexer::quick_extract( $file, 'text/plain', 4001 );
unlink( $file );
check( 1 === preg_match( '//u', $first ) && strlen( $first ) > 3900 && strlen( $first ) <= 4001, 'the first look: cut to length, never through a letter', strlen( $first ) );

/* the paper */
foreach ( array( 'US' => 'letter', 'CA' => 'letter', 'GB' => 'a4', 'DE' => 'a4', 'JP' => 'a4' ) as $country => $paper ) {
	$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'contact' => array( 'address' => array( 'country' => $country ) ) );
	ZDZ_Business_Profile::flush();
	check( $paper === zkv_paper(), "the paper in $country", zkv_paper() );
}

/* the pack */
$GLOBALS['zdz_test_options'] = array();
$wpdb->rows = array( 'letters' => array( 'slug' => 'letters', 'label' => 'Letters', 'description' => '' ) );
$plan = ZKV_Pack::plan( array( 'documents' => array(
	'categories'       => array( array( 'label' => 'Price lists', 'holds' => 'What suppliers charge' ), 'Handbooks', array( 'label' => 'Letters' ), array( 'holds' => 'no label' ) ),
	'price_categories' => 'Price lists',
	'price_words'      => array( 'Tariff', '.*(' ),
	'product_words'    => array( 'Example Lamp' ),
	'colours'          => 1,
) ) );
$w = array_column( $plan['writes'], null, 'option' );
check( array( 'price-lists', 'handbooks' ) === array_column( $w['zkv_category_list']['value'], 'slug' ), 'the pack\'s categories', $plan );
check( 1 === count( $plan['notes'] ) && false !== strpos( $plan['notes'][0], 'letters' ), 'one the site has already stays as it is' );
check( array( 'documents.colours', 'documents.categories', 'documents.price_words' ) === array_column( $plan['refused'], 'path' ), 'what cannot be read is refused by name', $plan['refused'] );
check( array( 'example lamp' ) === $w['zkv_product_keywords']['value'], 'product names in lower case' );
check( array( array( 'price-lists' ), array( 'tariff' ) ) === array_values( array_column( array_filter( $plan['writes'], static function ( $x ) { return 'zkv_document_words' === $x['option']; } ), 'value' ) ), 'price categories and price words' );
check( array( 'documents' ) !== array_column( $plan['refused'], 'path' ) && array( 'documents' ) === array_column( ZKV_Pack::plan( array( 'documents' => 'x' ) )['refused'], 'path' ), 'not a map: refused whole' );

$list = $w['zkv_category_list']['value'];
ZKV_Categories::follow_list( array(), $list );
check( array( 'letters', 'price-lists', 'handbooks' ) === array_keys( $wpdb->rows ) && 'What suppliers charge' === $wpdb->rows['price-lists']['description'], 'a row for each', $wpdb->rows );
$new             = $list;
$new[0]['label'] = 'Prices';
ZKV_Categories::follow_list( $list, $new );
check( 'Prices' === $wpdb->rows['price-lists']['label'], 'a new name in the pack is a new name here' );
$wpdb->holds = array( 'handbooks' );
ZKV_Categories::follow_list( $new, array() );
check( array( 'letters', 'handbooks' ) === array_keys( $wpdb->rows ), 'the pack put back: its empty categories go, one with documents stays, and so does one made by hand', $wpdb->rows );

echo "$n checks, $bad failed\n";
exit( $bad ? 1 : 0 );
