<?php
/**
 * The business's facts as one file (ZANA_Company_Facts::import_csv(), ZANA_Facts_File):
 *
 *   - a CSV is read as CSV is written: a quoted value may hold line breaks, commas and quotes; a byte-order mark and lines
 *     that end with a carriage return alone are read; what the export writes comes back exactly;
 *   - every row that is not taken is named with its number, its id and why, and nothing is guessed: columns that do not
 *     match, a category or a level there is not, a value that is too long, rows past the limit;
 *   - who sees a fact is never widened: a level nobody knows is refused, and a stored one is the admin level's alone;
 *   - the screen takes only a file that came with the request, and says once what the import did.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/records-chat-env.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-facts-file.php';

if ( ! class_exists( 'Zdz_Facts_Wpdb' ) ) {
	/** The facts table, by id; what is written to any other table (the admin action log) is let go. */
	final class Zdz_Facts_Wpdb {
		public $prefix = 'wp_';
		public $facts  = array();
		public function insert( $table, array $row, $f = null ) {
			if ( ZANA_Company_Facts::table() === $table ) {
				$this->facts[ $row['id'] ] = $row;
			}
			return 1;
		}
		public function update( $table, array $row, array $where, $f = null, $wf = null ) { $this->facts[ $where['id'] ] = $row + $this->facts[ $where['id'] ]; return 1; }
		public function get_results( $q, $out = null ) { return array_values( $this->facts ); }
	}
}

final class AssistantFactsFileTest extends TestCase {

	const HEAD = "id,category,label,value,tier_limit,sort_order\n";

	protected function setUp(): void {
		$GLOBALS['wpdb']                  = new Zdz_Facts_Wpdb();
		$GLOBALS['zdz_test_options']      = array();
		$GLOBALS['zdz_test_current_user'] = 1;
		ZANA_Company_Facts::$rows         = null;
	}

	protected function tearDown(): void {
		ZANA_Facts_File::$uploaded = null;
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_current_user'] );
	}

	private static function facts(): array {
		return $GLOBALS['wpdb']->facts;
	}

	public function test_a_value_of_several_paragraphs_is_one_fact(): void {
		$r = ZANA_Company_Facts::import_csv( "\xEF\xBB\xBF" . self::HEAD
			. "opening_hours,business,Opening hours,\"Weekdays 9 to 5.\r\n\r\nClosed on holidays, and on \"\"stock days\"\".\",all,10\r\n"
			. "\r\n"
			. "returns,conventions,Returns,Thirty days,operator+,20\r\n" );
		$this->assertSame( array( 'saved' => 2, 'errors' => array() ), $r );
		$this->assertSame( "Weekdays 9 to 5.\n\nClosed on holidays, and on \"stock days\".", str_replace( "\r", '', self::facts()['opening_hours']['value'] ) );
		$this->assertSame( array( 'operator+', 20 ), array( self::facts()['returns']['tier_limit'], self::facts()['returns']['sort_order'] ) );
	}

	public function test_what_is_exported_comes_back_the_same(): void {
		$rows = array(
			array( 'id' => 'a', 'category' => 'products', 'label' => 'Sizes, in inches', 'value' => "12x24\n\"wide\", 111", 'tier_limit' => 'all', 'sort_order' => 10 ),
			array( 'id' => 'b', 'category' => 'do_not', 'label' => 'Sums', 'value' => '=1+1 is text', 'tier_limit' => 'admin', 'sort_order' => 20 ),
			array( 'id' => 'c', 'category' => 'people', 'label' => 'Back slash', 'value' => 'a\\"b', 'tier_limit' => 'operator+', 'sort_order' => 30 ),
		);
		$GLOBALS['wpdb']->facts = array_column( $rows, null, 'id' );
		$csv                    = ZANA_Company_Facts::export_csv();
		$this->assertStringContainsString( "\"'=1+1 is text\"", $csv, 'a formula is text in a spreadsheet' );
		$GLOBALS['wpdb']->facts = array();
		$this->assertSame( array( 'saved' => 3, 'errors' => array() ), ZANA_Company_Facts::import_csv( $csv ) );
		foreach ( $rows as $f ) {
			$this->assertSame( $f, array_intersect_key( self::facts()[ $f['id'] ], $f ) );
		}
	}

	public function test_the_columns_may_come_in_any_order_and_other_line_ends_are_read(): void {
		$r = ZANA_Company_Facts::import_csv( "Tier_limit,ID,Label,Value,Category\rall,one,One,First,business\radmin,two,Two,Second,people\r" );
		$this->assertSame( array( 'saved' => 2, 'errors' => array() ), $r );
		$this->assertSame( array( 'admin', 'people', 100 ), array( self::facts()['two']['tier_limit'], self::facts()['two']['category'], self::facts()['two']['sort_order'] ) );
	}

	public function test_every_row_that_is_not_taken_is_named_with_why(): void {
		$r = ZANA_Company_Facts::import_csv( self::HEAD
			. "good,business,Good,Yes,all,1\n"
			. "comma,business,Comma,Yes, and no,all,1\n"
			. "short,business\n"
			. "where,places,Where,Northtown,all,1\n"
			. "who,business,Who,Alex,everyone,1\n"
			. "blank,business,Blank,Yes,,1\n"
			. "empty,business,Empty,,all,1\n"
			. ",business,No id,Yes,all,1\n"
			. 'long,business,Long,' . str_repeat( 'x', ZANA_Company_Facts::VALUE_MAX + 1 ) . ",all,1\n" );
		$this->assertSame( 1, $r['saved'] );
		$this->assertSame( array( 'good' ), array_keys( self::facts() ) );
		$this->assertCount( 8, $r['errors'] );
		$this->assertStringStartsWith( 'Row 3 (comma): it has 7 columns, and the first line has 6.', $r['errors'][0] );
		$this->assertStringStartsWith( 'Row 4 (short): it has 2 columns', $r['errors'][1] );
		$this->assertSame( 'Row 5 (where): The category must be one of: business, people, products, conventions, do_not.', $r['errors'][2] );
		$this->assertSame( 'Row 6 (who): Who sees it must be one of: all, operator+, admin.', $r['errors'][3], 'never read as everyone' );
		$this->assertSame( 'Row 7 (blank): it needs a category and who sees it.', $r['errors'][4] );
		$this->assertStringStartsWith( 'Row 8 (empty): ', $r['errors'][5] );
		$this->assertStringStartsWith( 'Row 9: ', $r['errors'][6] );
		$this->assertStringContainsString( 'longer than 4000 characters', $r['errors'][7] );
	}

	public function test_a_file_that_is_no_list_of_facts(): void {
		$this->assertSame( array( 'The file is empty.' ), ZANA_Company_Facts::import_csv( "\xEF\xBB\xBF \n" )['errors'] );
		$this->assertStringEndsWith( 'Look at: tier_limit.', ZANA_Company_Facts::import_csv( "id,category,label,value\na,business,A,B\n" )['errors'][0] );
		$this->assertStringEndsWith( 'Look at: id.', ZANA_Company_Facts::import_csv( "id,id,category,label,value,tier_limit\n" )['errors'][0] );
		$this->assertSame( array(), self::facts() );
		$many = self::HEAD;
		for ( $i = 1; $i <= ZANA_Company_Facts::IMPORT_MAX + 3; $i++ ) {
			$many .= "fact_{$i},business,Fact,Yes,all,1\n";
		}
		$r = ZANA_Company_Facts::import_csv( $many );
		$this->assertSame( ZANA_Company_Facts::IMPORT_MAX, $r['saved'] );
		$this->assertSame( array( 'Only the first 500 rows were read. Import the rest, from row 502 on, as another file.' ), $r['errors'], 'never a silent cut' );
	}

	public function test_who_sees_a_fact_is_never_widened(): void {
		$r = ZANA_Company_Facts::save( array( 'id' => 'a', 'label' => 'A', 'value' => 'B', 'tier_limit' => 'admins' ) );
		$this->assertFalse( $r['success'] );
		$this->assertSame( array(), self::facts() );
		$this->assertTrue( ZANA_Company_Facts::save( array( 'id' => 'a', 'label' => 'A', 'value' => 'B' ) )['success'], 'the form may leave it at Core\'s' );
		$odd = array( array( 'id' => 'x', 'tier_limit' => 'admins' ) );
		$this->assertSame( array(), ZANA_Company_Facts::filter_by_tier( $odd, 'operator' ) );
		$this->assertSame( $odd, ZANA_Company_Facts::filter_by_tier( $odd, 'admin' ) );
	}

	public function test_the_screen_takes_an_upload_and_says_what_it_did(): void {
		$path = (string) tempnam( sys_get_temp_dir(), 'facts' );
		file_put_contents( $path, self::HEAD . "one,business,One,First,all,1\ntwo,nowhere,Two,Second,all,1\n" );
		$file = array( 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK );
		$this->assertSame( array( 'saved' => 0, 'errors' => array( 'No file arrived. Choose a CSV file and try again.' ) ), ZANA_Facts_File::take( $file ), 'a path that is no upload is not read' );
		ZANA_Facts_File::$uploaded = function ( $p ) use ( $path ) { return $p === $path; };
		$r = ZANA_Facts_File::take( $file );
		$this->assertSame( array( 1, 1 ), array( $r['saved'], count( $r['errors'] ) ) );
		foreach ( array( null, array(), array( 'tmp_name' => $path, 'error' => UPLOAD_ERR_PARTIAL ), array( 'tmp_name' => array( $path ), 'error' => 0 ) ) as $bad ) {
			$this->assertSame( 0, ZANA_Facts_File::take( $bad )['saved'] );
			$this->assertStringStartsWith( 'No file arrived.', ZANA_Facts_File::take( $bad )['errors'][0] );
		}
		file_put_contents( $path, "id,category\n\xC3\x28" );
		$this->assertStringContainsString( 'not UTF-8', ZANA_Facts_File::take( $file )['errors'][0] );
		unlink( $path );

		$html = ZANA_Facts_File::outcome_html( array( 'saved' => 1, 'errors' => array_merge( array( 'Row 2 (<b>x</b>): no' ), array_fill( 0, 60, 'Row 3: no' ) ) ) );
		$this->assertStringContainsString( '1 fact saved.', $html );
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'Row 2 (&lt;b&gt;x&lt;/b&gt;): no', $html );
		$this->assertStringContainsString( 'and 11 more', $html );
		$this->assertStringContainsString( 'notice-success', ZANA_Facts_File::outcome_html( array( 'saved' => 12, 'errors' => array() ) ) );
	}
}
