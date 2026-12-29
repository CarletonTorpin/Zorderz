<?php
/**
 * What the Knowledge app reads out of a file (ZKV_File_Text): words stay apart, a workbook keeps its figures, and a text
 * file is read whatever it was saved in.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/knowledge/includes/class-zkv-file-text.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/knowledge/includes/class-zkv-pdf-reader.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/knowledge/includes/class-zkv-indexer.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/knowledge/includes/class-zkv-email-ingest.php';

final class KnowledgeFileTextTest extends TestCase {

	public function test_a_word_document_keeps_its_words_apart(): void {
		$cell = static function ( string $t ): string { return '<w:tc><w:tcPr/><w:p><w:r><w:t>' . $t . '</w:t></w:r></w:p></w:tc>'; };
		$xml  = '<?xml version="1.0"?><w:document><w:body><w:p w:rsidR="1"><w:r><w:t>Cleaning guide</w:t></w:r></w:p>'
			. '<w:p><w:r><w:t>Never use</w:t></w:r><w:r><w:tab/><w:t>bleach</w:t><w:br/><w:t>on bronze</w:t></w:r><w:del><w:r><w:delText xml:space="preserve">old words</w:delText></w:r></w:del></w:p>'
			. '<w:tbl><w:tr>' . $cell( 'Bronze' ) . $cell( 'pH neutral soap' ) . '</w:tr></w:tbl><w:p><w:r><w:instrText> PAGE </w:instrText><w:t>Ask O&apos;Brien &amp; Sons</w:t></w:r></w:p></w:body></w:document>';
		$got = ZKV_File_Text::word( $xml );
		$this->assertSame( "Cleaning guide\nNever use\tbleach\non bronze\nBronze | pH neutral soap | \nAsk O'Brien & Sons\n", $got );
	}

	public function test_a_workbook_keeps_its_figures(): void {
		$xml = '<worksheet><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row>'
			. '<row r="2"><c r="A2" t="inlineStr"><is><t>Gate &amp; post</t></is></c><c r="B2" s="3"><v>480.5</v></c><c r="C2" s="3"/><c r="D2"><f>B2*3</f><v>0.30000000000000004</v></c></row><row r="3"/></sheetData></worksheet>';
		$this->assertSame( "Item | Price\nGate & post | 480.5 | 0.3", ZKV_File_Text::sheet( $xml, array( 'Item', 'Price' ) ) );
	}

	public function test_a_real_workbook_is_read_sheet_by_sheet(): void {
		if ( ! class_exists( 'ZipArchive' ) ) {
			$this->markTestSkipped( 'no zip here' );
		}
		$f   = (string) tempnam( sys_get_temp_dir(), 'zkv' );
		$zip = new ZipArchive();
		$zip->open( $f, ZipArchive::OVERWRITE );
		$zip->addFromString( 'xl/sharedStrings.xml', '<sst><si><r><t>Gate </t></r><r><t>1200</t></r></si></sst>' );
		$zip->addFromString( 'xl/worksheets/sheet1.xml', '<worksheet><sheetData><row><c t="s"><v>0</v></c><c><v>480</v></c></row></sheetData></worksheet>' );
		$zip->addFromString( 'xl/worksheets/sheet2.xml', '<worksheet><sheetData><row><c><v>7</v></c></row></sheetData></worksheet>' );
		$zip->close();
		$this->assertSame( "Gate 1200 | 480\n\n7", ZKV_File_Text::office( $f, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' ) );
		file_put_contents( $f, 'not a zip' );
		$this->assertSame( '', ZKV_File_Text::office( $f, 'application/msword' ), 'an old .doc: no words, and no error' );
		unlink( $f );
	}

	public function test_a_text_file_is_read_whatever_it_was_saved_in(): void {
		$this->assertSame( 'Größe: 90 cm', ZKV_File_Text::utf8( "Gr\xF6\xDFe: 90 cm" ) );
		$this->assertSame( 'Größe', ZKV_File_Text::utf8( "\xEF\xBB\xBFGröße" ) );
		$this->assertSame( 'Größe', ZKV_File_Text::utf8( "\xFF\xFE" . mb_convert_encoding( 'Größe', 'UTF-16LE', 'UTF-8' ) ) );
	}

	/** Without a mark of its own, and with a letter or two damaged: the other letters stay what they are. */
	public function test_a_text_without_a_mark_or_with_a_damaged_letter_keeps_its_accents(): void {
		$this->assertSame( 'Größe', ZKV_File_Text::utf8( mb_convert_encoding( 'Größe', 'UTF-16LE', 'UTF-8' ) ) );
		$this->assertSame( 'Größe', ZKV_File_Text::utf8( mb_convert_encoding( 'Größe', 'UTF-16BE', 'UTF-8' ) ) );
		$this->assertSame( 'José Peña ? und Größe', ZKV_File_Text::utf8( "José Peña \xE9 und Größe" ), 'UTF-8 with one bad byte is not read as Western European' );
		$this->assertSame( 'Müller, café, 5 °', ZKV_File_Text::utf8( "M\xFCller, caf\xE9, 5 \xB0" ) );
		$this->assertStringStartsWith( 'Größ', ZKV_File_Text::utf8( substr( 'Größe', 0, 6 ) . "\xC3" ), 'cut through a letter' );
	}

	public function test_captions_keep_their_words_apart_and_their_accents(): void {
		$srt = "1\n00:00:01,000 --> 00:00:04,000\n<i>Ask Alex</i><br>Example first\n\n2\n00:00:05,000 --> 00:00:06,000\nO&#39;Brien &amp; Sons\n";
		$this->assertSame( "Ask Alex Example first\nO'Brien & Sons", ZKV_Indexer::parse_transcript( $srt, 'srt' ) );
		$this->assertSame( 'Ask Alex Example', ZKV_Indexer::parse_transcript( "WEBVTT\n\n00:01.000 --> 00:04.000\nAsk Alex<br/>Example\n", 'vtt' ) );
		$itt = '<?xml version="1.0"?><tt xmlns="http://www.w3.org/ns/ttml"><head><styling><style xml:id="a">left</style></styling></head><body><div><p begin="0s">Ask Alex Example</p><p begin="1s">Thank<br/>you, O&apos;Brien</p></div></body></tt>';
		$this->assertSame( "Ask Alex Example\nThank you, O'Brien", ZKV_Indexer::parse_transcript( $itt, 'itt' ) );
		$f = (string) tempnam( sys_get_temp_dir(), 'zkv' ) . '.srt';
		file_put_contents( $f, "1\n00:00:01,000 --> 00:00:04,000\nJos\xE9 called\n" );
		$this->assertSame( 'José called', ZKV_Indexer::quick_extract( $f, 'application/x-subrip' ) );
		unlink( $f );
	}

	/** JSON of a shape nobody knows: a line for each value, with the names it stands under. */
	public function test_json_of_another_shape_says_what_its_values_belong_to(): void {
		$got = ZKV_Indexer::parse_json_transcript( '{"lamp":{"oak":{"36":2.5,"48":3}},"note":"Alex Example\\nThank you","open":true,"who":["Jos\\u00e9","Sam"]}' );
		$this->assertSame( "lamp oak 36: 2.5\nlamp oak 48: 3\nnote: Alex Example\nThank you\nopen: yes\nwho: José\nwho: Sam", $got );
		$this->assertSame( "Jordan: Hello there\nSam: Hi", ZKV_Indexer::parse_json_transcript( '{"utterances":[{"speaker":"Jordan","text":"Hello there"},{"speaker":"Sam","text":"Hi"}]}' ) );
		$this->assertSame( 'not JSON', ZKV_Indexer::parse_json_transcript( 'not JSON' ) );
	}

	public function test_a_text_box_and_a_hard_hyphen_in_a_word_document(): void {
		$box = '<w:p><w:r><w:t>For Alex Example</w:t></w:r><w:r><mc:AlternateContent><mc:Choice><w:txbxContent><w:p><w:r><w:t>Handle with care</w:t></w:r></w:p></w:txbxContent></mc:Choice><mc:Fallback><w:txbxContent><w:p><w:r><w:t>Handle with care</w:t></w:r></w:p></w:txbxContent></mc:Fallback></mc:AlternateContent></w:r><w:r><w:t>555</w:t><w:noBreakHyphen/><w:t>0142</w:t></w:r></w:p>';
		$this->assertSame( "For Alex Example\nHandle with care\n555-0142\n", ZKV_File_Text::word( $box ) );
	}

	/** The cells of a table in a forwarded email are words of their own. */
	public function test_a_forwarded_table_keeps_its_cells_apart(): void {
		$got = ZKV_Email_Ingest::html_to_text( '<table><tr><th>Address</th><td>14 Example Street</td></tr><tr><td>Phone</td><td>555-0142</td></tr></table><p>Bye</p>' );
		$this->assertSame( "Address | 14 Example Street\nPhone | 555-0142\n\nBye", $got );
	}

	public function test_the_pages_of_a_scan_are_found_in_a_pdf(): void {
		$jpeg = "\xFF\xD8\xFF\xE0 page endobj obj ";
		$obj  = static function ( int $n, string $dict, string $data ): string { return "$n 0 obj\n<< /Type /XObject /Subtype /Image $dict /Length " . strlen( $data ) . " >>\nstream\n$data\nendstream\nendobj\n"; };
		$size = '/BitsPerComponent 8 /Width 850 /Height 1100 /ColorSpace /DeviceRGB';
		$pdf  = "%PDF-1.7\n" . $obj( 1, "$size /Filter /DCTDecode", $jpeg . 'one' ) . $obj( 2, '/Width 60 /Height 60 /Filter /DCTDecode', $jpeg . 'logo' )
			. $obj( 3, "/Filter [ /FlateDecode /DCTDecode ] $size", (string) gzcompress( $jpeg . 'two' ) ) . $obj( 4, "$size /Filter /DCTDecode", 'damaged' )
			. str_replace( '/Length ' . strlen( $jpeg . 'three' ), '/Length 9 0 R', $obj( 5, "$size /Filter /DCTDecode", $jpeg . 'three' ) );
		$got  = array_column( ZKV_PDF_Reader::jpeg_images( $pdf, 10 ), 'data' );
		$this->assertSame( array( $jpeg . 'one', $jpeg . 'two' ), array_slice( $got, 0, 2 ), 'whole pictures, in order, without the logo and the damaged one' );
		$this->assertSame( $jpeg . 'three', rtrim( $got[2] ), 'a length that stands elsewhere in the file' );
		$this->assertCount( 1, ZKV_PDF_Reader::jpeg_images( $pdf, 1 ) );
	}

	/** The head of a letter says that a program wrote it. */
	public function test_a_letter_that_a_program_wrote_is_known_by_its_head(): void {
		$with = static function ( string $name, string $is, string $from = 'alex@example.com' ): bool {
			return ZKV_Email_Ingest::by_a_machine( array( 'subject' => 'Lamps', 'from' => array( 'emailAddress' => array( 'address' => $from ) ), 'internetMessageHeaders' => array( array( 'name' => 'Received', 'value' => 'from example.com' ), array( 'name' => $name, 'value' => $is ) ) ) );
		};
		$this->assertTrue( $with( 'Auto-Submitted', 'auto-replied' ) );
		$this->assertTrue( $with( 'auto-submitted', ' Auto-Generated; x=1' ) );
		$this->assertTrue( $with( 'Precedence', 'bulk' ) );
		$this->assertTrue( $with( 'X-Autoreply', 'yes' ) );
		$this->assertTrue( $with( 'X-Other', '1', 'MAILER-DAEMON@example.com' ) );
		$this->assertFalse( $with( 'Auto-Submitted', 'no' ) );
		$this->assertFalse( $with( 'Precedence', 'first-class' ) );
		$this->assertFalse( ZKV_Email_Ingest::by_a_machine( array() ) );
	}
}
