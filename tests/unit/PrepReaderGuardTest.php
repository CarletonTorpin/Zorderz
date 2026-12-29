<?php
/**
 * Keeping a measurement readable when the coder takes it for a private detail, and nothing else.
 *
 * The rule checked on every case (breach(), which does not ask the guard): what is sent is the whole text, coded once
 * with every rule on, with only listed things opened, or a count and listed things in lower case, or a size in sixteenths
 * written out. The coder is the real one; Bench, Wall, Post, White, Black and Brown are customers on its books.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-reader-doubles.php';

final class PrepReaderGuardTest extends ZPrepAi_Case {

	/** @return array the guard's own counts for a text. */
	private function counts( string $t, bool $cleared = false ): array {
		$r = ZPREP_Reader_Guard::parts( $this->coder, $t, $cleared );
		unset( $r['parts'] );
		return $r;
	}

	/** What a read sends for $t: the cover first. */
	private function wire( string $t ): string {
		return $this->sent( $this->cover( $t ) );
	}

	public function test_the_hazard_is_real_and_the_guard_answers_it(): void {
		$note  = "1. Corner-shelf bookcase - Shelf boards [36\" x 11.5\"] × 12\n2. Wall bookcase - Back panel [36\" x 72\"] × 3\n3. Bench bookcase - Round top [18\" x 18\"] × 5\n4. Post caps - 2 Small Square [16\" x 16\"] × 10\nSpoke to Alex, wants one more bench and the Wall bookcases white.\n";
		$naive = ZPREP_Reader_Codes::code( $this->coder, $note );
		foreach ( array( '3. Bench bookcase', '2. Wall bookcase' ) as $hidden ) {
			$this->assertStringNotContainsString( $hidden, $naive, 'coded whole, the piece\'s word is hidden' );
		}
		$this->assertStringNotContainsStringIgnoringCase( '2 small square', $naive );
		$parts = $this->parts( $note );
		$this->assertSame( str_replace( '2 Small Square', '2 small square', $note ), implode( '', array_column( $parts, 'text' ) ), 'the parts are the note itself, one phrase in lower case apart' );
		$own = array_filter( array_column( $parts, 'company' ) );
		$this->assertGreaterThan( 0, count( $own ) );
		$this->assertLessThan( count( $parts ), count( $own ) );
		$sent = $this->sent( $note );
		foreach ( explode( "\n", trim( str_replace( '2 Small Square', '2 small square', $note ) ) ) as $l ) {
			$this->assertStringContainsString( (string) preg_replace( '/^Spoke to Alex/', '', $l ), $sent );
		}
		$this->assertMatchesRegularExpression( '/Spoke to ⟦e:[^⟧]+⟧, wants one more bench and the Wall bookcases white/u', $sent, 'a first name on the same line is still coded' );
		$this->assertSame( '', $this->breach( $note ) );

		$this->seed( self::PLAIN );
		$this->assertSame( array(), array_filter( array_column( $this->parts( $note ), 'company' ) ), 'with no such customer nothing is relaxed' );
	}

	public function test_a_customer_stays_coded_on_a_guarded_line(): void {
		$s = $this->sent( "Customer: Robin Bench — 3 Bench bookcases [12\" x 24\"]\nAddress: 12 Bench Way, Springfield\nBench bookcase × 2 at 77 Post Row\n" );
		$this->assertStringNotContainsString( 'Robin', self::outside( $s ) );
		$this->assertStringContainsString( '3 Bench bookcases [12" x 24"]', $s );
		$this->assertStringNotContainsStringIgnoringCase( '12 Bench Way', $s, 'a street that only shares a word with a piece' );
		$this->assertStringNotContainsStringIgnoringCase( '77 Post Row', $s );
		$this->assertMatchesRegularExpression( '/^the ⟦e:[^⟧]+⟧ job is Friday/u', $this->sent( "the Wall job is Friday\n" ) );
		$s = $this->sent( "Remake for Alex M. Example, 2 Bench 12 x 24 black\nMr. Example wants the Wall bookcases white\n" );
		$this->assertSame( array(), self::leaks( $s, array( 'Alex', 'Example' ) ) );
		$this->assertStringContainsString( '2 Bench 12 x 24 black', $s );
		$this->assertStringContainsString( 'the Wall bookcases white', $s );
		$long = 'Walkthrough: spoke to Alex at the front, the wall on side 2 has two bookcases, per Alex the Example house was painted, Mrs. Example wants white, the Bench above the garage is 12 x 24, called Alex back.';
		$s    = $this->sent( $long );
		$this->assertSame( array(), self::leaks( $s, array( 'Alex', 'Example' ) ) );
		$this->assertStringContainsString( 'the wall on side 2', $s );
		$this->assertMatchesRegularExpression( '/the ⟦e:[^⟧]+⟧ above the garage is 12 x 24/u', $s, 'nothing beside it says it is a piece: it stays sealed' );
		$this->assertSame( 1, $this->counts( $long )['words'], 'and is counted' );
		$s = $this->sent( "Install panels for\nwall bookcases 10 x 8\nExample said the drywall is fine\n" );
		$this->assertStringNotContainsString( 'Example', self::outside( $s ), '"drywall" is not "wall"' );
		$this->assertStringContainsString( 'wall bookcases 10 x 8', $s );
	}

	/** A size on one line is never joined to a shape on the next, and a count before a shape is kept. */
	public function test_a_count_and_a_shape_is_not_a_street(): void {
		$t = "Bench 12 x 24\nSmall Square 40 x 20\nWall bookcases x 4\nSmall Circle x 2\ncorner-shelf 10 x 30 x 12\nTop Row 10 x 30\n";
		foreach ( array( self::PLAIN + self::THINGS, self::PLAIN ) as $books ) {
			$this->seed( $books );
			$this->assertSame( mb_strtolower( $t ), mb_strtolower( $this->sent( $t ) ) );
			$this->assertSame( '', $this->breach( $t ) );
		}
		$this->seed( self::PLAIN + self::THINGS );
		$t = "40 x 20 small round, 2 Top Row\n6. Post bookcase - 2 Small Square [40\" x 20\"] × 2\nadd 2 Small Square headboards\n2 Small Square 40 x 20, White, Side 2\nadd 2 Small Circle bookcases\n";
		$s = $this->sent( $t );
		foreach ( array( "40 x 20 small round, 2 top row\n", '- 2 small square [40" x 20"] × 2', 'add 2 small square headboards', '2 small square 40 x 20, White, Side 2', 'add 2 small circle bookcases' ) as $l ) {
			$this->assertStringContainsStringIgnoringCase( $l, $s );   // (as written where the coder sees the count itself)
		}
		$this->assertSame( 0, $this->counts( $t )['hidden'] );
		$s = $this->sent( "Robin Bench: Bench bookcase, 2 Top Row 10 x 30\n" );
		$this->assertMatchesRegularExpression( '/⟦c:\d+⟧: Bench bookcase, ⟦e:/u', $s, 'a count right after a coded name is not opened' );
	}

	/** An address made of listed words stays coded, in any letter case. */
	public function test_a_street_made_of_things_stays_coded(): void {
		$s   = $this->sent( "Address: 1450 Point Post Circle, Springfield, NY 10001\nJob at 77 Post Row\n22 High Point\nRemake for Alex Example, 100 Post Circle\n8 Upper Square, Springfield, NY\n310 Round Top Circle\nAddress: 8 Upper Square [gate at 4 x 6]\n" );
		$bad = array();
		foreach ( array( 'Point Post Circle', 'Post Row', 'High Point', '100 Post', 'Upper Square', 'Round Top Circle' ) as $a ) {
			if ( false !== stripos( $s, $a ) ) {
				$bad[] = $a;
			}
		}
		$this->assertSame( array(), $bad );
	}

	/** What the whole text coded once would seal is never sent, whatever the parts. */
	public function test_the_whole_text_is_the_reference(): void {
		$cases = array(
			'an entry code on the line after its label'            => array( "Gate code:\n4821\nBench 12 x 24\n", array( '4821' ) ),
			'an entry code answered on the next line'              => array( "What is the gate code?\n4821\n", array( '4821' ) ),
			'a street broken across two lines'                     => array( "Job is at 1450 Example\nAvenue in Springfield\n", array( '1450' ) ),
			'a phone broken across two lines'                      => array( "Call her at (212) 555\n0177 after 3\n", array( '0177' ) ),
			'a gate code after a customer named for a thing'       => array( 'Gate code for the Post house is 4821. Post bookcase 12 x 24', array( '4821' ) ),
			'a full name that ends in a thing, after a cut code'   => array( 'Lockbox 5521. Bench bookcase, Robin Bench 12 x 24', array( 'Robin', '5521' ) ),
			'a street named for a thing, after a possessive'       => array( "Mrs. Example's Post bookcase, 1450 Post Rd, Springfield", array( '1450', 'Post Rd' ) ),
			'the same, after a full stop'                          => array( "Example's Bench bookcase. 1450 Bench Ave", array( '1450', 'Bench Ave' ) ),
			'an e-mail that starts with a thing'                   => array( "Example's Wall quote: Wall@example.com", array( '@example.com' ) ),
			'a cut code, then a thing, then a name'                => array( 'Gate 4821, Wall bookcases, Riley Wall', array( '4821' ) ),
			'a street after a name and a comma'                    => array( 'Avery Newton, 12 Post Circle, Springfield - bench 12 x 24 x2', array( '12 post', '12 Post' ) ),
			'a street after a name'                                => array( 'Avery Newton 45 Post Point Springfield 10001 / 3 bench 12 x 24', array( '45 ', 'ost p', 'ost P' ) ),
			'a street after "for"'                                 => array( 'Remake for 8 High Point, Northtown: corner-shelf 10 x 30 x 6', array( 'igh ' ) ),
			'a street after "to" and a name'                       => array( 'Deliver to Newton, 21 Bay Circle. 2 panel 12.5 x 10', array( 'ay ' ) ),
			'a street with a street word after it'                 => array( '12 Post Point Rd, Springfield, NY 10001 - bench 12 x 24', array( 'ost P', 'ost p' ) ),
			'a long house number is never a count'                 => array( '19912 Small Square, then 12 Small Square 40 x 20', array( '19912' ) ),
			'a street alone on its line'                           => array( "12 Post Circle\n", array( '12 post', '12 Post' ) ),
			'a street right after a coded name, a count after it'  => array( 'Robin Bench 12 Post Circle 2 bench 12 x 24', array( '12 post', '12 Post' ) ),
			'a street after "for", with a count after it'          => array( 'Remake for 8 High Point 2 bench 12 x 24', array( 'igh ' ) ),
			'a street after a name on no list, a count after it'   => array( 'Newton 45 Post Point 3 bench 12 x 24', array( '45 ' ) ),
			'a four-digit number before a shape'                   => array( '1450 Small Square 40 x 20', array( '1450' ) ),
			'a street with a count and a town later on the line'   => array( '12 Post Circle 2 bench 12 x 24, Springfield', array( '12 post', '12 Post' ) ),
			'a street with a count and a postcode later'           => array( '12 Post Circle 2 bench 12 x 24 Springfield 10001', array( '12 post', '12 Post' ) ),
			'a number at a line end is a size only after an "x"'   => array( "Meet at 1450\nPost Circle\n", array( '1450' ) ),
			'a street after a coded name and an opened word'       => array( 'Alex Example - Wall 12 Post Circle 2 bench 12 x 24', array( '12 post', '12 Post' ) ),
			'a second gate code after a thing'                     => array( "77 Post Row, Gate code 4821, Springfield  Wall. 4821\nblack, 12 Post Circle: Post  Springfield, NY 10001  [40\" x 20\"]\ncorner-shelf. white  2 Small Square\n12 Post Circle: —\r\n", array() ),
			'a cut code that the words after a colour belong to'   => array( "Lockbox 5521 - called - Phone:\nSpringfield, NY 10001 - Spoke to  white\r\n12 x 24 per\n4821\r\nExample\nat 1450 Example Avenue: — —: Bench\r\nSpringfield, NY 10001\nGate code 4821\nbench: ", array() ),
			'a thing right after the same word in a name'          => array( "3.\nalex@example.com Riley Wall. Wall, 8 High Point: Example - —, 12 x 24\nAddress: wants. panel - ", array() ),
			'a code whose words reach a number before a thing'     => array( "Gate code 4821, gate code:, black  job\nSpringfield, NY 10001, Wall 19912 Small Square ", array( '10001', '19912' ) ),
			'the same code again after an opened thing'            => array( "1450 Post Rd: Gate code 4821\r\nbookcases\tBench Garage: 2580\t4821 - 4821, Riley Wall ", array() ),
			'a name right after a count and a shape'               => array( '6. Post bookcase — 2 Small Square Alex wants white [40" x 20"]', array() ),
		);
		$bad = array();
		foreach ( $cases as $what => $c ) {
			$b   = $this->breach( $c[0] );
			$hit = self::leaks( $this->sent( $c[0] ), $c[1] );
			if ( '' !== $b || $hit ) {
				$bad[ $what ] = array( $b, $hit, self::flat( $this->sent( $c[0] ) ) );
			}
		}
		$this->assertSame( array(), $bad );
		$this->seed( self::PLAIN );
		foreach ( array( "Gate code:\n4821\nBench 12 x 24\n", "Job is at 1450 Example\nAvenue in Springfield\n", '12 Post Circle, Springfield - bench 12 x 24' ) as $t ) {
			$this->assertSame( '', $this->breach( $t ), 'none of it needs a customer named for a thing' );
		}
	}

	/** What stays hidden that a cutter would miss is counted. */
	public function test_what_stays_hidden_is_counted(): void {
		$this->assertSame( 1, $this->counts( "Garage: 2580 bench 12 x 24\n" )['hidden'], 'a keypad code beside a size' );
		$this->assertSame( 0, $this->counts( "Panel run 100.0625 in. x 30 in.\n" )['hidden'] );
		$this->assertSame( 0, $this->counts( "Address: 1450 Example Avenue, Springfield, NY 10001\nPhone: (555) 555-0177\n" )['hidden'], 'an address is not a measurement line' );
		$c = $this->counts( "the Wall job, per Riley Wall: Bench 12 x 24\n" );
		$this->assertSame( array( 1, 1, false ), array( $c['opened'], $c['words'], $c['capped'] ), 'the piece is opened; the customer on the same line is not, and is counted' );
		$this->assertSame( 0, $this->counts( "Bench\nall white\n" )['words'], 'off a measurement line a lone thing is somebody\'s name' );
		$this->assertSame( 1, $this->counts( "Bench\nall white\n", true )['words'], 'unless the cover cleared the line' );
	}

	/** A thing beside a size, a count or another thing is a piece; beside anything that says person it is somebody. */
	public function test_a_thing_is_opened_by_what_is_beside_it(): void {
		$bad = array();
		foreach ( array( 'Bench Brown 12 x 24', '3. Bench panel - Brown [12" x 24"] × 2', 'Color: Brown', 'all black install side 2 first', 'Post - Bench: 9 x 9', 'x 2 White, install Friday', 'make the side panels white', '3. Bench panel [12" x 24"] × 2 white, install Friday' ) as $t ) {
			$s = $this->sent( $t . "\n" );
			if ( $t . "\n" !== $s ) {
				$bad[] = self::flat( $s );
			}
		}
		$this->assertSame( array(), $bad );
		$this->assertKept( array(
			'the Wall job is Friday' => 'Wall', 'Mr. Brown wants 2 more' => 'Brown', 'Spoke to Wall about the bookcases' => 'Wall', 'per Bench, use white' => 'Bench', 'Brown, 1450 Example Avenue, 12 x 24 bench' => 'Brown', 'Brown: (555) 555-0177' => 'Brown',
			'Example-Brown 12 x 24' => 'Brown', 'Example & Wall 10 x 8' => 'Wall', 'the Wall install is Friday' => 'Wall', "Wall's bookcases are done" => 'Wall', 'Customer: Wall' => 'Wall', 'the Brown house, 12 x 24 bench' => 'Brown', 'Wall called, wants 12 x 24' => 'Wall',
			'Bench said to add one 12 x 24' => 'Bench', 'Brown needs one 12 x 24' => 'Brown',
		) );
	}

	/** A measurement in sixteenths beside a size sign or an inch mark is read; a phone number is never opened. */
	public function test_a_width_in_sixteenths_is_not_a_phone_number(): void {
		$bad = array();
		// a number that begins with a 1 is nobody's phone number to the coder either; one that could be is written with one more zero
		foreach ( array( 'wall panel 100.0625 x 30' => '100.0625 x 30', 'bay 2: 30 x 100.0625' => '30 x 100.0625', 'panel 120.4375" wide' => '120.4375" wide', '100.0625 x 120.4375' => '100.0625 x 120.4375', 'Wall panel 100.0625 in. x 30 in.' => '100.0625 in. x 30 in.', 'wall panel 250.0625 x 30' => '250.06250 x 30', 'bay 2: 30 x 250.0625' => '30 x 250.06250', 'panel 220.4375" wide' => '220.43750" wide', '250.0625 x 220.4375' => '250.06250 x 220.43750', 'Wall panel 250.0625 in. x 30 in.' => '250.06250 in. x 30 in.' ) as $t => $want ) {
			$s = $this->wire( $t . "\n" );
			if ( false === strpos( $s, $want ) ) {
				$bad[] = self::flat( $s );
			}
		}
		// the last four digits have to be sixteenths here, so they cannot be of the reserved numbers; the exchange 555 is nobody's
		foreach ( array( 'call 555.1875 x 30', 'Phone 555.2500 x 30', '555-555.1875 x 30', '555.0177 x 30', '555-1875 x 30', '(555) 555-1875 x 30', '555.1875', 'cell: 555.1875" ', 'reach her at 555.1875 x 30', 'no. 555.1875 x 30' ) as $t ) {
			$s = $this->wire( $t . "\n" );
			if ( preg_match( '/\d{3}[.\-]\d{4}/', self::outside( $s ) ) ) {
				$bad[] = self::flat( $s );
			}
		}
		$this->assertSame( array(), $bad );
	}

	/** An opening the second pass would answer by sealing something else is not made, and the number is counted. */
	public function test_what_is_checked_is_what_goes_out(): void {
		$t = "Lockbox 5521 - black - 100.0625 x 30, wants: 4821\nBench 12 x 24\n";
		$this->assertSame( '', $this->breach( $t ) );
		$this->assertGreaterThanOrEqual( 1, $this->counts( $t )['hidden'] );
		$this->assertSame( array(), self::leaks( $this->sent( $t ), array( '5521' ) ) );
	}

	/** Two things side by side, each a customer's surname: no part is only a space, which the router would drop. */
	public function test_no_part_is_blank(): void {
		$t     = "Bench Wall 12 x 24\nPost - Bench: 9 x 9\n";
		$parts = $this->parts( $t );
		$this->assertGreaterThanOrEqual( 4, count( $parts ) );
		foreach ( $parts as $p ) {
			$this->assertMatchesRegularExpression( '/[\p{L}\p{N}]/u', $p['text'] );
		}
		$this->assertSame( $t, implode( '', array_column( $parts, 'text' ) ) );
	}

	/** Very many collisions: a bounded number is opened, every word is still sent, and the rest are counted. */
	public function test_the_work_is_bounded(): void {
		$long = '';
		for ( $i = 1; $i <= 88; $i++ ) {
			$long .= $i . ". Bench bookcase, per Alex Example [12\" x 24\"] × 2\n";
		}
		$GLOBALS['zdz_test_filters']['zprep_ai_guard_seconds'] = static function () { return 600; };   // this check is of the count, whatever the machine's speed
		$r = ZPREP_Reader_Guard::parts( $this->coder, $long );
		$this->assertSame( array( ZPREP_Reader_Guard::WORDS_MAX, true, 88 - ZPREP_Reader_Guard::WORDS_MAX ), array( $r['opened'], $r['capped'], $r['words'] ) );
		$this->assertSame( $long, implode( '', array_column( $r['parts'], 'text' ) ) );
		$s = '';
		foreach ( $r['parts'] as $p ) {
			$s .= ZPREP_Reader_Codes::code( $this->coder, $p['text'], $p['company'] ? array( 'company' => true ) : array() );
		}
		$this->assertSame( array(), self::leaks( $s, array( 'Alex', 'Example' ) ), 'private details are coded past the limit as before it' );
		$GLOBALS['zdz_test_filters']['zprep_ai_guard_seconds'] = static function () { return -1; };
		$r = ZPREP_Reader_Guard::parts( $this->coder, $long );
		$this->assertSame( array( 1, 0, true, 88 ), array( count( $r['parts'] ), $r['opened'], $r['capped'], $r['words'] ), 'with no time nothing is opened, and all of it is counted' );
		$this->assertSame( $long, $r['parts'][0]['text'] );
	}

	/** The guard is a help, never a gate. */
	public function test_without_a_coder_or_with_a_broken_one_the_text_is_one_part(): void {
		$whole = array( array( 'text' => 'Bench 12 x 24', 'company' => false ) );
		$this->assertSame( $whole, ZPREP_Reader_Guard::parts( null, 'Bench 12 x 24' )['parts'] );
		$broken = new class() {
			public function encode() { throw new RuntimeException( 'broken' ); }
			public function open( $c ) { return null; }
		};
		$this->assertSame( $whole, ZPREP_Reader_Guard::parts( $broken, 'Bench 12 x 24' )['parts'] );
		$cut = substr( "2 Bench 12 x 24 black — ½ inch\n", 0, 23 );
		$this->assertFalse( mb_check_encoding( $cut, 'UTF-8' ) );
		$this->assertStringContainsString( '2 Bench 12 x 24 black', $this->sent( $cut ), 'a paste cut in the middle of a character is still read' );
	}

	public function test_shuffled_notes_open_only_listed_things(): void {
		$bits = array( 'Alex Example', 'Robin Bench', 'Example', 'Alex', 'Mr. Example', "Example's", 'Riley Wall', 'the Wall job', 'Post', 'Bench', 'Wall', 'bench', 'WALL', 'White', 'black', 'white', '1450 Example Avenue', '12 Post Circle', '77 Post Row', '1450 Post Rd', '8 High Point', '19912 Small Square',
			'(555) 555-0177', '555-555-0177', '555.0177', 'alex@example.com', 'wall@example.com', 'Gate code 4821', 'gate code:', '4821', 'Lockbox 5521', 'Garage: 2580', '2 Small Square', '3 Top Row', '2 Small Circle', 'Small Square', 'Top Row', '12 x 24', '10 x 30 x 12', '[40" x 20"]', '100.0625 x 30', '× 2', 'x 4',
			'bookcase', 'bookcases', 'panel', 'install Friday', 'job', 'Springfield', 'Springfield, NY 10001', 'Address:', 'Customer:', 'Phone:', 'for', 'at', 'called', 'Spoke to', 'per', 'wants', 'corner-shelf', 'headboard', '3.', '—' );
		$seps = array( ' ', ' ', ' ', ', ', "\n", "\n", ' - ', '. ', ': ', "\r\n", '  ', "\t" );
		mt_srand( 20261120 );
		$bad = array();
		for ( $n = 0; $n < 120 && count( $bad ) < 3; $n++ ) {
			$t = '';
			for ( $k = mt_rand( 2, 14 ); $k > 0; $k-- ) {
				$t .= $bits[ mt_rand( 0, count( $bits ) - 1 ) ] . $seps[ mt_rand( 0, count( $seps ) - 1 ) ];
			}
			$b = $this->breach( $t );
			if ( '' !== $b ) {
				$bad[] = array( $b, $t );
			}
		}
		$this->assertSame( array(), $bad );
	}
}
