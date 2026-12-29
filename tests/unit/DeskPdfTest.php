<?php
/**
 * The PDF of an estimate or invoice, drawn in plain PHP.
 *
 *   - the file: whole, the same bytes for the same sheet whatever the server's language, no clock, two built-in fonts;
 *   - every word of the sheet on the paper, in the order it is read, inside the margins and never over another;
 *   - nothing but drawing: no link, script, form or file, whatever is typed;
 *   - letters: Windows-1252 and its look-alikes; anything else is no PDF, never a "?";
 *   - long documents: more pages, the table's heading again, 20 at most;
 *   - the logo: any picture the server can read, or none; never a failure;
 *   - Letter or A4 by the business's country, and money signs the fonts have not.
 *
 * qpdf and poppler read the files too where they are installed; nothing here needs them.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-pages-stubs.php';

final class DeskPdfTest extends TestCase {

	/** @var string[] */
	private $files = array();

	protected function setUp(): void {
		zdz_test_deskpg_reset();
	}

	protected function tearDown(): void {
		foreach ( $this->files as $f ) {
			if ( is_file( $f ) ) {
				unlink( $f );
			}
		}
		$this->files = array();
		zdz_test_deskpg_forget();
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_filters'] );
	}

	private function profile( string $country, array $locale = array() ): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = array( 'contact' => array( 'address' => array( 'country' => $country ) ), 'locale' => $locale );
		ZDZ_Business_Profile::flush();
	}

	private static function sheet( array $over = array() ): array {
		return array_merge( array(
			'title'       => 'Invoice DESK-I-1221-ABCD from Example Co',
			'noun'        => 'Invoice',
			'number'      => 'DESK-I-1221-ABCD',
			'logo'        => '',
			'biz'         => array( 'name' => 'Example Co', 'lines' => array( '100 Example Way', 'Springfield, NY 00000', '555-0142' ) ),
			'to_label'    => 'Billed To',
			'to'          => array( 'Alex Rivera', 'Example Holdings', '12 Example Street', 'Northtown, NY 00000' ),
			'ship_label'  => 'Ship To',
			'ship'        => array( '14 Example Road', 'Northtown, NY 00000' ),
			'dates'       => array( array( 'Date of Issue', '12/21/2026', false ), array( '', 'Due January 5, 2027', true ) ),
			'refs'        => array( array( 'Temporary invoice number', 'DESK-I-1221-ABCD', true ), array( 'Reference', 'REF-1001', false ) ),
			'big'         => array( 'Amount Due (USD)', '$350.00' ),
			'small'       => 'This invoice number is temporary and will change when our records update. The invoice is the same either way.',
			'cols'        => array( 'Description', 'Rate', 'Qty', 'Line Total' ),
			'lines'       => array(
				array( 'Example widget', "Blue finish, 12 x 24\nSet of two", '$300.00', '2', '$600.00' ),
				array( 'Service call', '', '$250.00', '1', '$250.00' ),
				array( 'Delivery and Setup Included', '', '$0.00', '1', '$0.00' ),
			),
			'totals'      => array( array( 'Subtotal', '$850.00', false ), array( 'Total', '$850.00', false ), array( 'Amount Paid', '$500.00', false ), array( 'Amount Due (USD)', '$350.00', true ) ),
			'totals_note' => '',
			'pays_label'  => 'Payments received',
			'pays'        => array( array( 'December 20, 2026', 'Check', '$400.00' ), array( 'December 21, 2026', 'Card', '$100.00' ) ),
			'balance'     => 'Balance due: $350.00',
			'how_label'   => 'How to pay',
			'how'         => array( array( 'Transfer:', 'pay@example.com' ), array( 'Check:', 'payable and mailed to Example Co, 100 Example Way, Springfield, NY 00000' ), array( 'Card:', 'call us at 555-0142' ) ),
			'how_note'    => 'Please put DESK-I-1221-ABCD on your payment.',
			'approved'    => '',
			'notes_label' => 'Notes',
			'notes'       => "First note line.\nSecond note line, with a longer sentence that has to wrap onto another row of the paper because it is wider than the page is.",
			'terms_label' => 'Terms',
			'terms'       => 'Due upon completion',
		), $over );
	}

	private static function made( array $over = array() ): array {
		$r = ZEST_Desk_Pdf::make( self::sheet( $over ) );
		self::assertTrue( $r['ok'], json_encode( array_diff_key( $r, array( 'pdf' => 1 ) ) ) );
		return $r;
	}

	/** What is drawn, page by page: [ [ x0, x1, baseline from the top, size, bytes ] ], read from the file itself. */
	private static function drawn( string $pdf ): array {
		$width = new ReflectionMethod( 'ZEST_Desk_Pdf', 'width' );
		$width->setAccessible( true );
		preg_match_all( '#/MediaBox \[0 0 \d+ (\d+)\]#', $pdf, $boxes );
		$pages = array();
		preg_match_all( '/<< \/Length \d+ >>\nstream\n(.*?)\nendstream/s', $pdf, $m );
		foreach ( $m[1] as $n => $stream ) {
			$words = array();
			preg_match_all( '/BT [\d. ]+ rg \/(F[12]) ([\d.]+) Tf ([\d.-]+) ([\d.-]+) Td \(((?:[^()\\\\]|\\\\.)*)\) Tj ET\n/s', $stream, $w, PREG_SET_ORDER );
			foreach ( $w as $one ) {
				$bytes   = (string) preg_replace( '/\\\\(.)/s', '$1', $one[5] );
				$x       = (float) $one[3];
				$words[] = array( $x, $x + $width->invoke( null, $bytes, 'F2' === $one[1] ? 'b' : 'r', (float) $one[2] ), (int) $boxes[1][ $n ] - (float) $one[4], (float) $one[2], $bytes );
			}
			$pages[] = $words;
		}
		return $pages;
	}

	/** Every word drawn, in the order drawn, joined by spaces, as UTF-8. */
	private static function said( string $pdf ): string {
		$all = array();
		foreach ( self::drawn( $pdf ) as $page ) {
			foreach ( $page as $w ) {
				$all[] = $w[4];
			}
		}
		return (string) mb_convert_encoding( implode( ' ', $all ), 'UTF-8', 'Windows-1252' );
	}

	private function file( string $bytes, string $name ): string {
		$f             = sys_get_temp_dir() . '/zdz-deskpg-' . getmypid() . '-' . $name;
		$this->files[] = $f;
		file_put_contents( $f, $bytes );
		return $f;
	}

	/* ── the file ────────────────────────────────────────────────────── */

	public function test_the_file_is_whole_and_the_same_every_time(): void {
		$r = self::made();
		$p = $r['pdf'];
		$this->assertSame( 1, $r['pages'] );
		$this->assertStringStartsWith( "%PDF-1.4\n", $p );
		$this->assertStringEndsWith( "%%EOF\n", $p );
		$this->assertSame( 1, preg_match( '/startxref\n(\d+)\n/', $p, $m ) );
		$this->assertSame( (int) $m[1], strrpos( $p, "xref\n0 " ) );
		preg_match_all( '/^(\d{10}) 00000 n $/m', $p, $at );
		foreach ( $at[1] as $i => $offset ) {
			$this->assertStringStartsWith( ( $i + 1 ) . " 0 obj\n", substr( $p, (int) $offset, 12 ) );
		}
		$this->assertSame( $p, self::made()['pdf'] );
		$this->assertNotSame( $p, self::made( array( 'terms' => 'Due by January 5, 2027' ) )['pdf'] );
		$this->assertDoesNotMatchRegularExpression( '/CreationDate|ModDate|Producer|Creator/', $p );
		$this->assertSame( 1, preg_match( '#/ID \[<([0-9a-f]{32})> <\1>\]#', $p ) );
		$this->assertSame( 2, preg_match_all( '#/BaseFont /Helvetica(?:-Bold)?\b#', $p ) );
		$this->assertStringNotContainsString( 'FontFile', $p );
		$this->assertStringContainsString( '/Title (Invoice DESK-I-1221-ABCD from Example Co)', $p );
	}

	public function test_the_servers_language_changes_no_byte(): void {
		$want = self::made()['pdf'];
		$was  = setlocale( LC_ALL, '0' );
		foreach ( array( array( 'de_DE.UTF-8', 'de_DE', 'fr_FR.UTF-8' ), array( 'en_US.UTF-8' ), array( 'C' ) ) as $names ) {
			setlocale( LC_ALL, ...$names );
			$this->assertSame( $want, self::made()['pdf'] );
		}
		setlocale( LC_ALL, 'C' );
		setlocale( LC_ALL, false === $was ? 'C' : $was );
	}

	public function test_other_readers_find_nothing_wrong_with_it(): void {
		$has = static function ( string $bin ): bool {
			return function_exists( 'shell_exec' ) && '' !== trim( (string) shell_exec( 'command -v ' . escapeshellarg( $bin ) . ' 2>/dev/null' ) );
		};
		if ( ! $has( 'qpdf' ) || ! $has( 'pdftotext' ) ) {
			$this->markTestSkipped( 'qpdf and pdftotext are not installed here' );
		}
		foreach ( array( self::made(), self::made( array( 'page' => 'a4', 'title' => 'Étoile “Example”', 'to' => array( 'José Peña' ) ) ) ) as $r ) {
			$f = $this->file( $r['pdf'], 'read.pdf' );
			exec( 'qpdf --check ' . escapeshellarg( $f ) . ' 2>&1', $said, $code );
			$this->assertSame( 0, $code, implode( ' ', $said ) );
			$this->assertStringNotContainsStringIgnoringCase( 'warning', implode( ' ', $said ) );
			$text = (string) shell_exec( 'pdftotext -raw -enc UTF-8 ' . escapeshellarg( $f ) . ' - 2>&1' );
			$this->assertStringContainsString( 'payable and mailed to Example Co', $text );
		}
		$this->assertStringContainsString( 'José Peña', $text );
	}

	/* ── what is on it ───────────────────────────────────────────────── */

	public function test_every_word_of_the_sheet_is_on_the_paper_in_the_order_it_is_read(): void {
		$t = self::said( self::made()['pdf'] );
		foreach ( array( 'Example Co', '555-0142', 'Billed To', 'Alex Rivera', 'Example Holdings', 'Ship To', '14 Example Road', 'Date of Issue', '12/21/2026', 'Due January 5, 2027', 'Temporary invoice number',
			'Reference', 'REF-1001', 'The invoice is the same either way.', 'Blue finish, 12 x 24', 'Set of two', '$300.00', '$600.00', 'Amount Paid', '$500.00', 'December 20, 2026', 'Card', 'pay@example.com', 'Please put DESK-I-1221-ABCD on your payment.' ) as $w ) {
			$this->assertStringContainsString( $w, $t );
		}
		$at = 0;
		foreach ( array( 'Billed To', 'Description', 'Example widget', 'Service call', 'Delivery and Setup Included', 'Subtotal', 'Payments received', 'Balance due: $350.00', 'How to pay', 'First note line.', 'Due upon completion', 'DESK-I-1221-ABCD · Page 1 of 1' ) as $w ) {
			$p = strpos( $t, $w, $at );
			$this->assertNotFalse( $p, $w );
			$at = $p;
		}
	}

	public function test_an_approved_estimate_and_an_invoice_whose_balance_is_not_sure(): void {
		$none = array( 'pays' => array(), 'balance' => '', 'how' => array(), 'how_note' => '' );
		$e    = self::said( self::made( $none + array( 'noun' => 'Estimate', 'to_label' => 'Prepared For', 'approved' => 'Approved on December 21, 2026', 'totals' => array( array( 'Estimate Total (USD)', '$850.00', true ) ), 'big' => array( 'Estimate Total (USD)', '$850.00' ) ) )['pdf'] );
		$this->assertStringContainsString( 'Approved on December 21, 2026', $e );
		$this->assertStringNotContainsString( 'Payments received', $e );
		$this->assertStringNotContainsString( 'How to pay', $e );
		$u = self::said( self::made( $none + array( 'big' => null, 'totals' => array( array( 'Total', '$850.00', true ) ), 'totals_note' => 'For your current balance, call us at 555-0142.' ) )['pdf'] );
		$this->assertSame( 1, substr_count( $u, 'For your current balance, call us at 555-0142.' ) );
		$this->assertStringNotContainsString( 'Amount Due', $u );
		$this->assertStringNotContainsString( '$350.00', $u );
	}

	/* ── nothing but drawing ─────────────────────────────────────────── */

	public function test_nothing_typed_becomes_more_than_words(): void {
		$acts = '/\/(JavaScript|JS|OpenAction|AA|URI|Launch|EmbeddedFiles?|AcroForm|Annots?|Action|SubmitForm|GoToR|RichMedia|XFA|Names|ObjStm)\b/';
		$this->assertDoesNotMatchRegularExpression( $acts, self::made()['pdf'] );
		foreach ( array(
			'x) Tj ET Q /JS (app.alert(1)) >> endobj', 'ends with \\', '\\) (((( \\\\) ))', '\\101\\050', 'BT /F1 12 Tf (x) Tj ET', 'endstream endobj 9 0 obj << /OpenAction 1 0 R >>',
			'https://example.com/a?b=1&c=2', '<script>alert(1)</script> <b>x</b>', '%PDF-1.4 %%EOF', "a\x00b\x07c\x1Bd\x7Fe",
		) as $t ) {
			$p     = self::made( array( 'to' => array( $t ), 'ship' => array( $t ), 'lines' => array( array( $t, $t, '$1.00', '1', '$1.00' ) ), 'notes' => $t, 'terms' => $t, 'how' => array( array( 'Transfer:', $t ) ), 'refs' => array( array( 'Reference', $t, false ) ), 'title' => $t ) )['pdf'];
			$bones = (string) preg_replace( '/stream\n.*?\nendstream/s', 'S', $p );
			$bones = (string) preg_replace( '/\((?:[^()\\\\]|\\\\.)*\)/s', '()', $bones );
			$this->assertDoesNotMatchRegularExpression( $acts, $bones, $t );
			$clean = str_replace( ' ', '', (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $t ) );
			$this->assertGreaterThanOrEqual( 5, substr_count( str_replace( ' ', '', self::said( $p ) ), $clean ), 'printed as typed: ' . $t );
		}
	}

	/* ── letters ─────────────────────────────────────────────────────── */

	public function test_letters_it_can_print_and_look_alikes_made_plain(): void {
		foreach ( array(
			'José Peña Muñoz'                                  => 'José Peña Muñoz',
			"Jose\u{0301} Pen\u{0303}a"                        => 'José Peña',
			"\u{20AC}20 \u{201C}quoted\u{201D} \u{2013} it\u{2019}s fine\u{2026}" => "\u{20AC}20 \u{201C}quoted\u{201D} \u{2013} it\u{2019}s fine\u{2026}",
			"Te\u{200D}\u{200B}\u{FEFF}st"                     => 'Test',
			"12\u{215E} x 24\u{215B}"                          => '12 7/8 x 24 1/8',
			"\u{215C} in"                                      => '3/8 in',
			"12\u{2033} x 24\u{2032}"                          => '12" x 24\'',
			"a\u{2212}b\u{2011}c\u{2192}d"                     => 'a-b-c->d',
			"the customer\u{0092}s \u{0093}blue\u{0094} shelf \u{0096} 24 in" => "the customer\u{2019}s \u{201C}blue\u{201D} shelf \u{2013} 24 in",
		) as $in => $out ) {
			$this->assertStringContainsString( $out, self::said( self::made( array( 'notes' => (string) $in ) )['pdf'] ), (string) $in );
			$this->assertSame( '', ZEST_Desk_Pdf::cannot_print( (string) $in ) );
		}
		for ( $c = 0x80; $c <= 0x9F; $c++ ) {
			$this->assertSame( '', ZEST_Desk_Pdf::cannot_print( mb_chr( $c, 'UTF-8' ) ), dechex( $c ) );
		}
	}

	public function test_any_other_letter_is_no_pdf_and_which_letter(): void {
		$l = "\u{738B}";
		foreach ( array(
			'biz' => array( 'name' => 'Example Co', 'lines' => array( $l ) ), 'noun' => $l, 'number' => $l, 'to' => array( $l ), 'to_label' => $l, 'ship' => array( $l ), 'dates' => array( array( 'x', $l, false ) ), 'refs' => array( array( $l, 'x', false ) ), 'big' => array( 'x', $l ),
			'small' => $l, 'cols' => array( 'a', 'b', 'c', $l ), 'lines' => array( array( 'a', $l, '1', '1', '1' ) ), 'totals' => array( array( $l, '1', false ) ), 'totals_note' => $l, 'pays_label' => $l, 'pays' => array( array( $l, 'a', 'b' ) ), 'balance' => $l,
			'how' => array( array( 'a', $l ) ), 'how_label' => $l, 'how_note' => $l, 'approved' => $l, 'notes' => $l, 'notes_label' => $l, 'terms' => $l,
		) as $k => $v ) {
			$r = ZEST_Desk_Pdf::make( self::sheet( array( $k => $v ) ) );
			$this->assertSame( array( false, 'letters', $l ), array( $r['ok'], $r['why'] ?? '', $r['char'] ?? '' ), $k );
		}
		$this->assertSame( $l, ZEST_Desk_Pdf::cannot_print( 'Example ' . $l . "\u{0142}" ) );
		$this->assertSame( 'letters', ZEST_Desk_Pdf::make( self::sheet( array( 'notes' => "bad \xC3\x28 bytes" ) ) )['why'] );
	}

	public function test_money_signs_the_fonts_have_not_print_as_the_currencys_letters(): void {
		$this->assertStringContainsString( 'Rs 1,250.00', self::said( self::made( array( 'balance' => "Balance due: \u{20B9}1,250.00" ) )['pdf'] ) );
		$this->assertStringContainsString( "\u{00A3}1,250.00", self::said( self::made( array( 'balance' => "Balance due: \u{00A3}1,250.00" ) )['pdf'] ) );
		// a sign written in letters: the currency's code before a figure, and only there
		$zl = "z\u{0142}";
		$this->assertSame( "\u{0142}", ZEST_Desk_Pdf::cannot_print( $zl . '500' ) );
		$this->profile( 'PL', array( 'currency' => 'PLN', 'currency_sign' => $zl ) );
		$this->assertSame( '', ZEST_Desk_Pdf::cannot_print( $zl . '500 and ' . $zl . ' 20' ) );
		$this->assertSame( "\u{0142}", ZEST_Desk_Pdf::cannot_print( $zl . 'o' ) );
		$this->assertStringContainsString( 'Balance due: PLN 1,250.00', self::said( self::made( array( 'balance' => "Balance due: {$zl}1,250.00" ) )['pdf'] ) );
	}

	public function test_the_files_title_may_hold_any_letter(): void {
		$p = self::made( array( 'title' => "Invoice 1 from \u{738B} \u{1F33F}\nCo" ) )['pdf'];
		$this->assertStringContainsString( '/Title <FEFF' . strtoupper( bin2hex( mb_convert_encoding( "Invoice 1 from \u{738B} \u{1F33F} Co", 'UTF-16BE', 'UTF-8' ) ) ) . '>', $p );
	}

	/* ── the paper ───────────────────────────────────────────────────── */

	public function test_the_paper_is_what_the_business_prints_on(): void {
		$box = static function ( array $over = array() ): string {
			preg_match( '#/MediaBox \[0 0 (\d+ \d+)\]#', self::made( $over )['pdf'], $m );
			return $m[1];
		};
		$this->assertSame( '612 792', $box() );
		foreach ( array( 'GB' => '595 842', 'DE' => '595 842', 'AU' => '595 842', 'CA' => '612 792', 'MX' => '612 792', 'US' => '612 792' ) as $cc => $want ) {
			$this->profile( $cc );
			$this->assertSame( $want, $box(), $cc );
		}
		$this->assertSame( '595 842', $box( array( 'page' => 'a4' ) ) );
		$this->profile( 'GB' );
		$this->assertSame( '612 792', $box( array( 'page' => 'letter' ) ) );
		$this->assertStringContainsString( '/Lang (en-GB)', self::made()['pdf'] );
		$this->assertStringContainsString( '/Lang (fr-CA)', self::made( array( 'lang' => 'fr-CA' ) )['pdf'] );
		$this->assertStringContainsString( '/Lang (en-US)', self::made( array( 'lang' => 'x) >> /AA (' ) )['pdf'] );
	}

	public function test_nothing_runs_off_the_page_or_over_anything_else(): void {
		$long = str_repeat( 'Longname Example ', 6 );
		$ways = array_map( static function ( $i ) {
			return array( 'Way ' . $i . ':', str_repeat( 'words about paying this way ', 9 ) );
		}, range( 1, 8 ) );
		foreach ( array( 'letter', 'a4' ) as $page ) {
			foreach ( array(
				'ordinary'        => array(),
				'no ship to'      => array( 'ship' => array() ),
				'long names'      => array( 'to' => array( $long, str_repeat( 'M', 60 ) ), 'refs' => array( array( 'Temporary invoice number', 'DESK-I-1221-ABCD', true ), array( 'Reference', $long, false ) ), 'biz' => array( 'name' => $long, 'lines' => array( $long ) ) ),
				'a long heading'  => array( 'noun' => 'Kostenvoranschlag f\u{00FC}r Beispiel', 'cols' => array( 'Beschreibung', 'Einzelpreis netto', 'Anzahl der Teile', 'Gesamtpreis netto' ) ),
				'great sums'      => array( 'big' => array( 'Amount Due (KRW)', "\u{20A9}123,456,789.00" ), 'lines' => array( array( 'Example widget', '', "\u{20A9}12,345,678.00", '1,000.25', "\u{20A9}123,456,789.00" ) ), 'totals' => array( array( 'Subtotal', "\u{20A9}123,456,789.00", false ), array( 'Amount Due (KRW)', "\u{20A9}123,456,789.00", true ) ) ),
				'long payments'   => array( 'pays' => array( array( 'September 20, 2026', 'Bank transfer from the Example Holdings account', "\u{20A9}123,456.00" ), array( '', 'Earlier payments', '$9,123,456.00' ) ) ),
				'long ways'       => array( 'how' => array( array( 'A long label for a bank transfer here:', str_repeat( 'account words ', 12 ) ), array( 'Check:', 'payable to Example Co' ) ) ),
				'many ways'       => array( 'how' => $ways ),
				'many payments'   => array( 'pays' => array_fill( 0, 9, array( 'December 21, 2026', 'Card', '$100.00' ) ) ),
				'long words'      => array( 'lines' => array( array( str_repeat( '#', 400 ), str_repeat( 'q', 900 ), '$1.00', '1', '$1.00' ) ), 'to' => array( str_repeat( 'M', 120 ) ) ),
			) as $why => $over ) {
				$r = self::made( $over + array( 'page' => $page ) );
				foreach ( self::drawn( $r['pdf'] ) as $n => $words ) {
					$right = 'a4' === $page ? 555 : 572;
					$foot  = 'a4' === $page ? 818 : 768;
					foreach ( $words as $i => $w ) {
						$this->assertGreaterThanOrEqual( 39.9, $w[0], "$page, $why: " . $w[4] );
						$this->assertLessThanOrEqual( $right + 0.1, $w[1], "$page, $why: " . $w[4] );
						$this->assertLessThanOrEqual( $foot + 0.1, $w[2], "$page, $why: " . $w[4] );
						foreach ( array_slice( $words, $i + 1 ) as $v ) {
							$across = min( $w[1], $v[1] ) - max( $w[0], $v[0] );
							$down   = min( $w[2], $v[2] ) - max( $w[2] - 0.7 * $w[3], $v[2] - 0.7 * $v[3] );
							$this->assertFalse( $across > 0.6 && $down > 1, "$page, $why, page " . ( $n + 1 ) . ': "' . $w[4] . '" over "' . $v[4] . '"' );
						}
					}
				}
			}
		}
	}

	public function test_a_long_word_is_broken_never_cut(): void {
		$t = self::said( self::made( array( 'lines' => array( array( str_repeat( '#', 400 ), str_repeat( 'q', 900 ), '$1.00', '1', '$1.00' ) ), 'to' => array( str_repeat( 'M', 120 ) ) ) )['pdf'] );
		$this->assertSame( array( 400, 900 ), array( substr_count( $t, '#' ), substr_count( $t, 'q' ) ) );
	}

	public function test_every_due_date_and_the_numbers_label_stand_on_one_row(): void {
		foreach ( array( 'letter', 'a4' ) as $page ) {
			for ( $d = 1; $d <= 366; $d += 1 ) {
				$w = 'Due ' . gmdate( 'F j, Y', gmmktime( 12, 0, 0, 1, $d, 2028 ) );
				$p = self::made( array( 'page' => $page, 'dates' => array( array( 'Date of Issue', '12/21/2026', false ), array( '', $w, true ) ) ) )['pdf'];
				$this->assertStringContainsString( '(' . $w . ') Tj', $p );
			}
			$this->assertStringContainsString( '(Temporary estimate number) Tj', self::made( array( 'page' => $page, 'refs' => array( array( 'Temporary estimate number', 'DESK-E-1230-WWWW', true ) ) ) )['pdf'] );
		}
	}

	/* ── long documents ──────────────────────────────────────────────── */

	public function test_a_long_document_runs_onto_more_pages_whole(): void {
		$many = array();
		for ( $i = 1; $i <= 60; $i++ ) {
			$many[] = array( 'Made up line ' . $i . '.', 'Words about line ' . $i . ', long enough to wrap onto a second row of the paper for certain, as a real one does.', '$10.00', '1', '$10.00' );
		}
		$r = self::made( array( 'lines' => $many, 'notes' => trim( str_repeat( 'Note sentence one of many. ', 185 ) ) ) );
		$this->assertGreaterThanOrEqual( 3, $r['pages'] );
		$this->assertLessThanOrEqual( 8, $r['pages'] );
		$pages = array_map( static function ( $words ) {
			return implode( ' ', array_column( $words, 4 ) );
		}, self::drawn( $r['pdf'] ) );
		$this->assertCount( $r['pages'], $pages );
		$all = implode( ' ', $pages );
		for ( $i = 1; $i <= 60; $i++ ) {
			$this->assertSame( 1, substr_count( $all, 'Made up line ' . $i . '.' ) );
		}
		$with = 0;
		foreach ( $pages as $n => $p ) {
			$this->assertStringEndsWith( "DESK-I-1221-ABCD \xB7 Page " . ( $n + 1 ) . ' of ' . count( $pages ), $p );
			if ( false !== strpos( $p, 'Made up line' ) ) {
				$with++;
				$this->assertStringContainsString( 'Description Rate Qty Line Total', $p, 'the heading again on page ' . ( $n + 1 ) );
			}
		}
		$this->assertGreaterThanOrEqual( 2, $with );
		$this->assertSame( array( 185, 185 ), array( substr_count( $all, 'sentence' ), substr_count( $all, 'many.' ) ), 'the notes are whole' );
	}

	public function test_seventy_payments_and_the_ways_to_pay_after_them(): void {
		$pays = array();
		for ( $i = 1; $i <= 70; $i++ ) {
			$pays[] = array( 'December ' . ( 1 + $i % 28 ) . ', 2026', 'Check', '$' . $i . '.00' );
		}
		$r = self::made( array( 'pays' => $pays ) );
		$t = self::said( $r['pdf'] );
		$this->assertGreaterThanOrEqual( 2, $r['pages'] );
		$this->assertSame( 70, preg_match_all( '/December \d+, 2026 \$\d+\.00 Check/', $t ) );
		$this->assertGreaterThan( strpos( $t, '$70.00' ), strpos( $t, 'How to pay' ) );
	}

	public function test_too_long_and_too_tall_say_so(): void {
		$huge = array_fill( 0, 60, array( 'Line', str_repeat( 'Many words ', 420 ), '$1.00', '1', '$1.00' ) );
		$this->assertSame( array( 'ok' => false, 'why' => 'long', 'char' => '' ), ZEST_Desk_Pdf::make( self::sheet( array( 'lines' => $huge ) ) ) );
		foreach ( array( 'to', 'ship' ) as $k ) {
			$this->assertSame( 'tall', ZEST_Desk_Pdf::make( self::sheet( array( $k => array_fill( 0, 60, 'Example Homeowners' ) ) ) )['why'], $k );
		}
		self::made( array( 'to' => array_fill( 0, 20, 'Example Homeowners' ) ) );
		$this->assertSame( 'error', ZEST_Desk_Pdf::make( self::sheet( array( 'to' => array( array( 'not a word' ) ) ) ) )['why'] ?? 'error' );
	}

	/* ── the logo ────────────────────────────────────────────────────── */

	private static function chunk( string $type, string $data ): string {
		return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
	}

	/** The picture in a PDF, read back (its data is a PNG's own). */
	private static function picture_in( string $pdf, int $w, int $h ) {
		preg_match( '#/Subtype /Image .*?/Length \d+ >>\nstream\n(.*?)\nendstream\nendobj#s', $pdf, $m );
		return imagecreatefromstring( "\x89PNG\r\n\x1a\n" . self::chunk( 'IHDR', pack( 'NNCCCCC', $w, $h, 8, 2, 0, 0, 0 ) ) . self::chunk( 'IDAT', $m[1] ) . self::chunk( 'IEND', '' ) );
	}

	private static function png( int $w, int $h, int $type = 2, int $depth = 8, int $lace = 0, string $break = '' ): string {
		$parts = array( 0 => 1, 2 => 3, 6 => 4, 3 => 1 )[ $type ];
		$raw   = str_repeat( "\x00" . str_repeat( "\x00", (int) ceil( $w * $parts * $depth / 8 ) ), $h );
		$chunk = array( __CLASS__, 'chunk' );
		$p = "\x89PNG\r\n\x1a\n" . $chunk( 'IHDR', pack( 'NNCCCCC', $w, $h, $depth, $type, 0, 0, $lace ) ) . ( 3 === $type ? $chunk( 'PLTE', "\x10\x20\x30" ) : '' ) . ( 'trns' === $break ? $chunk( 'tRNS', "\0\0\0\0\0\0" ) : '' )
			. $chunk( 'IDAT', 'zlib' === $break ? 'not zlib' : gzcompress( 'short' === $break ? substr( $raw, 0, 40 ) : $raw, 6 ) ) . $chunk( 'IEND', '' );
		return 'cut' === $break ? substr( $p, 0, 60 ) : $p;
	}

	public function test_a_plain_picture_goes_in_as_it_is(): void {
		$p = self::made( array( 'logo' => $this->file( self::png( 40, 20 ), 'l.png' ) ) )['pdf'];
		$this->assertSame( 1, preg_match_all( '#/Subtype /Image\b#', $p ) );
		$this->assertStringContainsString( '/Width 40 /Height 20 /ColorSpace /DeviceRGB', $p );
		$this->assertStringContainsString( '/Predictor 15', $p );
		// a JPEG's own bytes: a frame header is all the writer reads of it
		$jpeg = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xC0\x00\x11\x08\x00\x20\x00\x60\x03\x01\x22\x00\x02\x11\x01\x03\x11\x01\xFF\xDA\x00\x0Cxxxxxxxxxx\xFF\xD9";
		$p    = self::made( array( 'logo' => $this->file( $jpeg, 'l.jpg' ) ) )['pdf'];
		$this->assertStringContainsString( '/Width 96 /Height 32 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen( $jpeg ), $p );
		$this->assertStringContainsString( $jpeg, $p );
	}

	public function test_any_other_picture_is_drawn_on_white_or_left_out(): void {
		if ( function_exists( 'imagecreatefromstring' ) && function_exists( 'imagepng' ) ) {
			foreach ( array( 'transparent' => self::png( 40, 20, 6 ), 'grey' => self::png( 40, 20, 0 ), 'a palette' => self::png( 40, 20, 3 ), 'one clear colour' => self::png( 40, 20, 2, 8, 0, 'trns' ) ) as $why => $b ) {
				$p = self::made( array( 'logo' => $this->file( $b, 'l.png' ) ) )['pdf'];
				$this->assertStringContainsString( '/Width 40 /Height 20 /ColorSpace /DeviceRGB', $p, $why );
				if ( in_array( $why, array( 'transparent', 'one clear colour' ), true ) ) {
					$this->assertSame( 0xFFFFFF, imagecolorat( self::picture_in( $p, 40, 20 ), 20, 10 ), $why . ': what was clear is white' );
				}
				$this->assertSame( $p, self::made( array( 'logo' => $this->file( $b, 'l.png' ) ) )['pdf'], $why . ': the same bytes again' );
			}
			$im = imagecreatetruecolor( 1800, 600 );
			ob_start();
			imagesavealpha( $im, true );
			imagepng( $im );
			$p = self::made( array( 'logo' => $this->file( (string) ob_get_clean(), 'l.png' ) ) )['pdf'];
			$this->assertStringContainsString( '/Width 900 /Height 300 ', $p, 'no bigger than the paper prints it' );
		}
		foreach ( array( 'cut short' => self::png( 40, 20, 2, 8, 0, 'cut' ), 'broken data' => self::png( 40, 20, 2, 8, 0, 'zlib' ), 'no picture' => '<svg xmlns="http://www.w3.org/2000/svg"/>', 'a JPEG cut short' => "\xFF\xD8\xFF\xE0\x00\x10JFIF", 'nothing' => '' ) as $why => $b ) {
			$this->assertStringNotContainsString( '/Image', self::made( array( 'logo' => $this->file( $b, 'l.png' ) ) )['pdf'], $why );
		}
		$own = $this->file( self::png( 40, 20 ), 'l.png' );
		$png = new ReflectionMethod( 'ZEST_Desk_Pdf', 'png' );
		$png->setAccessible( true );
		$this->assertIsArray( $png->invoke( null, self::png( 40, 20 ) ) );
		$this->assertNull( $png->invoke( null, substr( self::png( 40, 20 ), 0, -12 ) ), 'its end is missing: not whole' );
		$this->assertNull( $png->invoke( null, self::png( 4000, 1001 ) ), 'too many pixels to go in as they are' );
		foreach ( array( 'file://' . $own, '', sys_get_temp_dir() . '/zdz-deskpg-none.png', 'https://example.com/logo.png', 'php://filter/resource=/etc/hostname' ) as $f ) {
			$this->assertStringNotContainsString( '/Image', self::made( array( 'logo' => $f ) )['pdf'], $f );
		}
	}
}
