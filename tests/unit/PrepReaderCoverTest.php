<?php
/**
 * Prep's own cover: a line of a job's notes leaves for the Ai only when everything on it is explained.
 *
 *   - names, streets, towns, phones, mail addresses, entry codes, money and a person's circumstances never leave, in
 *     whatever shape they are written, whether or not the site's books know the name;
 *   - a line that names a customer the site knows still leaves, with the name covered;
 *   - what a cutter writes is read as written: sizes, counts, shapes, colours, the business's own pieces;
 *   - a held line that could change a row is shown to the office, word for word, with the reason that held it; an entry
 *     code never is, as digits;
 *   - everything covered is put back for the person at the screen.
 *
 * The coder is the real one. What is checked is the text that would leave the site.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-reader-doubles.php';

final class PrepReaderCoverTest extends ZPrepAi_Case {

	/** What a read sends for $t: the cover, then the guard, then the coder. */
	private function wire( string $t ): string {
		return $this->sent( $this->cover( $t ) );
	}

	/** The whole words of $words that stand outside the codes, case kept: "An" is not "and". */
	private static function seen( string $sent, array $words ): array {
		$hit = array();
		foreach ( $words as $w ) {
			if ( preg_match( '/(?<![\p{L}\d])' . preg_quote( $w, '/' ) . '(?![\p{L}\d])/u', self::outside( $sent ) ) ) {
				$hit[] = $w;
			}
		}
		return $hit;
	}

	/** @param array<string,array{0:string,1:string[]}> $cases what it is => [ the note, the words that may not leave ]. */
	private function assertNothingPrivateLeaves( array $cases, bool $whole_words = false ): void {
		$bad = array();
		foreach ( $cases as $what => $c ) {
			$covered = $this->cover( $c[0] );
			$sent    = $this->sent( $covered );
			$hit     = $whole_words ? self::seen( $sent, $c[1] ) : self::leaks( $sent, $c[1] );
			if ( $hit || '' !== $this->breach( $covered ) || '' !== self::off_list( $sent ) || ! $this->put_back( $covered, $c[0] ) ) {
				$bad[ $what ] = array( $hit, $this->breach( $covered ), self::off_list( $sent ), self::flat( $sent ), $this->put_back( $covered, $c[0] ) );
			}
		}
		$this->assertSame( array(), $bad );
	}

	/* ── a job's note, whole ────────────────────────────────────────────── */

	const NOTE = "=== BASE MEASUREMENTS (primary block — source of truth for sizes) ===\n"
		. "=== ZDZ Measurements - FULL MEASUREMENTS ===\n"
		. "Customer: Alex Example\nAddress: 1450 Example Avenue, Springfield, NY 10001\nPhone: (555) 555-0177\nEmail: alex@example.com\nEstimate #: 1001\nSalesperson: RL\n\n"
		. "-- LINE ITEMS (with measurements) --\n"
		. "1. Corner-shelf bookcase - Shelf boards [36\" x 11.5\"] × 12\n"
		. "2. Wall bookcase - Back panel, plywood [36\" x 72\"] × 3\n"
		. "3. Bench - Round top [18\" x 18\"] × 5\n"
		. "4. Bench top - 2 Small Square [16\" x 16\"] × 10\n"
		. "5. Bookcase Installation - All bookcases × 1\n\n"
		. "Gate code 4821# at the side.\n\n"
		. "=== ADJUSTMENT NOTES (apply these to the base — they may add, remove, recolour, or re-size items) ===\n"
		. "--- Adjustment note 1 ---\n"
		. "Called Alex about timing, she is fine with the 30th.\n"
		. "Spoke to Alex, wants one more bench and the Wall bookcases white.\n";

	const PRIVATE_WORDS = array( 'Alex', 'Example', '1450', 'Springfield', '10001', '555-0177', '(212)', 'alex@', '1001', 'RL', '4821' );

	public function test_an_ordinary_job_is_read_and_nothing_private_leaves(): void {
		foreach ( array( self::PLAIN + self::THINGS, self::PLAIN ) as $books ) {
			$this->seed( $books );
			$c = $this->cover( self::NOTE );
			$s = $this->sent( $c );
			$this->assertSame( array(), self::leaks( $s, self::PRIVATE_WORDS ) );
			foreach ( array(
				'1. Corner-shelf bookcase - Shelf boards [36" x 11.5"] × 12',
				'2. Wall bookcase - Back panel, plywood [36" x 72"] × 3',
				'3. Bench - Round top [18" x 18"] × 5',
				'5. Bookcase Installation - All bookcases × 1',
				', wants one more bench and the Wall bookcases white.',
				'about timing, she is fine with the 30th.',
				'=== ZDZ Measurements - FULL MEASUREMENTS ===',
				'--- Adjustment note 1 ---',
				'Customer: [private 1]',
			) as $line ) {
				$this->assertStringContainsString( $line, $s );
			}
			$this->assertStringContainsStringIgnoringCase( '4. Bench top - 2 Small Square [16" x 16"] × 10', $s );
			$this->assertSame( array(), $this->last->held(), 'an ordinary job says nothing: none of what is hidden is a measurement' );
			$this->assertGreaterThanOrEqual( 6, $this->last->covered() );
			$this->assertTrue( $this->put_back( $c, self::NOTE ) );
		}
	}

	/** The rows, sizes, headings and rules the two apps write are read as written; stamps, totals and photo links are not, and nobody is bothered with them. */
	public function test_notes_the_estimates_app_writes(): void {
		$note = "=== ZDZ Measurements - FULL MEASUREMENTS - MEASUREMENTS ADDED ===\nCustomer: Jordan Sample\nAddress: 12 Sample Road, Northtown, NY 10002\nEstimate #: 1002\nSalesperson: RL\nInvoice #: 1003\n"
			. "Measurements added: 2026-11-02T17:10:00Z by RL\n"
			. "(Measured after the estimate was made. The estimate and any invoice were NOT changed, and there are no prices here. This block replaces any earlier measurement block on this lead.)\n\n"
			. "-- LINE ITEMS (with measurements) --\n"
			. "1. Table top - half circle [48\" x 24\"] × 1\n"
			. "2. Shelf board - Plywood, corner-shelf bookcase [30\" x 11.25\"] × 9\n   Note: cut tight, black\n"
			. "3. Sink cabinet - white [24\" x 32.5\"] × 1\n   Team: Water pipe: left (as seen from front) - Drain: right (on the other side)\n"
			. "4. Sink cabinet - white [36\" x 32.5\"] × 1\n   Team: Water pipe: left as seen from back (right from front) - Drain: right (as the notes say). CHECK: the notes put \"Drain\" on the right, but \"Water pipe\" on the right means left.\n"
			. "5. Headboard - cut to length [60\" x 22\"] × 2\n"
			. "6. Tax Included × 1\n\n"
			. "-- PHOTOS AND SKETCHES --\nPhoto 1: https://example.com/a/photo-1.jpg\n(Measurement photos for the team, not the customer)\n"
			. "=== ZDZ Measurements - CHANGES SAVED ===\nEstimate #1002 · saved by RL · 11/4/2026 9:15 AM\nChange saved: 2026-12-07T18:00:00Z\nEstimate #: 1002\nNote written: 2026-12-07T18:00:00Z\n"
			. "• Line 2 (Shelf board): quantity 9 to 10\nLine 5 (Headboard panel): quantity 2 → 4\nTable top: quantity changed from 1 to 3\n"
			. "Added: Bench top (quantity 1)\nRemoved: Table top (quantity 3)\nLine 1 removed: Table top\nLine 7 added: Bench top\n"
			. "On invoice #1042: Line 5 (Headboard panel): quantity 2 to 4\n"
			. "• Line 2: color \"White\" → \"Black\"\n• Line 2: price 15.00 → 18.00\nNew Total: 1,040.00\n"
			. "Why: shelves recounted on site\n"
			. "[Zorderz Prep] Auto-promoted to \"Cut\": billing estimate #1002 is accepted. Trigger: billing-sync/cron.\n";
		// the business keeps which side the water comes in at, in the Estimates app
		$GLOBALS['zdz_test_options']['zest_side_notes'] = array( array( 'name' => 'Water pipe', 'words' => array( 'water pipe' ), 'on' => array(), 'seen_from' => array( 'front', 'back' ), 'opposite' => array( 'name' => 'Drain', 'words' => array( 'drain' ), 'items' => array( 'cabinet' ) ) ) );
		foreach ( array( self::PLAIN, self::PLAIN + self::THINGS ) as $books ) {
			$this->seed( $books );
			$c   = $this->cover( $note );
			$s   = $this->sent( $c );
			$bad = array();
			foreach ( explode( "\n", $note ) as $l ) {
				if ( preg_match( '/\[\d|× ?\d|quantity|^-- |^=== |^\(Meas|^   |Line \d|^Why/u', $l ) && ! preg_match( '/price|On invoice/', $l ) && false === strpos( "\n" . $c . "\n", "\n" . $l . "\n" ) ) {
					$bad[] = $l;
				}
			}
			$this->assertSame( array(), $bad );
			$this->assertStringContainsString( 'On invoice #[private', $s );
			$this->assertStringContainsString( ']: Line 5 (Headboard panel): quantity 2 to 4', $s, 'a change made on a document is read; the document\'s number is covered' );
			$this->assertSame( array(), self::leaks( $s, array( 'Jordan', 'Sample Road', 'Northtown', '10002', '1002', '1003', '1042', 'example.com', 'RL', '1,040' ) ) );
			$this->assertSame( array(), $this->last->held(), 'a stamp, a total, a photo link, a price change and a log line are held back and nobody is told' );
			$this->assertTrue( $this->put_back( $c, $note ) );
		}
		// what opens those lines opens nothing else
		$this->seed( self::PLAIN );
		$this->assertKept( array(
			'   Team: Brown'                                         => 'Brown',
			'Team: Drain: Brown (as the notes say)'                   => 'Brown',
			'Team: Water pipe: left (as seen from Brown)'            => 'Brown',
			'Team: Water pipe: left (as seen from front) - Brown'    => 'Brown',
			'=== ZDZ Measurements - BROWN ==='                       => 'BROWN',
			'4. Len Bench × 2'                                      => 'Len',
			'3. Optional Avery Bench × 1'                           => 'Avery',
			'Bookcases for Brown: 2 bench'                            => 'Brown',
			'• Line 2: notes "call Brown" → "Brown"'                 => 'Brown',
			'On invoice #1042: Avery wants 2 more'                   => 'Avery',
			'• Line 7 (Avery Example): quantity 1 → 2'               => 'Avery',
		) );
	}

	/** Prep's own headings and its closing rule leave whole, whatever words they use. */
	public function test_the_text_prep_builds_is_not_held_back(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/includes/class-zprep-crm.php';
		$crm = ( new ReflectionClass( 'ZPREP_Crm' ) )->newInstanceWithoutConstructor();
		$in  = $crm->build_parse_input( array( "=== ZDZ Measurements - FULL MEASUREMENTS ===\n1. Bench panel [12\" x 24\"] × 2", 'Add one more bench panel, white.' ) );
		$this->assertStringContainsString( 'BASE MEASUREMENTS', $in );
		$this->assertStringContainsString( 'ADJUSTMENT NOTES', $in );
		$this->seed( self::PLAIN );
		$this->assertSame( $in, $this->cover( $in ) );
	}

	/* ── what never leaves ──────────────────────────────────────────────── */

	public function test_people_places_and_ways_to_reach_them(): void {
		$this->assertNothingPrivateLeaves( array(
			'line ends of every kind'                 => array( "Customer: Avery Newton\r\nAddress: 77 Calle Avery, Springfield 10001\r\nCity: Springfield\r\nBench 12 x 24\r\n", array( 'Avery', 'Newton', 'Calle', 'Springfield', '10001' ) ),
			'a first name beside a surname that is a thing' => array( "Riley Wall called, wants 2 more bench\n", array( 'Riley', 'Wall' ) ),
			'a surname that is a thing, in sentences' => array( "Wall left a message\nWall 8-12 Friday\nInv 1001 Wall\nthe Wall remeasure is Friday\nThe Walls are out of town until the 5th\nAvery Wall - 3 bench bookcases 12 x 24\n", array( 'Wall', 'Avery', '1001' ) ),
			'phones with a dot or a space'            => array( "office 555.5000 x 12\ntry her at work 555.2500 in the afternoon\nok to ring 555.7500 by 5pm\n555 0177\n212 5550177\n+44 20 7946 0018\n", array( '555', '0177', '7946' ) ),
			'a street broken after "by"'              => array( "stop by 1450\nPost Circle before noon\n", array( '1450', 'ost', 'ircle' ) ),
			'colour surnames where they are people'   => array( "Remake for Brown\nLeft voicemail for White\nBlack is home after 3\nHi Brown,\nMrs. White approved\nSpoke to White\n", array( 'Brown', 'White', 'Black' ) ),
			'a name in any shape of field'            => array( "Customer - Avery Newton\nCustomer:\nAvery Newton\n- Customer: Avery Newton\nCust: Avery Newton\nOwner: Avery Newton\nCustomer address: 77 Calle Avery Springfield 10001\nCustomer: Avery Newton and Drew Newton (front house)\n[Avery approved white]\navery will call, the Newtons are away\n", array( 'Avery', 'Newton', 'Drew', 'avery', 'Calle', 'Springfield', '10001' ) ),
			'streets and towns in odd layouts'        => array( "Address: 1450 Example Avenue, Unit 4, Springfield, NY 10001\nheading to Springfield\nNorthtown, AZ 85001\nSampletown, Ny 10001\n1450 Calle Avery\n1450 EXAMPLE AVENUE\nmail to northtown\n", array( 'Springfield', 'Northtown', '85001', 'Sampletown', '10001', '1450', 'Avery', 'EXAMPLE', 'Example', 'northtown' ) ),
			'entry codes'                             => array( "Lockbox 7734 Left of door\nKeypad 4821 Brown door\nGate code 4821#\n", array( '7734', '4821' ) ),
			'another alphabet, two spaces, a relative, a contact' => array( "Жж Тест wants white\nAvery  Wall 12 x 24\nWife: June\nGate contact (Will)\n", array( 'Жж', 'Тест', 'Avery', 'Wall', 'June', 'Will' ) ),
			'an address in words, wide digits, a birth date, a code as a time, a range or digit by digit' => array( "avery at example dot test\n４５２１ bench\nEst 941 bench bookcases\nDOB 3/14/61\ngate 48:21\ngate 48-21\n4 8 2 1 bench\ngate 48 21\n", array( 'avery', '４５２１', '941', '3/14', '48', '8 2' ) ),
			'half a name or half an address beside the half the coder knows' => array( "Alex Wall 12 x 24\nWall, Alex - 3 bench 12 x 24\nwhite Example\nExample 1450\nUnit 4, 1450 Example Avenue\n", array( 'Wall', 'white', '1450', 'Unit' ) ),
		) );
		$this->assertKept( array( 'see [private 3] and ⟦e:abc⟧ about it' => '⟦e:abc⟧' ), 'a cover or a code written in the note itself' );
	}

	public function test_words_on_the_lists_that_are_names(): void {
		$this->assertNothingPrivateLeaves( array(
			'with a capital'                       => array( "Customer: Avery Diamond\nMrs. Best approved\nSpoke to Jan\nMr. Cash called\nThe Wall job is Friday\nlives on Center Street\n", array( 'Avery', 'Diamond', 'Best', 'Jan', 'Cash', 'Wall', 'Center' ) ),
			'a name on the books in lower case'    => array( "riley wall called\n482 Diamond Cove\n", array( 'riley', 'wall', '482', 'Diamond', 'Cove' ) ),
			'digits run together with a letter'    => array( "1450B bench\n1001A\n10001x 2\n5550177c\n", array( '1450', '1001', '5550177' ) ),
			'a capital inside a word'              => array( "tenant-Avery wants white\nal-Hamid 12 x 24\nd'Angelo 2 bench\nmcAvery: 3 bench 12 x 24\n", array( 'Avery', 'Hamid', 'Angelo' ) ),
			'streets in lower case'                => array( "482 point drive\n482 high point dr\nP.O. Box 482\n77 post row, 3 bench 12 x 24\n", array( '482', '77' ) ),
			'capitals on a size line'              => array( "LEE - 3 BENCH 12 X 24\nWILL BROWN - 2 BENCH 12 X 24\n", array( 'LEE', 'WILL', 'BROWN' ) ),
			'a colour surname with a size on its line' => array( "Remake for Brown - 12 x 24 x 2\nCut list for White: 2 bench 12 x 24\nWill Brown: 3 bench 12 x 24\nBrown wants white\n", array( 'Brown', 'White', 'Will' ) ),
		) );
	}

	public function test_addresses_circumstances_and_ways_in_made_of_listed_words(): void {
		$this->seed( self::PLAIN );
		$this->assertNothingPrivateLeaves( array(
			'an address in listed words'    => array( "house is 452 long point\n452 high point\nat 45 point\nhouse at 45 Bay\n45 South Bay\n#45 bay\nAlex Example - 12 Point\n1450 Example Avenue, unit 4\nstop by 1450\nPost Circle before noon\n", array( '452', '45', 'Point', 'unit 4', 'point' ) ),
			'where a person is, how to get in, who they are' => array( "customer away until the 5th\ncustomer will be away next week\nno one home during the day\ncustomer not home until friday\nside gate is open\nback door open, go in\ngarage door will be open\ncustomer is single\ntenant is moving out on the 5th\nAlex Example is 82\n", array( 'away', 'home', 'open', 'single', 'moving', '82' ) ),
			'an entry code with no code word' => array( "gate 12 then 34\nside gate 48 then 21\ngate 48/21\ndoor is 482\nentry is 482\ngate 48-21 x 1\n", array( 'then', '48', '482' ) ),
			'an entry code said in two halves' => array( "garage 48 then 21\nthe garage is 48 then 21\nto get in 48 then 21\ngate 4821 then 21\ngate code 4821, garage 55 then 67\nkeypad 4821 then 9\nshed 12 then 34\n", array( '48', '21', '4821', '55', '67', '34', 'then' ) ),
			'a circumstance, an age, a floor, a unit beside a covered name' => array( "Alex Example, single, 82\n1450 Example Avenue 2nd floor\n1450 Example Avenue - 4\n", array( 'single', '82', 'floor', '4' ) ),
			'digits joined by a comma, a long decimal, a number spelled in words' => array( "Side 2,4821\n2,4821# lead: black\n12.4821 gate\nbench 12 x 24.555017710001\nsix one nine five five five zero one seven seven\n", array( '4821', '5550177', 'five five' ) ),
		) );
	}

	public function test_a_name_that_is_a_listed_word_and_on_nobodys_books(): void {
		$this->seed( self::PLAIN );
		$this->assertNothingPrivateLeaves( array(
			'a short day or a month'       => array( "Sun just wants white\ntenant (Sun) is ok with Friday\nInstaller: Jun\nMarch is the owner\nThu already approved 2 more\nRemake: Sun\nSun is 82\nSun\nSun: 2 bench 12 x 24\nSun side gate\n", array( 'Sun', 'Jun', 'March', 'Thu' ) ),
			'an ordinary word, where no ordinary word stands' => array( "An just wants white\nDo changed to white\nLen moved the install to Friday\nSkip already approved\nAn the owner, Do our installer\nMy never showed\nAn cell 555-555-0177\nAn White 12 x 24\n", array( 'An', 'Do', 'Len', 'Skip', 'My' ) ),
			'a thing, beside what only a person is or does' => array( "Guard is the owner\ntenant (Guard) is ok with Friday\nGuard just wants white\nGuard already approved\nInstaller: Guard\nRemake: Guard\nJob Guard\nGuard is 82\nGuard will not be there\nGuard has a concern\nRemake for Guard\nLead: Guard\nthe Guard house\n", array( 'Guard' ) ),
			'a first name and a surname that are both things' => array( "Clay White: 2 bench\nInstaller: Clay White\nClay White the tenant\nClay White is 82\nClay Brown 12 x 24\nWill-Brown 12 x 24\nBrown is 82\nBrown 3 pm\nBrown - 2nd visit\nBrown measurements\nLittle house wants white\nWhite, Clay: 2 bench\n", array( 'Clay', 'White', 'Brown', 'Will', 'Little' ) ),
			'a pronoun that is a name'     => array( "the He job\nRemake for He - 2 bench 12 x 24\nper She, all white\nHe (owner) approved\nInstaller: He\n", array( 'He', 'She' ) ),
			'in a line of capitals'        => array( "TENANT (AN) IS OK WITH FRIDAY\nINSTALLER: SKIP\nGUARD ALREADY APPROVED\nAN WHITE 12 X 24\nREMAKE: GUARD\nSALESPERSON BROWN\n", array( 'AN', 'SKIP', 'GUARD', 'BROWN' ) ),
			'a person field in a shape of its own' => array( "Customer 2: Brown\nOwner 2 - White\nTenant (unit 2): Long\nCustomer (new): Green\nCustomer #2: Gray - 2 bench 12 x 24\nSalesperson: Brown\nsalesperson Brown\nsales rep Brown\n", array( 'Brown', 'White', 'Long', 'Green', 'Gray' ) ),
			'before a part of the property, or a word about the job' => array( "Brown side gate\nthe Brown side gate\nWall back yard\nthe White fence\nWill back yard\nGuard side gate\nthe Guard remeasure\nthe Guard install is Friday\n", array( 'Brown', 'Wall', 'White', 'Will', 'Guard' ) ),
			'a colour somebody is waited on, stood next to, or found in the back unit' => array( "waiting on Brown for color\nGet with Brown on color\nnext to Brown\nBrown in back unit\nBrown on the corner\nwaiting on Brown for the walls\n", array( 'Brown' ) ),
			'a word that tells somebody what to do, before what only a person is or did' => array( "Skip = customer\nSkip (installer)\nSkip our installer\nSkip from the office\nSkip ok with Friday\nDo took the old panels\nMy not sure about color\nSkip at 3\nSkip really wants white\n", array( 'Skip', 'Do', 'My' ) ),
			'a possessive'                 => array( "Brown's bench is 12 x 24\nWill's bench is 12 x 24\nMay's bookcases are white\nBrown’s dog is in the yard, keep gate closed\n", array( 'Brown', 'Will', 'May' ) ),
			'what a person does, a role after the name, initials' => array( "Brown ordered 2 more bench bookcases\nBrown cancelled\nBrown rescheduled to Friday\nBrown not home, left panels at side gate\nBrown away until the 5th\nWhite ok with black\nWill ok with Friday\nBrown - owner, tenant is home\nBrown (tenant)\nCustomer = Brown\nCustomer. Brown\nOwner = Wall\nCustomer:\nBrown\nW. H. Brown\nA. Wall\nsee Brown about 2 bench bookcases\n", array( 'Brown', 'White', 'Will', 'Wall' ) ),
			'a second name, a first name or a title beside a covered detail' => array( "Alex Example and Brown 12 x 24\nBrown - call 555-555-0177\nJun Example wants white\nThu Example 12 x 24\nAn Example\nMiss Example\n", array( 'Brown', 'Jun', 'Thu', 'An', 'Miss' ) ),
			'a made-up field name in front of a value' => array( "Guard job: Avery\nGuard wants: 2 more at 1450 Example Avenue\nPost Row: Avery\nLong Point: 1450 Example Avenue\nThu Do: Avery\n", array( 'Guard', 'Post', 'Point', 'Thu', 'Do', 'Avery' ) ),
			'a thing beside a person\'s verb' => array( "Guard White wants 2 more\nGuard Panel is fine with black\nLittle Brown 12 x 24\n", array( 'Guard', 'Brown' ) ),
		), true );
		$this->assertStringNotContainsString( 'LITTLE', $this->cover( "LITTLE 12 X 24\n" ), 'a name-word that is an ordinary word, in a line of capitals' );
	}

	public function test_this_notes_own_customer(): void {
		$this->seed( self::PLAIN );
		$this->assertNothingPrivateLeaves( array(
			'learned from a field that also holds a phone or a unit' => array( "Customer: Pat Guard 555-555-0177\nGuard is the owner\nBilling name: Thi An\nAn just wants white\nCustomer: Wei Sun (unit 2)\nSun just wants white\nGuard\nGuard 2 bench 12 x 24\n2 bench 12 x 24 - Guard\n", array( 'Guard', 'An', 'Sun' ) ),
			'with CR LF or CR line ends'                             => array( "Customer: Sam Brown\r\nBrown\r\nsee Brown about the gate\r\nCustomer: Sam Brown\rBrown\r", array( 'Brown' ) ),
		), true );
		$this->assertSame( "Customer:\n[private 1]\n[private 2]\n", $this->cover( "Customer:\nSam Brown\nBrown\n" ), 'the name under a bare "Customer:" is this note\'s customer' );
		$s = $this->wire( "Customer: Kim White\nMrs. White approved\nSpoke to White\nDo them all in white\n3. Bench panel - White [12\" x 24\"] × 2\n" );
		$this->assertSame( 2, substr_count( $s, 'hite' ), 'named for a colour and on no list of names: the name is hidden, the colour is read' );
		$this->assertStringContainsString( 'all in white', $s );
		$this->assertStringContainsString( '- White [12" x 24"]', $s );
		$this->seed( self::PLAIN + self::THINGS );
		$t = "Customer: Morgan Brown\nBrown\nsee Brown about the gate\npaint the Bench Brown, 12 x 24\nColor: Brown\n3. Bench panel - Brown [12\" x 24\"] × 2\n";
		$c = $this->cover( $t );
		$this->assertSame( "Customer: [private 1]\n[private 2]\n[private 3]\npaint the Bench Brown, 12 x 24\nColor: Brown\n3. Bench panel - Brown [12\" x 24\"] × 2\n", $c );
		$this->assertTrue( $this->put_back( $c, $t ) );
	}

	/** A line that names a customer the site knows is still read: the name is covered, the rest of the line leaves. */
	public function test_a_known_name_is_covered_and_the_line_is_read(): void {
		$t = "Spoke to Alex, wants one more bench and the Wall bookcases white.\nAlex Example - 3 bench 12 x 24\nPer Alex add 2 bench 12 x 24\nMr. Example approved 2 more bench 12 x 24\nAlex: 2 white, 3 black\n3 bench 12 x 24 for Example\nthe Example house: 3 bench 12 x 24\n";
		$s = $this->wire( $t );
		$this->assertSame( array(), self::leaks( $s, array( 'Alex', 'Example' ) ) );
		foreach ( array( ', wants one more bench and the Wall bookcases white.', '] - 3 bench 12 x 24', '] add 2 bench 12 x 24', '] approved 2 more bench 12 x 24', ']: 2 white, 3 black', '3 bench 12 x 24 for [', '] house: 3 bench 12 x 24' ) as $rest ) {
			$this->assertStringContainsString( $rest, $s );
		}
		$this->assertSame( '', self::off_list( $s ) );
		$this->assertSame( "Call [private 1] [private 2] re 2 bench\n", $this->cover( "Call Alex (555) 555-0177 re 2 bench\n" ), 'a phone the coder knows is covered, and the rest of its line is read' );
	}

	/** Each of these is held by one rule alone: in most of them the coder or the guard would also stop the detail, and the cover must not lean on them. */
	public function test_each_rule_holds_a_line_by_itself(): void {
		$all   = self::PLAIN + self::THINGS;
		$cases = array(
			array( $all, "Alex Long 12 x 24\n", 'Long', 'a name-word with a capital right after a covered name' ),
			array( $all, "wall@post 2 bench 12 x 24\n", '@', 'a mail address made of listed words' ),
			array( $all, "bench 12 x 24 $45 each\n", '$', 'a price' ),
			array( $all, "bench 12 x 24 €45 each\n", '€', 'a price in another currency' ),
			array( $all, "office 555.5000 x 12\n", '555', 'seven digits with a dot beside a size sign, on a line that says office' ),
			array( $all, "it is 555.5000\n", '555', 'seven digits with a dot and no size sign' ),
			array( $all, "see 48-21\n", '48', 'a range that is no time and no count' ),
			array( $all, "WILL NEED 2 MORE\n", 'WILL', 'a name-word in a line of capitals' ),
			array( $all, "2 bench 12 x 24 - Reason\n", 'Reason', 'an ordinary word with a capital at the end of a row' ),
			array( self::PLAIN, "An needs 2 more\n", 'An', 'an ordinary word as the subject of what a person does' ),
			array( self::PLAIN, "An - 2 bench 12 x 24\n", 'An', 'an ordinary word as a heading' ),
			array( self::PLAIN, "Will Brown 12 x 24\n", 'Brown', 'two name-words in a row' ),
			array( self::PLAIN, "Guard, OR\n", 'Guard', 'a region after a name' ),
			array( self::PLAIN, "Brown - remake\n", 'Brown', 'a name-word before a word about the job' ),
			array( self::PLAIN, "Guard - call 555-555-0177\n", 'Guard', 'a thing on a line with a covered phone' ),
			array( self::PLAIN + array( 931 => 'Casey Still' ), "Still need 2 more\n", 'Still', 'a customer whose surname is an ordinary word' ),
			array( self::PLAIN + array( 911 => 'Wei Sun', 912 => 'Al March' ), "Customer: Sun\nthe Sun job\nRemake for Sun\nper Sun, all white\nSun wants 2 more bench\nMarch wants white\nThu wants white\n", 'Sun', 'a customer named for a day' ),
		);
		$bad = array();
		foreach ( $cases as $c ) {
			$this->seed( $c[0] );
			$o = $this->cover( $c[1] );
			if ( false !== strpos( $o, $c[2] ) ) {
				$bad[ $c[3] ] = $o;
			}
		}
		$this->assertSame( array(), $bad );
		$this->assertSame( "Address:\n[private 1]\n", $this->cover( "Address:\nsouth bay 45\n" ), 'the line under a bare "Address:" is its value, whatever it is made of' );
	}

	/** A place the business works in, made of listed words, is still a place; and so is its own region's code. */
	public function test_the_business_region(): void {
		$GLOBALS['zdz_test_options']['zdz_private_places']   = array( 'North Corner', 'Long Point Square' );
		$GLOBALS['zdz_test_options']['zdz_ask_place_names']  = array( 'section' );
		$GLOBALS['zdz_test_options']['zdz_street_end_words'] = array( 'Gap' );
		$GLOBALS['zdz_test_options']['zprep_reader_words']['ordinary'][] = 'nyx';
		ZDZ_Private::flush_lists();
		ZPREP_Reader_Words::flush();
		$this->seed( self::PLAIN );
		$this->assertKept( array( 'north corner 2 bench 12 x 24', '2 bench 12 x 24 long point  square', 'section 2 bench 12 x 24', '12 long gap', 'Long Gap before noon' ) );
		$this->assertRead( array( 'north side, back corner: 2 bench 12 x 24' ) );
		$this->cover( "north corner 2 bench 12 x 24\n" );
		$this->assertSame( array( 'place', '' ), $this->last->held()[0]['why'] );
		$this->cover( "section 2 bench 12 x 24\n" );
		$this->assertSame( array( 'town', 'section' ), $this->last->held()[0]['why'] );
	}

	/** Lines a pattern would choke on: fail closed, quickly, and without a warning. */
	public function test_text_that_breaks_a_pattern_is_held_back(): void {
		$this->seed( self::PLAIN );
		$warn = array();
		set_error_handler( static function ( $no, $str ) use ( &$warn ) { $warn[] = $str; return true; } );
		$cases = array(
			array( substr( str_repeat( '1.', 9000 ), 0, -1 ) . " then 5550177 and 10001\n", array( '5550177', '10001' ) ),
			array( substr( str_repeat( "a'", 9000 ), 0, -1 ) . " Avery Newton lives in Springfield\n", array( 'Avery', 'Springfield' ) ),
			array( 'customer' . str_repeat( ' ', 1411 ) . "x. Customer: Brown 12 x 24\n", array( 'Brown' ) ),
			array( str_repeat( 'bench 12 x 24 ', 15000 ) . "Avery 5550177\n", array( 'Avery', '5550177' ) ),
			array( "Newton'x4\n4x'Marlowe\n14L'Heureux bench\n2nd'Newton\n12in’Springfield\n", array( 'Newton', 'Marlowe', 'Heureux', 'Springfield' ) ),
		);
		foreach ( $cases as $c ) {
			$t0 = microtime( true );
			$o  = $this->cover( $c[0] );
			$this->assertNotSame( '', trim( $o ) );
			$this->assertSame( array(), self::leaks( $this->sent( $o ), $c[1] ) );
			$this->assertLessThan( 4.0, microtime( true ) - $t0 );
		}
		restore_error_handler();
		$this->assertSame( array(), $warn );
		$big = str_repeat( "2 bench 12 x 24\n", 8000 ) . "Avery Newton 555-555-0177 lives in Springfield\n3 headboard 12 x 12\n";
		$this->assertGreaterThan( ZPREP_Reader_Cover::NOTE_MAX, strlen( $big ) );
		$o = $this->cover( $big );
		$this->assertStringNotContainsString( '3 headboard', $o, 'a note past the limit is read only that far' );
		$this->assertStringNotContainsString( 'Avery', $o );
		$this->assertStringContainsString( 'was not read: it is too long', $this->shown() );
	}

	/** A line the coder itself stops on is held whole, shown with its digits masked, and costs the other lines nothing. */
	public function test_one_line_that_stops_the_coder(): void {
		$real                       = $this->coder;
		ZPREP_Reader_Codes::$source = static function () use ( $real ) {
			return new class( $real ) {
				private $real;
				public function __construct( $real ) { $this->real = $real; }
				public function encode( $t, ...$more ) {
					if ( false !== strpos( (string) $t, 'STOPS' ) ) {
						throw new RuntimeException( 'x' );
					}
					return $this->real->encode( $t, ...$more );
				}
				public function __call( $name, $args ) { return $this->real->$name( ...$args ); }
			};
		};
		$c = $this->cover( "2 panel 12 x 24\nSTOPS gate code 4821, bench 12 x 24\n3 panel 9 x 9\n" );
		$this->assertSame( "2 panel 12 x 24\n[private 1]\n3 panel 9 x 9\n", $c );
		$this->assertSame( array( array( 'line' => 'STOPS gate code •••, bench 12 x 24', 'why' => array( 'broke', '' ) ) ), $this->last->held() );
		$this->assertStringNotContainsString( '4821', $this->last->uncover( $c ) );
	}

	/** A line longer than any measurement is held unread; the office sees how it begins. */
	public function test_a_very_long_line_is_shown_by_its_start(): void {
		$c = $this->cover( str_repeat( 'panel 12 x 24 ', 400 ) . "\n" );
		$this->assertSame( "[private 1]\n", $c );
		$h = $this->last->held()[0];
		$this->assertSame( array( 'long', '' ), $h['why'] );
		$this->assertLessThan( 410, strlen( $h['line'] ) );
	}

	/** A coder that breaks while the note is covered: nothing is sent as written. */
	public function test_a_broken_coder_sends_nothing(): void {
		$broken = new class() {
			public function encode( $t, $i = null, $k = false, $s = null, array $o = array() ) { return $t; }
			public function open( $c ) { return null; }
			public function decode( $t, $s ) { return $t; }
			public function index() { throw new RuntimeException( 'the list of names broke' ); }
		};
		$cover = new ZPREP_Reader_Cover( $broken );
		$this->assertSame( '', $cover->cover( self::NOTE ) );
		$this->assertTrue( $cover->failed() );
		$this->assertSame( array(), $cover->held() );
	}

	/* ── what is read ───────────────────────────────────────────────────── */

	public function test_what_a_cutter_writes_is_read_as_written(): void {
		$lines = array( 'Notes:', 'benches white, headboards black', 'Attn:', 'all bookcases black', 'Headboard - White', 'All White', 'Change to Brown', 'Panel is Brown', 'Headboard Brown', 'Bookcase: Headboard, Color: Brown',
			'Shelf Rail 20 LF', 'N corner 2 headboards 12x24', 'Back bedroom 2 bookcases', 'Rear kitchen 2 headboards 12x24', '2 Rod white', 'Brown headboard bookcases', 'White headboard 12 x 24',
			'Wall is 6 not 4', 'Headboard W: 12 H: 24 Qty: 2', 'HEADBOARD PANEL 12 X 24', 'Panel shelf 30 x 60', 'headboards to Brown', 'Brown for the walls', 'White on the headboards', 'all in White', 'Skip 2 headboard 12 x 24', 'Kitchen table', 'Kitchen shelf 24 x 36',
			'White for shelves, Brown for drawers', 'Also changed to white', 'Customer changed to white', 'row 3 is 90, row 4 is 75', 'Headboard 100.0625" x 20.5"', 'West corner: 3 headboard 12 x 24', 'Width: 100.0625', 'Row 3  W 100.0625  H 20.25',
			'do NOT cut the headboards, Add 2 more corner-shelf 10 x 30', 'install Friday the 30th, 8-12, row 2 first', '12 x 12 square x 4', '24 x 24 circle', 'South row: 120.0625 x 28', '3 white square 12 x 12',
			'Drop the bench bookcase.', 'Delete item 4. Omit the headboards. Swap row 2 to black. Reduce to 3.', 'West headboard is 20 x 30', 'Main bedroom - 3 headboard 12 x 24', "2 Examplebrand bookcases 12 x 12", 'Headboard Panel 4 x 4',
			'row 3 is 90 or so, row 4 is 75', 'Record 2 more for the back side', 'Do not cut the headboards', '6 headboard bookcases', '4 @ 14-1/2', 'sides 1-4 all white', '12. Headboard lid [20" x 20"] × 1', '2-12x24, 1-18x24', 'Bathroom 20 x 10 (4)',
			'All bookcases black except headboards white', 'waiting on BTN for color', 'riverside bookcase, 2 bench 12 x 24', 'ht 24 wd 12', 'trim 1/2 off width', 'Color: White', 'Size: 12 x 24', 'Qty: 2', 'Color: Teal', 'Teal headboard 12 x 24', 'Panels to cut: 2 headboard (10x10), 4 bench (20x5)' );
		$this->seed( self::PLAIN );
		$this->assertRead( $lines );
		// a size said in two halves, a shape at a line end
		$this->assertSame( "2 Small Square\n40 x 20\n", $this->cover( "2 Small Square\n40 x 20\n" ) );
		$this->assertRead( array( '2 Small Square - 24 wide', 'shelves at 24 oc' ) );
		$this->assertSame( "shelves at 24 o.c.\n", $this->cover( "shelves at 24 o.c.\n" ) );

		// with customers whose surnames are things on the books, each of them is still read, or the office is told
		$this->seed( self::PLAIN + self::THINGS );
		$bad = array();
		foreach ( $lines as $l ) {
			$c = $this->cover( $l . "\n" );
			$p = ZPREP_Reader_Guard::parts( $this->coder, $c, true );
			$s = '';
			foreach ( $p['parts'] as $x ) {
				$s .= ZPREP_Reader_Codes::code( $this->coder, $x['text'], $x['company'] ? array( 'company' => true ) : array() );
			}
			$s = (string) preg_replace( '/(?<![\d.])(\d{3}\.\d{4})0(?!\d)/', '$1', $s );   // a size with four places is sent with one more zero
			if ( mb_strtolower( trim( $s ) ) !== mb_strtolower( $l ) && ! $this->last->held() && 0 === $p['hidden'] + $p['words'] ) {
				$bad[] = $l . ' => ' . self::flat( $s );
			}
		}
		$this->assertSame( array(), $bad );
	}

	public function test_a_sentence_after_a_field_is_read_and_a_value_is_not(): void {
		$c = $this->cover( "Customer: wants 2 more under shelf bookcases\nAttn: 2 white, 3 black\nJob site: two story, bench 12 x 24 x 2\nPhone: 555.1875 x 30\nCity: Springfield\nmeet in Springfield Friday\n" );
		$this->assertStringContainsString( 'Customer: wants 2 more under shelf bookcases', $c );
		$this->assertStringContainsString( 'Attn: 2 white, 3 black', $c );
		$this->assertStringContainsString( 'Job site: two story, bench 12 x 24 x 2', $c );
		$this->assertStringNotContainsString( '555', $c );
		$this->assertStringNotContainsString( 'Springfield', $c );
	}

	/** Characters that only look like a hyphen or a space. */
	public function test_look_alike_characters_are_read_as_the_plain_ones(): void {
		$this->seed( self::PLAIN );
		$line = '7. Re-shelf old cabinets - Standard headboard, small × 1';
		$bad  = array();
		foreach ( array( "\u{2011}", "\u{2010}", "\u{2012}", "\u{2212}" ) as $h ) {
			if ( $line . "\n" !== $this->cover( str_replace( 'Re-shelf', 'Re' . $h . 'shelf', $line ) . "\n" ) ) {
				$bad[] = bin2hex( $h );
			}
		}
		foreach ( array( "\u{00AD}", "\u{200B}", "\u{2060}" ) as $z ) {
			if ( $line . "\n" !== $this->cover( str_replace( 'headboard', 'head' . $z . 'board', $line ) . "\n" ) ) {
				$bad[] = bin2hex( $z );
			}
		}
		foreach ( array( "\u{00A0}", "\u{2009}", "\u{202F}" ) as $sp ) {
			if ( $line . "\n" !== $this->cover( str_replace( 'Standard headboard', 'Standard' . $sp . 'headboard', $line ) . "\n" ) ) {
				$bad[] = bin2hex( $sp );
			}
		}
		$this->assertSame( array(), $bad );
		$s = $this->wire( "Call Alex at 212\u{2011}555\u{2011}0177 re 2 bench\nAv\u{00AD}ery 2 bench 12 x 24\n1450\u{00A0}Example Avenue\n" );
		$this->assertSame( array(), self::leaks( $s, array( '555', '0177', 'Avery', 'Av', '1450', 'Example' ) ), 'and the same characters inside a phone, a name or a street hide nothing' );
	}

	/* ── words of a sentence that are part of a name on the books ───────── */

	public function test_an_ordinary_word_is_not_held_for_a_company_on_the_books(): void {
		$why = 'Why: Customer asked for shelf repair, so these are basic prices based on the damage (two boards bent)';
		$this->seed( self::PLAIN, array( 'Sample Property Group', 'Re/Sample Realty' ) );
		$this->assertRead( array( '1. Shelf Installation - Bookcase shelves for each bedroom of the property × 1', '7. Re-shelf old cabinets - Standard headboard, small × 1' ) );
		$this->assertKept( array( 'Property Avery 2 bench 12 x 24' => 'Property', 'Re Realty wants white' => 'Re ', 're/sample realty called' => 'realty' ) );

		$this->seed( self::PLAIN, array( 'Sample Customer Service', 'Example Repair Co', 'Based Example Builders', 'Damage Example Control', 'Why Not Example Co', 'Client Example Care', 'Homeowner Example Help', 'Owner Example Builder', 'Tenant Example Aid', 'Installer Example Pros' ) );
		$this->assertRead( array( $why, 'Why: Client wants the damaged shelves repaired, basic black', 'Why: Homeowner asked for a repair based on the damage', 'Why: Tenant asked about the damage to the headboard', 'Why: Installer found the damage', 'Why: Customers want basic black bookcases',
			'Why: Owners want white', 'customer wants basic repairs, based on the damage', 'Why: Customer just wants white' ) );
		$this->assertKept( array( 'Repair Co wants 2 bench 12 x 24' => 'Repair', 'Damage Control said 2 more bench 12 x 24' => 'Damage', 'see Why about 2 bench 12 x 24' => 'Why', 'Customer Avery wants white' => 'Avery', 'Owner Example wants white' => 'Example', 'Why: Avery wants white' => 'Avery', 'Repair wants white' => 'Repair' ) );
		foreach ( array( 'Why not paint the bench bookcases white', '2 bench 12 x 24. Why: white to match' ) as $l ) {
			$this->cover( $l . "\n" );
			$this->assertSame( array( 'books', 'Why' ), $this->last->held()[0]['why'], 'a label only where it opens a line' );
		}

		// a surname keeps its rule wherever it stands: "basic" is one
		foreach ( array( array( array( 970 => 'Alex Basic' ), array() ), array( array(), array( 'Sample Basic Supply' ) ) ) as $books ) {
			$this->seed( self::PLAIN + $books[0], $books[1] );
			foreach ( array( "Customer: Alex basic\nbasic, 2 bench 12 x 24", "Attn: Alex Basic\nper Alex, all basic", "1. Customer: Alex Basic\nbasic wants white", 'basic wants white' ) as $l ) {
				$this->assertStringNotContainsStringIgnoringCase( 'basic', $this->cover( $l . "\n" ) );
			}
			$this->cover( $why . "\n" );
			$this->assertSame( array( 'books', 'basic' ), $this->last->held()[0]['why'] );
		}
	}

	/** A role that does not act keeps every rule a name gets. */
	public function test_a_role_with_a_name_after_it_is_still_a_field(): void {
		$this->seed( self::PLAIN + array( 803 => 'Al Brown', 807 => 'Bo Early' ), array( 'Sample Customer Service', 'Client Example Care', 'Homeowner Example Help', 'Owner Example Builder', 'Installer Example Pros' ) );
		$bad = array();
		foreach ( array(
			'Customer: brown' => 'brown', 'Client - early' => 'early', 'Owner = brown' => 'brown', '• Customer: brown' => 'brown', 'Customer name: brown' => 'brown', 'Customer 2: early' => 'early', 'Installer: early' => 'early', 'Homeowner: brown' => 'brown',
			'1. Customer: brown' => 'brown', '– Customer: early' => 'early', '(Customer: white)' => 'white', 'Customer, brown' => 'brown', '2 bench 12 x 24. Customer: brown' => 'brown', '2) Owner: bench' => 'bench', '· Customer: brown' => 'brown', '→ Customer: brown' => 'brown',
			'Customer #: brown' => 'brown', 'Customer | brown' => 'brown', 'Customer (brown)' => 'brown', 'Customer is brown' => 'brown', 'Why: Customer: brown' => 'brown', 'Customer & Owner: brown' => 'brown',
		) as $l => $w ) {
			$o = $this->cover( $l . "\n" );
			if ( false !== stripos( $o, $w ) ) {
				$bad[ $l ] = $o;
			}
		}
		$this->assertSame( array(), $bad );
		$this->assertRead( array( 'Customer wants white', 'Owner wants the damaged shelves repaired', 'customer wants basic black' ) );
		$this->cover( "Customer: Pat Owner Example\nOwner wants white\n" );
		$this->assertSame( array( 'customer', 'Owner' ), $this->last->held()[0]['why'], 'a role that is part of this note\'s own customer\'s name is held' );
		$o = $this->cover( "Customer: Avery Repair\nrepair wants white\nCustomer: basic\n" );
		$this->assertSame( array( 'customer', 'repair' ), $this->last->held()[0]['why'] );
		$this->assertStringNotContainsString( 'repair wants', $o );
	}

	/** Money, and what a person asked, on a line with a number. */
	public function test_money_beside_a_number_holds_the_line(): void {
		$this->seed( self::PLAIN + self::THINGS );
		$this->assertKept( array( 'the price is 45 each', 'price 450 for 2 bench', 'quoted 450', 'the price was about 450', 'prices: bench 45, headboard 30', 'cost is about 45 each', 'price per panel 45', '45 each is the price', 'prices are 45 for benches', 'the price, 45 each', 'price (45)', 'price is approx 45',
			'quote: bench 45 headboard 30', 'quoted them about 45 a bench', 'priced at 45 each', 'customer asked Brown 2 bench 12 x 24', 'asked Post 2 bench 12 x 24', 'customer asked for 2 more bench 12 x 24', 'Customer asked Brown about the benches' ) );
		$this->assertSame( "Asked [private 1] about 2 more bench 12 x 24\n", $this->cover( "Asked Alex about 2 more bench 12 x 24\n" ) );
		$this->cover( "the price was about 450\n" );
		$this->assertSame( array( 'private_number', 'price' ), $this->last->held()[0]['why'] );
		$this->cover( "• Line 4 (Headboard panel): price 15.00 → 18.00\n" );
		$this->assertSame( array(), $this->last->held(), 'a price change is held back and not shown' );
	}

	/* ── what the office is told ────────────────────────────────────────── */

	/** A row in the apps' own layout keeps its size and its count, though Prep knows none of its words. */
	public function test_a_rows_words_are_covered_and_its_numbers_read(): void {
		$rows = array(
			'2. Under-seat gizmo - Sheet, cut to length [14" x 36"] × 5' => '2. [private 1] [14" x 36"] × 5',
			'  12) Optional gizmo [9.5" x 40"]'                        => '  12) [private 1] [9.5" x 40"]',
			'• Front gizmo — [30 x 20] × 1'                            => '• [private 1] [30 x 20] × 1',
			'3. Gizmo - blue [12" x 24"] × 2'                        => '3. [private 1] - blue [12" x 24"] × 2',
			'4. Gizmo, cut to length, half circle [48" x 24"] × 3'        => '4. [private 1], half circle [48" x 24"] × 3',
			"5. Avery's room, 2nd gizmo [12 x 24] × 2"                 => '5. [private 1] [12 x 24] × 2',
			'6. Alex Example, panel [12 x 24] × 2'                     => '6. [private 1] [12 x 24] × 2',
			'7. Avery-White [12 x 24] × 2'                             => '7. [private 1] [12 x 24] × 2',
			'8. Avery, Blue [12 x 24] × 2'                           => '8. [private 1] [12 x 24] × 2',
			'9. Avery - call (555) 555-0177 [12 x 24] × 2'             => '9. [private 1] [12 x 24] × 2',
		);
		foreach ( $rows as $row => $sent ) {
			$c = $this->cover( $row . "\n" );
			$this->assertSame( $sent . "\n", $c );
			$this->assertTrue( $this->put_back( $c, $row . "\n" ), $row );
			$this->assertCount( 1, $this->last->held(), 'and the office is told to read it' );
			$this->assertSame( trim( $row ), $this->shown() );
			$this->assertSame( array( '', '' ), array( $this->breach( $c ), self::off_list( $this->sent( $c ) ) ), $row );
		}
		// a capital beside a cover could be the other half of a name: the colour is sent as a colour
		$this->assertSame( "3. [private 1] — blue [12\" x 24\"] × 2\n", $this->cover( "3. Gizmo — Blue [12\" x 24\"] × 2\n" ) );
		$this->assertSame( '3. Gizmo — Blue [12" x 24"] × 2', $this->shown() );
		// a colour that is also a customer's name goes with the words
		$this->assertSame( "3. [private 1] [12 x 24] × 2\n", $this->cover( "3. Gizmo - Brown [12 x 24] × 2\n" ), 'Morgan Brown is on the books' );
		// an entry code among the words: its digits are neither sent nor shown
		$c = $this->cover( "4. Gizmo, gate code 4821 [12 x 24] × 1\n" );
		$this->assertSame( "4. [private 1] [12 x 24] × 1\n", $c );
		$this->assertStringNotContainsString( '4821', $this->shown() . $this->last->uncover( $c ) );
	}

	/** Anything but that layout, exactly, and the line is held whole. */
	public function test_a_row_with_more_on_it_is_held_whole(): void {
		$this->assertKept( array(
			'3. Gizmo [12 x 24] × 2, gate code 4821', '3. Gizmo [12 x 24] × 2 for Avery', '3. Gizmo [12 x 24] × 2, bench [9 x 9] × 3', '3. Gizmo × 2, bench [9 x 9] × 3', '3. Gizmo 12x24 or [9 x 9] × 3',
			'3. Gizmo [555.0177 x 22] × 2', '3. Gizmo [1450 x 22] × 2', '3. Gizmo [12 x 24] × 4821', '1450. Gizmo [12 x 24] × 2', 'Gizmo [12 x 24] × 2', '3. Gizmo × 2', '3. Gizmo 12 x 24 × 2',
		) );
	}

	const ITEMS = array( 'Dust Cover No. 2' => array( 'Form 882-E', 'drop cloth' ), 'Key Rack (box of 12)' => array(), 'Bench Post' => array(), 'Wall Step' => array(), 'Wall Step - Extra Large' => array(), 'Side Gate' => array() );

	/** Where the apps write an item's name, the catalog's own name leaves whole, whatever words and numbers are in it. */
	public function test_an_items_own_name_at_the_head_of_a_row(): void {
		foreach ( array( self::PLAIN, self::PLAIN + self::THINGS ) as $books ) {
			$this->seed( $books );
			$this->catalog( self::ITEMS );
			$this->assertRead( array(
				'4. Dust Cover No. 2 [10" x 10"] × 4', '4. dust cover no. 2 - white [10" x 10"] × 4', '12) Form 882-E × 2', '  3. Drop Cloths — side 2, black [12.5 x 24] × 1',
				'5. Key Rack (box of 12) - side 1 [10" x 10"] × 3', '6. Bench Post - 2 panels [12" x 24"] × 2', '7. Wall Step - Extra Large [12" x 24"] × 2', '8. Wall Step - extra panel × 2', '9. Dust  Cover No. 2. [10" x 10"] × 4',
				'10. Side Gate - 2 panels, black [30" x 60"] × 1',
			) );
			$this->assertSame( array(), $this->last->held() );
		}
	}

	/** A piece the business typed on its own list, and that is nobody's name, may open an item's name before an ordinary word. */
	public function test_a_typed_piece_in_an_items_name(): void {
		$this->seed( self::PLAIN );
		$this->assertRead( array( '4. Bookcase cover [10" x 10"] × 4', '4. Headboard and cover - white [10" x 10"] × 4', '5. Bookcase cover × 2' ) );
		foreach ( array(
			'4. Bench cover [10" x 10"] × 4'                   => 'also a surname',
			'4. Bookcase wants cover [10" x 10"] × 4'             => 'what only a person does',
			'4. Bookcase Avery [10" x 10"] × 4'                   => 'a word nobody has told Prep about',
			'4. Panel - front and Bookcase cover [10" x 10"] × 4' => 'not in the name of the item',
		) as $row => $why ) {
			$this->assertSame( "4. [private 1] [10\" x 10\"] × 4\n", $this->cover( $row . "\n" ), $why );
		}
		$this->assertKept( array( 'Bookcase cover is late' => 'Bookcase', 'see Bookcase about the cover' => 'Bookcase' ), 'a sentence is not a row' );
		$this->assertSame( "Customer: [private 1]\n4. [private 2] [10\" x 10\"] × 4\n", $this->cover( "Customer: Pat Bookcase\n4. Bookcase cover [10\" x 10\"] × 4\n" ), 'this note\'s own customer is called so' );
	}

	/** ... and what stands beside the name is held to the rule as ever. */
	public function test_the_rest_of_an_items_row_is_judged(): void {
		$this->seed( self::PLAIN );
		$this->catalog( self::ITEMS );
		foreach ( array(
			'4. Dust Cover No. 2 - for Avery [10" x 10"] × 4'       => '4. [private 1] [10" x 10"] × 4',
			'4. Dust Cover No. 2 - gate code 4821 [10" x 10"] × 4'  => '4. [private 1] [10" x 10"] × 4',
			'4. Dust Cover No. 2 - 482 Diamond [10" x 10"] × 4'     => '4. [private 1] [10" x 10"] × 4',
			'4. Side Gate - 12 [30" x 60"] × 1'                     => '4. [private 1] [30" x 60"] × 1',
			'4. Dust Cover No. 3 [10" x 10"] × 4'                   => '4. [private 1] [10" x 10"] × 4',
			'4. Avery Dust Cover No. 2 [10" x 10"] × 4'             => '4. [private 1] [10" x 10"] × 4',
			'4. Avery - Dust Cover No. 2 [10" x 10"] × 4'           => '4. [private 1] [10" x 10"] × 4',
			'4. Form 882-E - Avery × 4'                             => '[private 1]',
			'4. Form 882-E [10" x 10"] × 4 for Avery'               => '[private 1]',
			'Form 882-E × 4'                                        => '[private 1]',
		) as $row => $sent ) {
			$this->assertSame( $sent . "\n", $this->cover( $row . "\n" ) );
			$this->assertCount( 1, $this->last->held(), 'and the office is shown the row' );
			$this->assertStringNotContainsString( '4821', $this->shown() );
		}
	}

	/** In a sentence somebody typed an item's name may be a person's: there each word is judged. Nor is it let off where this note's customer is called so. */
	public function test_an_items_name_in_a_sentence_is_words(): void {
		$this->seed( self::PLAIN );
		$this->catalog( self::ITEMS );
		$this->assertKept( array( 'Spoke to Bench Post about 2 panels' => 'Bench', 'see Bench Post' => 'Bench', 'Bench Post called' => 'Bench', 'Bench Post: call Friday' => 'Bench', 'Form 882-E for the wall', 'Bench Post - owner' => 'Bench' ) );
		$c = $this->cover( "Customer: Pat Cover\n3. Dust Cover No. 2 [12\" x 24\"] × 2\n4. Form 882-E [12\" x 24\"] × 2\n" );
		$this->assertSame( "Customer: [private 1]\n3. [private 2] [12\" x 24\"] × 2\n4. Form 882-E [12\" x 24\"] × 2\n", $c );
	}

	/** The changes the Estimates app saves name the item too. */
	public function test_a_saved_change_to_an_item_of_the_catalog(): void {
		$this->seed( self::PLAIN );
		$this->catalog( self::ITEMS );
		$this->assertRead( array(
			'Line 3 (Form 882-E): quantity 5 to 6', '• Line 3 (Dust Cover No. 2): quantity 5 → 6', 'Added: Key Rack (box of 12) (quantity 1)', 'Removed: Dust Cover No. 2 (quantity 2)',
			'Line 4 removed: Dust Cover No. 2', '- Line 5 added: Form 882-E', 'Dust Cover No. 2: quantity changed from 5 to 6',
		) );
		$this->assertSame( "On invoice #[private 1]: Line 3 (Form 882-E): quantity 5 to 6\n", $this->cover( "On invoice #1042: Line 3 (Form 882-E): quantity 5 to 6\n" ) );
		$this->assertKept( array(
			'Line 3 (Avery): quantity 5 to 6' => 'Avery', 'Line 3 (Form 882-E): call Avery' => 'Avery', 'Line 3 (Form 882-E): 4821 to 6' => '4821', 'Added: Avery (quantity 1)' => 'Avery', 'Added: Form 882-E, Avery (quantity 1)' => 'Avery',
			'Line 5 added: Avery Form 882-E' => 'Avery', 'Avery: quantity changed from 5 to 6' => 'Avery', 'Dust Cover No. 2: quantity changed from 5 to 6 for Avery' => 'Avery', 'On invoice #1042: Line 3 (Avery): quantity 5 to 6' => 'Avery',
		) );
	}

	/** On a site that has told Prep nothing, a job's block still gives every size and count, and no word of anybody. */
	public function test_a_block_is_read_before_the_business_has_named_anything(): void {
		$GLOBALS['zdz_test_options'] = array();
		$this->seed( array() );
		ZPREP_Reader_Words::flush();
		$c = $this->cover( "=== ZDZ Measurements - FULL MEASUREMENTS ===\nCustomer: Avery Unlisted\nAddress: 1450 Example Avenue, Springfield, NY 10001\nPhone: (555) 555-0177\nEstimate #: 1001\n\n"
			. "-- LINE ITEMS (with measurements) --\n1. Gizmo mounting × 1\n2. Corner-shelf gizmo - Cut to length [14\" x 36\"] × 5\n3. Sprocket plate - black [12\" x 24\"] × 2\n4. Round panel [18\" x 18\"] × 1\n" );
		$this->assertMatchesRegularExpression( '/^2\. \[private \d+\] \[14" x 36"\] × 5$/m', $c );
		$this->assertMatchesRegularExpression( '/^3\. \[private \d+\] - black \[12" x 24"\] × 2$/m', $c );
		$this->assertStringContainsString( "\n4. Round panel [18\" x 18\"] × 1\n", $c );
		$this->assertSame( array(), self::leaks( $this->sent( $c ), array( 'Avery', 'Unlisted', '1450', 'Example', 'Springfield', '10001', '555', '1001', 'izmo', 'procket' ) ) );
		$this->assertStringContainsString( 'Gizmo mounting × 1', $this->shown(), 'a row with no size is held whole, and said' );
	}

	/** A line Prep cannot clear is not sent, and is shown word for word when it could change a row. */
	public function test_a_held_line_that_may_change_a_row_is_shown(): void {
		$bad = array();
		foreach ( array( 'Post needs black instead of white.', 'benchh bookcases wite (typo) 12x24 qty 3', 'Avery Wall - 3 bench bookcases 12 x 24', 'Brown, 1450 Example Avenue, 12 x 24 bench', 'Est 941 bench bookcases', 'Avery said add 2 bench 12 x 24', 'Will need 2 more', '2 more for Headboard', 'gizmo bookcases 12 by 12', '3 gizmos',
			'door 36 80', 'access 24 18', 'color TBD per architect', 'custom gizmo, see photo' ) as $l ) {
			$c = $this->cover( "Headboard 12 x 24\n" . $l . "\n" );
			if ( 0 !== strpos( $c, "Headboard 12 x 24\n[private 1]" ) || $l !== $this->shown() ) {
				$bad[] = array( $l, $c, $this->shown() );
			}
		}
		$this->assertSame( array(), $bad );
		// a count the coder takes for a street is covered, and said
		$this->assertStringContainsString( '[private 1]', $this->cover( "2 Second Row\n" ) );
		$this->assertStringContainsString( '2 Second Row', $this->shown() );
		// a held line with nothing on it that is a row says nothing
		$this->cover( "Avery likes the house\n" );
		$this->assertSame( array(), $this->last->held() );
	}

	/** An entry code on a held line is never shown and never put back, as digits. */
	public function test_an_entry_code_is_never_shown_or_put_back(): void {
		$c = $this->cover( "code 1422 bench 12 x 24\nNotes: gate code 4821, add 2 bench\nGate code 4821 Avery add 2\ngate 4821 then 21\ngate code 4821, garage 55 then 67\n" );
		$s = $this->shown();
		$this->assertSame( array(), self::leaks( $c, array( '1422', '4821' ) ) );
		$this->assertDoesNotMatchRegularExpression( '/1422|4821|(?<!\d)(?:21|55|67)(?!\d)/', $s );
		$this->assertStringContainsString( '[gate code sealed] bench 12 x 24', $s );
		$this->assertStringContainsString( '[gate code sealed] Avery add 2', $s );
		$this->assertStringContainsString( '••', $s );
		$back = $this->last->uncover( $c );
		$this->assertDoesNotMatchRegularExpression( '/1422|4821/', $back );
		$c = $this->cover( "gate code 1422 by the 12 x 24 bench\n" );
		$this->assertStringContainsString( '[private 1] by the 12 x 24 bench', $c, 'beside a size: the code is covered, the size is read' );
		$this->assertSame( 1, $this->last->numbers(), 'and the hidden number is counted' );
		$this->assertSame( '[gate code sealed]', $this->last->uncover( '[private 1]' ) );
	}

	/** The reason given is the one that held the line, in the order the line is judged, and names only what the shown line holds. */
	public function test_the_reason_a_line_was_held(): void {
		$GLOBALS['zdz_test_options']['zdz_private_places']  = array( 'North Corner' );
		$GLOBALS['zdz_test_options']['zdz_ask_place_names'] = array( 'springfield' );
		ZDZ_Private::flush_lists();
		ZPREP_Reader_Words::flush();
		$this->seed( self::PLAIN, array( 'Sample Property Group', 'Re/Sample Realty' ) );
		$bad = array();
		foreach ( array(
			array( '2 bench 12 x 24 call before cutting', 'private', 'call' ),
			array( 'the price is 45 each', 'amount', 'price' ),
			array( '2 bench 12 x 24, ring 555 0177 first', 'phone', '' ),
			array( '2 bench 12 x 24 avery@example.com', 'web', '' ),
			array( '2 bench 12 x 24 at $450', 'money', '' ),
			array( '2 bench 12 x 24 in North Corner', 'place', '' ),
			array( '2 bench 12 x 24 Springfield', 'town', 'Springfield' ),
			array( '2 bench 12 x 24 gate is open', 'where', '' ),
			array( "Re-shelf Avery's 2 cabinets 12 x 24", 'unknown', "Avery's" ),
			array( 'Property Avery 2 bench 12 x 24', 'books', 'Property' ),
			array( 'Customer 2: Avery 2 bench 12 x 24', 'unknown', 'Avery' ),
			array( '2nd floor benchh 12 x 24', 'unknown', 'benchh' ),
			array( 'Spoke to Alex, wants 2 more benchh 12 x 24', 'unknown', 'benchh' ),   // it would go with the name covered, but for the typo
			array( 'Note: add 2 benchh 12 x 24', 'unknown', 'benchh' ),
			array( 'entry code qx9k 2 bench 12 x 24', 'glued', 'qx9k' ),
			array( '2 bench 12 x 24 then 21', 'halves', '' ),
			array( 'two one four six panels 12 x 24', 'spelled', '' ),
			array( '2 bench 12 x 24 near 12 high point', 'street', '' ),
			array( '2 bench 12 x 24 near 12 High Point', 'part', '' ),   // the coder covers the street; the rest is read, and the office is told
			array( '2 bench 12 x 24 Brown called', 'capital', 'Brown' ),
			array( '3 Bench White 1450', 'number', '' ),
			array( 'AN WHITE 12 X 24', 'article', 'AN' ),
			array( '2 bench 12 x 24 - Reason', 'capital', 'Reason' ),
			array( str_repeat( 'bench 12 x 24 ', 160 ), 'long', '' ),
		) as $c ) {
			$this->cover( $c[0] . "\n" );
			$h = $this->last->held();
			if ( 1 !== count( $h ) || array( $c[1], $c[2] ) !== $h[0]['why'] ) {
				$bad[] = array( substr( $c[0], 0, 50 ), $h ? $h[0]['why'] : null );
			}
		}
		$this->assertSame( array(), $bad );
		$this->cover( "Customer: Early Example\nEarly 2 bench 12 x 24 benchh\n" );
		$this->assertSame( array( 'customer', 'Early' ), $this->last->held()[0]['why'], 'a word of this note\'s own customer field is said to be that' );
		// a reason never puts back what the seal keeps
		foreach ( array( "Gated - four five six seven star 2 bench 12 x 24\n", "gate code is five five pound 2 bench 12 x 24\n", "GC 4 8 2 1 star, 2 bench 12 x 24\n" ) as $t ) {
			$this->cover( $t );
			foreach ( $this->last->held() as $h ) {
				$r = ZPREP_Reader_Cover::reason_text( $h['why'] );
				$this->assertDoesNotMatchRegularExpression( '/star|pound|four|five|seven|\d/iu', $r );
				if ( '' !== $h['why'][1] ) {
					$this->assertStringContainsString( $h['why'][1], $h['line'] );
				}
			}
		}
		$best = new ReflectionMethod( 'ZPREP_Reader_Cover', 'best_reason' );
		$best->setAccessible( true );
		$this->assertSame( array( 'sealed', '' ), $best->invoke( null, array( array( 'glued', 'qx42' ) ), 'gate [gate code sealed] 2 bench 12 x 24' ) );
		$this->assertSame( array( 'glued', 'qx9k' ), $best->invoke( null, array( array( 'glued', '9k' ), array( 'glued', 'qx9k' ) ), 'entry code qx9k 2 bench 12 x 24' ) );
		$this->assertSame( array( 'else', '' ), $best->invoke( null, array( array( 'glued', 'qx42' ) ), 'nothing of it here' ) );
		$this->assertSame( array( 'phone', '' ), $best->invoke( null, array( null, array( 'phone', '' ) ), 'anything' ) );
	}

	/** Every reason has its own plain sentence, short, with no long dash and the word it names in quotes. */
	public function test_every_reason_has_words(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/includes/class-zprep-reader-line.php' );
		preg_match_all( "/(?:->no|->stop)\(\s*(?:[^'()]*\? )?'([a-z_]+)'(?:\s*:\s*'([a-z_]+)')?/", $src, $m );
		$codes = array_unique( array_filter( array_merge( $m[1], $m[2], array( 'part', 'field', 'broke', 'rest', 'sealed' ) ) ) );
		$this->assertGreaterThanOrEqual( 24, count( $codes ) );
		$else = ZPREP_Reader_Cover::reason_text( array( 'else', '' ) );
		$seen = array();
		foreach ( $codes as $code ) {
			$r = ZPREP_Reader_Cover::reason_text( array( $code, 'Exampleword' ) );
			$this->assertNotSame( $else, $r, $code . ' has no sentence of its own' );
			$this->assertDoesNotMatchRegularExpression( '/[—–]|\bAI\b/u', $r );
			$this->assertLessThan( 140, strlen( $r ) );
			$seen[] = $r;
		}
		$this->assertSame( count( $codes ), count( array_unique( $seen ) ) );
	}

	/** Only this read's covers are put back, whatever the letter case, and as JSON. */
	public function test_covers_are_put_back_for_this_read_only(): void {
		$this->cover( "Notes: Avery \"Al\" Newton\n" );
		$this->assertSame( 'Avery \"Al\" Newton', $this->last->uncover( '[Private 1]' ) );
		$this->assertSame( '[private 9]', $this->last->uncover( '[private 9]' ) );
		$this->cover( "Headboard 12 x 24\n" );
		$this->assertSame( '[private 1]', $this->last->uncover( '[private 1]' ) );
	}

	/* ── shuffled notes ─────────────────────────────────────────────────── */

	const BITS = array( 'Alex Example', 'Robin Bench', 'Example', 'Alex', 'Mr. Example', "Example's", 'Riley Wall', 'the Wall job', 'Post', 'Bench', 'Wall', 'bench', 'WALL', 'White', 'black', 'white', '1450 Example Avenue', '12 Post Circle', '77 Post Row', '1450 Post Rd', '8 High Point', '19912 Small Square',
		'(555) 555-0177', '555-555-0177', '555.0177', 'alex@example.com', 'wall@example.com', 'Gate code 4821', 'gate code:', '4821', 'Lockbox 5521', 'Garage: 2580', '2 Small Square', '3 Top Row', '2 Small Circle', 'Large Circle', 'Top Row', '12 x 24', '10 x 30 x 12', '[40" x 20"]', '100.0625 x 30', '× 2', 'x 4',
		'bookcase', 'bookcases', 'panel', 'install Friday', 'job', 'Springfield', 'Springfield, NY 10001', 'Address:', 'Customer:', 'Phone:', 'for', 'at', 'called', 'Spoke to', 'per', 'wants', 'corner-shelf', 'headboard', '3.', '—' );
	const SEPS = array( ' ', ' ', ' ', ', ', "\n", "\n", ' - ', '. ', ': ', "\r\n", '  ', "\t" );

	private static function shuffled(): string {
		$t = '';
		for ( $k = mt_rand( 2, 14 ); $k > 0; $k-- ) {
			$t .= self::BITS[ mt_rand( 0, count( self::BITS ) - 1 ) ] . self::SEPS[ mt_rand( 0, count( self::SEPS ) - 1 ) ];
		}
		return $t;
	}

	public function test_shuffled_notes(): void {
		$private = array( 'Alex', 'Example', 'Riley', 'Robin', 'Post Row', 'Post Rd', 'Post Circle', 'High Point', '1450', '19912', '0177', '@', '4821', '5521', '2580', 'Springfield', '10001' );
		mt_srand( 20261121 );
		$bad = array();
		for ( $n = 0; $n < 110 && count( $bad ) < 3; $n++ ) {
			$t = ( 0 === $n % 2 ? "Customer: Alex Example\nAddress: 1450 Example Avenue, Springfield, NY 10001\n" : '' ) . self::shuffled();
			$c = $this->cover( $t );
			$s = $this->sent( $c );
			$f = array_filter( array( implode( ',', self::leaks( $s, $private ) ), $this->breach( $c ), $this->put_back( $c, $t ) ? '' : 'not put back', self::off_list( $s ) ) );
			if ( $f ) {
				$bad[] = array( $f, $t, self::flat( $s ) );
			}
		}
		$this->assertSame( array(), $bad );
	}

	public function test_shuffled_lines_of_listed_words_and_names(): void {
		$words = array_merge( explode( ' ', 'bench wall post headboard shelf white black brown the for to with and wants needs called spoke add remove more side back front house job install customer will may best long main' ),
			array( 'Alex', 'Example', 'Avery', 'Newton', 'Brown', 'Wall', 'White', 'Will', 'Best', 'Mr.', 'Mrs.', 'Springfield', '1450', '10001', '12 x 24', '10 x 30', '2', '3', '100.0625 x 30', '555-0177', '555.5000', '48', '21', 'x', ',', '-', ':', '.', "\n", "\n" ) );
		mt_srand( 20261122 );
		$bad = array();
		for ( $n = 0; $n < 220 && count( $bad ) < 3; $n++ ) {
			$t = '';
			for ( $k = mt_rand( 2, 12 ); $k > 0; $k-- ) {
				$w  = $words[ mt_rand( 0, count( $words ) - 1 ) ];
				$t .= ( 0 === mt_rand( 0, 5 ) ? ucfirst( $w ) : $w ) . ( "\n" === $w ? '' : ' ' );
			}
			$c = $this->cover( $t . "\n" );
			$s = $this->sent( $c );
			$f = array_filter( array( implode( ',', self::leaks( $s, array( 'Alex', 'Example', 'Avery', 'Newton', 'Springfield', '1450', '10001', '0177' ) ) ), $this->breach( $c ), self::off_list( $s ) ) );
			if ( $f ) {
				$bad[] = array( $f, $t, self::flat( $s ) );
			}
		}
		$this->assertSame( array(), $bad );
	}

	/** Rows in the apps' layout with anything at all for words: the size and the count always leave, and nothing that is anybody's. */
	public function test_shuffled_rows(): void {
		$words = array_merge( explode( ' ', 'gizmo bench wall panel white blue circle half brown cut to length for the side back round' ),
			array( 'Gizmo', 'Alex', 'Example', 'Avery', 'Newton', 'Brown', 'White', 'Mr.', 'Springfield', '1450', '10001', '4821', '555-0177', '(555) 555-0177', 'gate code 4821', 'alex@example.com', '-', '—', ',', "Avery's", '2nd', '$45' ) );
		$sizes = array( '[12" x 24"]' => '12" x 24"', '[10 x 12.5]' => '10 x 12.5', '[100.0625" x 30"]' => '100.0625" x 30"', '[250.0625" x 30"]' => '250.06250" x 30"' );
		mt_srand( 20261124 );
		$bad = array();
		for ( $n = 0; $n < 160 && count( $bad ) < 3; $n++ ) {
			$t = '';
			for ( $k = mt_rand( 1, 7 ); $k > 0; $k-- ) {
				$t .= $words[ mt_rand( 0, count( $words ) - 1 ) ] . ' ';
			}
			$size = array_rand( $sizes );
			$row  = ( 1 + $n % 40 ) . '. ' . $t . $size . ' × ' . ( 1 + $n % 9 ) . "\n";
			$c    = $this->cover( $row );
			$s    = $this->sent( $c );
			$f    = array_filter( array(
				implode( ',', self::leaks( $s, array( 'Alex', 'Example', 'Avery', 'Newton', 'Springfield', '1450', '10001', '0177', '4821', '@', '$' ) ) ),
				$this->breach( $c ),
				self::off_list( $s ),
				false === strpos( str_replace( '[', '', $s ), $sizes[ $size ] . '] × ' . ( 1 + $n % 9 ) ) ? 'the size did not leave' : '',
			) );
			if ( $f ) {
				$bad[] = array( $f, $row, self::flat( $s ) );
			}
		}
		$this->assertSame( array(), $bad );
	}
}
