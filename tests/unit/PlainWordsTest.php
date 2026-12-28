<?php
/**
 * What an outside Ai service may be told (ZDZ_Plain_Words): words that are known to be harmless, and nothing else.
 *
 *   - an invoice's line loses everybody in it, known here or not: customers, tenants, neighbors, the people who work here, a name
 *     with a slip in it, one that is an everyday word, one that is a thing; and streets, phones, mail, sums, numbers, and codes;
 *   - what was bought, how many, and how large stays, in the words of any trade;
 *   - a search keeps a product nobody told us of and loses a person; with only a person in it nothing is asked;
 *   - a town is told only when the business works there; a customer's record says what kind of name and address it has;
 *   - without a list of names nothing goes.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/people-on-the-books.php';

final class PlainWordsTest extends TestCase {

	const OWN = array( 'first_name' => 'Sam', 'last_name' => 'White' );

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array(
			'zdz_outside_ai_words' => array( 'words' => array( 'Zephyrline' ), 'towns' => array( 'Springfield', 'Northtown' ), 'makes' => array( 'Alma' ) ),
		);
		unset( $GLOBALS['zdz_test_filters'] );
		zdz_test_people( array( 'Casey Thornberry', 'Robin Glass', 'Rose Hill', 'Morgan Long' ), array( 'Alex Example' ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
		zdz_test_people_forget();
	}

	/* ── an invoice's words ─────────────────────────────────────── */

	/** @return array[] what it is about => [ line => what goes ]; true: all of it */
	public static function lines(): array {
		$p = '[private]';
		return array(
			'nobody here has heard of them'       => array( array(
				'Rewire lamp for Pellworth'                      => "Rewire lamp for $p",
				'lattice for fenwillow'                          => "lattice for $p",
				'Thornbery - rewire 2 lamps'                     => "$p - rewire 2 lamps",
				'Mow lawn, tenant Osric lets us in'              => "Mow lawn, tenant $p lets us in",
				'Prune hedge between house and neighbor Tamsin'  => "Prune hedge between house and neighbor $p",
				'4 cakes, pick up by Osric Fenwillow'            => "4 cakes, pick up by $p",
				'Brakes and rotors, talk to Maite'               => "Brakes and rotors, talk to $p",
				'Will prepared by Marlowe'                       => "$p prepared by $p",
				'Piano tuning for Tamsin Pellworth'              => "Piano tuning for $p",
				'Müller - 2 lamps'                               => "$p - 2 lamps",
			) ),
			'an everyday word that is a name'     => array( array(
				'2 lamps long'           => "2 lamps $p",
				'Shelf 96 inch long'     => true,
				'Oak shelf for Long'     => "Oak shelf for $p",
				'Price - 2 lamps'        => "$p - 2 lamps",
				'Bill to Hope'           => "$p to $p",
				'Lamp shade for Joy'     => "Lamp shade for $p",
				'Will will be home'      => "$p be home",
				'Love seat, leather'     => true,
				'King size bed'          => true,
				'for thistle, 2 lamps'   => "for $p, 2 lamps",
				'deliver mulch to patio' => true,
				'Miles - 4 lamps'        => "$p - 4 lamps",
				'Delivery, 20 miles'     => true,
			) ),
			'a thing that is a name'              => array( array(
				'White lamp shade'             => true,
				'White - 4 lamps'              => "$p - 4 lamps",
				'2 lamps for Mr. White'        => "2 lamps for Mr. $p",
				'the Wood residence'           => "the $p residence",
				'Wood shelf'                   => true,
				'Glass table top'              => true,
				'Repair by Mr. Glass'          => "Repair by Mr. $p",
				'Glass job'                    => "$p job",
				'Gates residence'              => "$p residence",
				'Garden gates (x2)'            => true,
				'Kit will be home'             => "$p be home",
				'Repair kit (x2)'              => true,
				'Cam installed 9/29'           => "$p installed 9/29",
				'Small lamp'                   => true,
				'the Small residence'          => "the $p residence",
				'Rose Hill lamp repair'        => "$p lamp repair",
				'Lattice, tenant: Glass'       => "Lattice, tenant: $p",
				'Moss Construction, 2 lamps'   => "$p Construction, 2 lamps",
			) ),
			'on their own invoice'                => array( array(
				'White\'s patio lamp'  => "$p's patio lamp",
				'White front door'     => true,
				'White: 2 lamps'       => "$p: 2 lamps",
				'Sam\'s lamp'          => "$p's lamp",
				'2 white lamps'        => true,
			) ),
			'where it is'                         => array( array(
				'Table lamp (x2), Address - 1450 Oak St' => "Table lamp (x2), Address - $p",
				'Address - 47 Grand'                     => "Address - $p",
				'42 white oak dr'                        => $p,
				'7 Larkspur Lane'                        => $p,
				'Deliver to 12 Main Street, Apt 4'       => "Deliver to $p",
				'Lot 14, unit 7'                         => "Lot $p, unit $p",
				'3 doors one way'                        => true,
				'2 lamps down the hall'                  => true,
				'install 4 lamps in Springfield'         => true,
				'install 4 lamps in Pellworth'           => "install 4 lamps in $p",
			) ),
			'how to reach them'                   => array( array(
				'Lattice 24 x 36, tenant: Thornberry 555-555-0142' => "Lattice 24 x 36, tenant: $p",
				'Call 555.555.0142 or 5555550142'                  => "Call $p",
				'(555) 555-0142 is her cell'                       => "$p is her cell",
				'Send to casey@example.com'                        => "Send to $p",
				'See https://example.com/x/abc'                    => "See $p",
			) ),
			'sums and numbers'                    => array( array(
				'2 lamps @ 185 ea'                 => "2 lamps @ $p ea",
				'185 each'                         => "$p each",
				'Deposit 450, balance due 1,250'   => "Deposit $p, balance due $p",
				'Total $1,250.00'                  => "Total $p",
				'Paid 950 by check 1042'           => "Paid $p by check $p",
				'serial 88213'                     => "serial $p",
				'1,200 sq ft of lattice'           => true,
				'12 lamps'                         => true,
			) ),
			'codes'                               => array( array(
				'Gate code 4821, use AB44 at the gate' => "[gate code sealed], use $p at the gate",
				'Lock box on hose bib AB58'            => "Lock box on hose bib $p",
				'lockbox AB12'                         => "lockbox $p",
				'password: mustard'                    => "password: $p",
				'combo HOME'                           => "combo $p",
				'Wifi login sunflower'                 => "Wifi login $p",
				'Password reset'                       => true,
				'Combo door'                           => true,
				'key under the mat'                    => true,
			) ),
			'measurements may go'                 => array( array(
				'White rugs 24x36 (x2)'        => true,
				'Tabletop 1/2 in glass'        => true,
				'Series 400 lamp'              => true,
				'2 1/2 yards of mulch'         => true,
				'Rug 5\'x8\''                  => true,
				'Shelf 23-1/2" x 35"'          => true,
				'M8 bolts, 20 pcs'             => true,
				'Turn 180 degrees'             => true,
			) ),
			'a slip of the finger, and a name a letter away from a word' => array( array(
				'tabble lamp repair' => true,
				'Bakker shelf'       => "$p shelf",
				'Maite chair'        => "$p chair",
				'Joost door'         => "$p door",
				'Mads lamp'          => "$p lamp",
				'Kuipers planter'    => "$p planter",
				'Staines lamp'       => "$p lamp",
			) ),
			'makes and models'                    => array( array(
				'Zephyrline XL200 lamp' => true,
				'Alma called'           => "$p called",
			) ),
			'the people who work here'            => array( array(
				'per JR 2 lamps'          => "per $p 2 lamps",
				'per SF'                  => true,
				'Installed by AE'         => "Installed by $p",
				'Alex measured 3 shelves' => "$p measured 3 shelves",
				'tech: Osric'             => "tech: $p",
				'Invoice for J. Fenwillow' => "Invoice for $p",
			) ),
			'the work of any trade'               => array( array(
				'Bread, 2 loaves; cherry pie, 9 inch'       => true,
				'Brake pads, front; oil change'             => true,
				'Rake leaves, prune 3 apple trees'          => true,
				'Dog grooming, nail trim'                   => true,
				'Flower arrangement, 12 stems'              => true,
				'Water heater, 40 gallon, installed'        => true,
				'Hem 2 pairs of pants, replace 4 buttons'   => true,
				'Business cards (x250), matte'              => true,
				'Lawn chair, green, 20 x 24'                => true,
			) ),
			'other languages'                     => array( array(
				'Dos sillas para la cocina' => true,
				'Lampe für Küche'           => "$p für $p",
			) ),
		);
	}

	/** @dataProvider lines */
	public function test_what_goes_of_a_line( array $lines ): void {
		foreach ( $lines as $line => $goes ) {
			$this->assertSame( true === $goes ? $line : $goes, ZDZ_Plain_Words::clean( $line, self::OWN ), $line );
		}
	}

	public function test_no_name_of_any_country_goes(): void {
		$names = 'Firat Lars Bjorn Henrik Jens Anders Mikkel Lotte Mette Birgit Torsten Dieter Klaus Uwe Horst Silke Anke Pieter Kees Joris Femke Willem Maarten Piotr Krzysztof Zbigniew Agnieszka Jiri Zdenek Goran Vesna Milica Sergei Dmitri Igor Svetlana Giuseppe Matteo Chiara Jacques Thierry Odile Mireille Jorge Pilar Consuelo Joao Thiago Fatima Mustafa Mehmet Aylin Hasan Tariq Layla Rajesh Sanjay Lakshmi Hiroshi Takashi Nguyen Hoang Kwame Chidi Ngozi Lerato Tesfaye Braylen Jaxon Paisley Mulder Kuipers Schneider Zimmermann Lehmann Hansen Haugen Lindberg Virtanen Wojcik Svoboda Horvat Petrov Greco Moreau Lefebvre Sanchez Oliveira Patel Banerjee Diallo Papadopoulos Yilmaz Haddad Cohen';
		foreach ( explode( ' ', $names ) as $n ) {
			foreach ( array( "2 lamps for $n", "$n lamp", "$n - 2 lamps", strtolower( $n ) . ' lamp', 'LAMP, ' . strtoupper( $n ) ) as $line ) {
				$this->assertFalse( stripos( ZDZ_Plain_Words::clean( $line ), $n ), $line );
			}
		}
	}

	/** A letter that cannot be written from a to z is lost when words are compared; what is left is not the word then. */
	public function test_a_name_that_lost_a_letter_is_no_everyday_word(): void {
		foreach ( array( 'Lamp for Thị', 'Lamp for Mỹ', 'Lamp for Bé', 'Lamp for Ọlá', 'Lamp for Đan' ) as $line ) {
			$this->assertSame( 'Lamp for [private]', ZDZ_Plain_Words::clean( $line ), $line );
		}
		foreach ( array( 'Lamp, crème paint', 'Lamp for the hall' ) as $line ) {
			$this->assertSame( $line, ZDZ_Plain_Words::clean( $line ), $line );
		}
	}

	public function test_after_a_title_stands_a_name(): void {
		foreach ( array( 'Sgt. Pepper', 'Pastor Rose', 'Aunt May', 'Uncle Bill', 'Frau Stone', 'Senora Rivers' ) as $who ) {
			$this->assertStringNotContainsString( substr( $who, strpos( $who, ' ' ) + 1 ), ZDZ_Plain_Words::clean( "Lamp for $who" ), $who );
		}
	}

	public function test_a_line_of_capitals_or_of_none_says_no_more(): void {
		$this->assertSame( '2 LAMPS FOR [private]', ZDZ_Plain_Words::clean( '2 LAMPS FOR WHITE' ) );
		$this->assertSame( '2 lamps for [private]', ZDZ_Plain_Words::clean( '2 lamps for white' ) );
		$this->assertSame( 'WHITE LAMP SHADE', ZDZ_Plain_Words::clean( 'WHITE LAMP SHADE' ) );
		$this->assertSame( '2 lamps, call [private]', ZDZ_Plain_Words::clean( '2 lamps, call casey thornberry' ) );
	}

	public function test_odd_text_never_goes_unread(): void {
		$this->assertSame( '', ZDZ_Plain_Words::clean( null ) );
		$this->assertSame( '', ZDZ_Plain_Words::clean( array( 'Osric' ) ) );
		$this->assertStringNotContainsString( 'Thornberry', ZDZ_Plain_Words::clean( "Lamp \xC3 for Thornberry" ), 'a letter cut in half' );
		$this->assertStringNotContainsString( 'Thornberry', ZDZ_Plain_Words::clean( "Lamp for Thorn\u{200B}berry and Th\u{00AD}ornberry" ), 'signs nobody sees' );
		$this->assertStringNotContainsString( 'Osric', ZDZ_Plain_Words::clean( 'Lamp &amp; shade for&nbsp;Osric' ) );
		$this->assertSame( array( 'a' => 'Oak shelf', 7 => '' ), ZDZ_Plain_Words::clean_all( array( 'a' => 'Oak shelf', 7 => ' ' ) ), 'keys kept' );
		$long = str_repeat( 'Lamp shade 24 x 36 for Osric Fenwillow, 2 Oak shelves; ', 400 );
		$t    = microtime( true );
		$this->assertStringNotContainsString( 'Osric', ZDZ_Plain_Words::clean( $long ) );
		$this->assertLessThan( 10, microtime( true ) - $t, 'twenty thousand letters' );
	}

	/* ── a search ───────────────────────────────────────────────── */

	public function test_a_search_loses_people_and_keeps_products(): void {
		foreach ( array(
			'lamps'                         => 'lamps',
			'Zorbex panels'                 => 'Zorbex panels',   // a product nobody told us of
			'zephyrline 80'                 => 'zephyrline 80',
			'Alma table'                    => 'Alma table',      // a make, before a thing
			'oak tables, Fenwillow'         => 'oak tables, Fenwillow', // in no list of names: only the site can tell, and it was not told
			'oak tables, Thornberry'        => 'oak tables, [private]',
			'Casey Thornberry'              => '',
			'Thornberry'                    => '',
			'Alma'                          => '',
			'Mr. Glass'                     => '',
			'Alex Example, Mr. Glass'       => '',
			''                              => '',
		) as $typed => $asked ) {
			$this->assertSame( $asked, ZDZ_Plain_Words::asked( $typed ), $typed );
		}
	}

	public function test_the_words_of_the_search_may_stand_in_the_lines_it_is_read_for(): void {
		$this->assertSame( array( 'Zorbex panel for [private]' ), ZDZ_Plain_Words::clean_all( array( 'Zorbex panel for Osric' ), array(), ZDZ_Plain_Words::asked( 'zorbex panels' ) ) );
		$this->assertSame( '[private] panel for [private]', ZDZ_Plain_Words::clean( 'Zorbex panel for Osric' ) );
		$this->assertTrue( ZDZ_Plain_Words::is_called( 'lamps', array( 'first_name' => 'Casey', 'last_name' => 'Lamp' ) ) );
		$this->assertFalse( ZDZ_Plain_Words::is_called( 'lamps', self::OWN ) );
	}

	/* ── a customer's record ────────────────────────────────────── */

	public function test_a_town_is_told_only_where_the_business_works(): void {
		foreach ( array( 'Springfield' => 'Springfield', 'springfield, IL 62701' => 'Springfield', '62701 Northtown' => 'Northtown', 'Pellworth' => '', 'Casey Thornberry' => '', 'gate code 4821' => '', '' => '' ) as $typed => $town ) {
			$this->assertSame( $town, ZDZ_Plain_Words::town( $typed ), $typed );
		}
	}

	public function test_what_kind_of_name_and_address_somebody_has(): void {
		$kind = static function ( $first, $last, $org = '' ) { return ZDZ_Plain_Words::name_kind( array( 'first_name' => $first, 'last_name' => $last, 'organization' => $org ), array( 'property management' ) ); };
		$this->assertSame( 'a person', $kind( 'Casey', 'Thornberry' ) );
		$this->assertStringContainsString( '"realty"', $kind( '', '', 'Thornberry Realty' ) );
		foreach ( array( array( '', '', 'Thornberry Realty' ), array( 'Osric', 'Fenwillow' ), array( 'Larkspur', 'Dental Group' ), array( 'Pellworth', '' ) ) as $n ) {
			$this->assertDoesNotMatchRegularExpression( '/thornberry|osric|fenwillow|larkspur|pellworth/i', $kind( ...array_pad( $n, 3, '' ) ) );
		}
		$mail = static function ( $a ) { return ZDZ_Plain_Words::domain( array( 'email' => $a, 'last_name' => 'Thornberry' ), array( 'realty' ), array( 'mail.example' ) ); };
		$this->assertSame( 'a common mail service (gmail)', $mail( 'c.s@gmail.com' ), 'one everybody knows: a real service, and a name too short for anybody to have there' );
		$this->assertSame( 'a common mail service', $mail( 'thornberry@mail.example' ), 'one the business lists, whose own name could be somebody\'s' );
		$this->assertStringContainsString( '"dental"', $mail( 'office@thornberry-dental.example' ) );
		foreach ( array( 'casey@thornberry.example', 'office@thornberrydental.example', 'x@thornberry.realty.example' ) as $a ) {
			$this->assertStringNotContainsStringIgnoringCase( 'thornberry', $mail( $a ) );
			$this->assertStringNotContainsString( '@', $mail( $a ) );
		}
	}

	public function test_the_work_leaves_the_lines_about_where_and_who_out(): void {
		$this->assertSame( 'Rewire lamp; Lamp shade (x2)', ZDZ_Plain_Words::work( "Rewire lamp; Address - 47 Grand\nTenant: Osric; Lamp shade (x2)", self::OWN, 160 ) );
		$this->assertSame( 'Rewire', ZDZ_Plain_Words::work( 'Rewire lamp', self::OWN, 8 ), 'cut at a word' );
		$this->assertTrue( ZDZ_Plain_Words::where_or_who( 'Contact: Osric' ) );
		$this->assertFalse( ZDZ_Plain_Words::where_or_who( 'Location: 2 garden lamps' ), 'names a thing' );
	}

	public function test_words_that_a_customer_reads_name_nobody(): void {
		$this->assertTrue( ZDZ_Plain_Words::names_nobody( 'your recent lamp repair', self::OWN ) );
		foreach ( array( 'your recent repair for Osric', 'your recent [private] repair', 'your recent repair at the White residence', 'your recent ⟦c:7⟧ repair', 'your recent repair, Sam' ) as $bad ) {
			$this->assertFalse( ZDZ_Plain_Words::names_nobody( $bad, self::OWN ), $bad );
		}
		$this->assertSame( 'Two garden lamps', ZDZ_Plain_Words::drop_marks( 'Two garden lamps for [private]' ) );
	}

	/* ── a word, or a name? ─────────────────────────────────────── */

	public function test_a_word_nobody_is_called_is_told_from_a_name(): void {
		foreach ( array( 'concrete', 'plumbing', 'drywall' ) as $w ) {
			$this->assertTrue( ZDZ_Plain_Words::only_a_word( $w ), $w );
			$this->assertFalse( ZDZ_Plain_Words::is_a_name( $w ), $w );
		}
		foreach ( array( 'brown', 'stone', 'rush' ) as $w ) {   // both
			$this->assertFalse( ZDZ_Plain_Words::only_a_word( $w ), $w );
			$this->assertTrue( ZDZ_Plain_Words::is_a_name( $w ), $w );
		}
		$this->assertFalse( ZDZ_Plain_Words::only_a_word( 'glass' ), 'a rare name is one too' );
		$this->assertFalse( ZDZ_Plain_Words::is_a_name( 'glass' ) );
		foreach ( array( 'sampleford', 'zephyrline', '' ) as $w ) {
			$this->assertFalse( ZDZ_Plain_Words::only_a_word( $w ), 'in no list: nothing is known of it' );
		}
	}

	/* ── closed when it cannot look ─────────────────────────────── */

	public function test_without_the_list_of_names_nothing_goes(): void {
		zdz_test_people( null );
		$this->assertFalse( ZDZ_Plain_Words::ready() );
		$this->assertSame( '[private]', ZDZ_Plain_Words::clean( '2 garden lamps' ) );
		$this->assertSame( '', ZDZ_Plain_Words::asked( 'lamps' ) );
		$this->assertSame( '', ZDZ_Plain_Words::town( 'Springfield' ) );
		$this->assertFalse( ZDZ_Plain_Words::names_nobody( 'your recent lamp repair' ) );
		$this->assertNull( ZDZ_Plain_Words::last_look( '2 garden lamps' ) );
		zdz_test_people( array() );
		$this->assertTrue( ZDZ_Plain_Words::ready() );
		$this->assertFalse( ZDZ_Plain_Words::knows_people(), 'a list that was never filled: a question about customers waits' );
		$this->assertSame( '2 lamps for [private]', ZDZ_Plain_Words::clean( '2 lamps for Thornberry' ), 'and a name is held all the same' );
	}

	/* ── the last look, in the one place that sends ─────────────── */

	public function test_the_last_look_takes_what_is_known_as_somebodys(): void {
		$n = 0;
		$this->assertSame( 'Which of these customers bought a lamp shade? Answer with their numbers.', ZDZ_Plain_Words::last_look( 'Which of these customers bought a lamp shade? Answer with their numbers.', $n ) );
		$this->assertSame( 0, $n, 'the business\'s own words stay to the letter' );
		$out = ZDZ_Plain_Words::last_look( 'Casey Thornberry, 555-555-0142, casey@example.com, 1450 Oak Street', $n );
		$this->assertDoesNotMatchRegularExpression( '/Casey|Thornberry|0142|@|1450/', $out );
		$this->assertGreaterThan( 2, $n );
	}
}
