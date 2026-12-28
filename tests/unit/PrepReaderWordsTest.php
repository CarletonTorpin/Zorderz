<?php
/**
 * The words a job's notes may be sent with: Core's neutral lists and the business's own.
 *
 *   - Core lists no trade's words, no place, no product and no currency: a business adds its own, and its catalog, its
 *     roll colours and its plain words are read without being typed again;
 *   - a word that says a person, a way to reach one, a way in or money can never be added;
 *   - a business word that is also somebody's name gets the rules of a name, unless the business says it is none;
 *   - the lists agree with each other.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-reader-doubles.php';

final class PrepReaderWordsTest extends ZPrepAi_Case {

	private function words( array $lists ): void {
		$GLOBALS['zdz_test_options']['zprep_reader_words'] = $lists;
		ZPREP_Reader_Words::flush();
	}

	public function test_a_fresh_install_knows_no_trade(): void {
		$GLOBALS['zdz_test_options'] = array();
		ZPREP_Reader_Words::flush();
		foreach ( array( 'bookcase', 'bench', 'gusset', 'pennant', 'lattice', 'teal', 'examplebrand' ) as $w ) {
			$this->assertSame( '', ZPREP_Reader_Words::known( $w ), $w );
		}
		$this->assertSame( 'D', ZPREP_Reader_Words::known( 'Panel' ) );
		$this->assertSame( 'D', ZPREP_Reader_Words::known( 'black' ) );
		$this->assertSame( 'C', ZPREP_Reader_Words::known( 'please' ) );
		$this->assertSame( 'C', ZPREP_Reader_Words::known( 'two-story' ), 'a mix of both is an ordinary word' );
		$this->assertSame( 'D', ZPREP_Reader_Words::known( 'corner-shelf' ) );
		$this->assertSame( '', ZPREP_Reader_Words::known( 'phone' ) );
		$this->assertFalse( ZPREP_Reader_Words::is_town( 'springfield' ) );
		$this->assertFalse( ZPREP_Reader_Words::names_a_place( 'in Springfield' ) );
		$this->assertSame( '', ZPREP_Reader_Words::region_code() );
		// a line of its own words is still read, and one with a trade's word is held back until the business names it
		$this->seed( self::PLAIN );
		$this->assertRead( array( '2. Door panel - white [12" x 24"] × 2', '3 white panels 12 x 24' ) );
		$this->assertKept( array( '2 gizmos 12 x 24' ) );
		$this->cover( "2 gizmos 12 x 24\n" );
		$this->assertSame( array( 'unknown', 'gizmos' ), $this->last->held()[0]['why'] );
		$this->words( array( 'pieces' => array( 'gizmo', 'gizmos' ) ) );
		$this->assertRead( array( '2 gizmos 12 x 24', 'Gizmo - White', 'Gizmos to cut: 2 gizmos (10x10)' ) );
	}

	public function test_the_lists_are_cleaned(): void {
		$got = ZPREP_Reader_Words::clean( array(
			'pieces'   => "Corner Bracket, gizmos\nX\n12mm, phone",
			'colors'   => array( 'Sea Green', 42, null, array( 'x' ) ),
			'brands'   => array( "O’Brand" ),
			'ordinary' => array( str_repeat( 'a', 40 ), 'gate-code', 'ok-ish' ),
			'other'    => array( 'dropped' ),
		) );
		$this->assertSame( array( 'corner', 'bracket', 'gizmos', 'mm' ), $got['pieces'], 'a phrase is its words; a single letter, a number and a held word are left out' );
		$this->assertSame( array( 'sea', 'green' ), $got['colors'] );
		$this->assertSame( array( "o'brand" ), $got['brands'] );
		$this->assertSame( array( 'ok-ish' ), $got['ordinary'], 'nor a held word with a hyphen' );
		$this->assertSame( ZPREP_Reader_Words::KINDS, array_keys( $got ) );
		$this->assertSame( array_fill_keys( ZPREP_Reader_Words::KINDS, array() ), ZPREP_Reader_Words::clean( 'gizmo' ) );
		$this->assertCount( ZPREP_Reader_Words::MAX_WORDS, ZPREP_Reader_Words::clean( array( 'pieces' => array_map( static function ( $n ) { return 'w' . strtr( (string) $n, '0123456789', 'abcdefghij' ); }, range( 1000, 1900 ) ) ) )['pieces'] );
	}

	/** A shop that makes signs has its signs read; nothing else that word could say is let through. */
	public function test_a_held_word_that_is_what_the_shop_makes(): void {
		$lines = array( '2. Glass sign, white [24" x 36"] × 2', '3 name plates 12 x 3', 'House numbers 6 x 4' );
		$this->assertKept( array( $lines[0] => 'sign', $lines[1], $lines[2] ) );
		$this->words( array( 'pieces' => array( 'sign', 'name plate', 'numbers', 'phone', 'key' ), 'ordinary' => array( 'card' ) ) );
		$this->assertSame( array( array( 'sign', 'name', 'plate', 'numbers' ), array() ), array( ZPREP_Reader_Words::stored()['pieces'], ZPREP_Reader_Words::stored()['ordinary'] ) );
		$this->assertRead( $lines );
		$this->assertKept( array( 'sign for Avery', 'Name: Avery' => 'Avery', 'the name is Brown' => 'Brown', 'number 555-0177' => '555', 'card 4111 on file', 'Brown signed the order' => 'Brown', 'text her about the sign' ) );
	}

	/** Letters written in capitals are read wherever they stand; the same letters as a name's are not. */
	public function test_a_short_form_is_read_in_capitals(): void {
		$lines = array( 'Garage XQ bookcase [10" x 8"] x 2', 'upgrade to XQZ 98 on the benches' );
		foreach ( $lines as $l ) {
			$this->assertKept( array( $l ) );
		}
		$this->words( array( 'short_forms' => array( 'XQ', 'xqz', 'XQZABC', 'X-Q', 'PO' ) ) + $this->business()['zprep_reader_words'] );
		$this->assertSame( array( 'xq', 'xqz', 'po' ), ZPREP_Reader_Words::stored()['short_forms'], 'two to five letters, and nothing else' );
		$this->assertRead( $lines );
		$this->assertRead( array( '2 xq bookcases 12 x 24' ), 'in small letters it is an ordinary word' );
		$this->assertKept( array( 'Xq wants white', 'Mr. Xqz 12 x 24', 'Spoke to Xqz' ), 'written as a name it is held as one' );
	}

	/** Whatever a business lists, a word of HELD still holds the line. */
	public function test_a_held_word_cannot_be_added(): void {
		$GLOBALS['zdz_test_filters']['zprep_reader_words'] = static function () { return array( 'pieces' => array( 'phone', 'gate-code', 'lockbox' ), 'ordinary' => array( 'called', 'name' ) ); };
		ZPREP_Reader_Words::flush();
		foreach ( array( 'phone', 'lockbox', 'called', 'name', 'code', 'gate-code' ) as $w ) {
			$this->assertSame( '', ZPREP_Reader_Words::known( $w ), $w );
		}
	}

	/** The catalog, the rolls, and the platform's own word lists are read; Core's meaning of a listed word stands. */
	public function test_the_business_does_not_type_its_catalog_again(): void {
		$GLOBALS['zdz_test_options'] = array(
			'zprep_settings'          => array( 'rolls' => array( array( 'width_in' => 30, 'color' => 'Sea Foam', 'available' => false ) ) ),
			'zdz_ask_trade_words'     => array( 'pennant', 'oilskin cloth' ),
			'zdz_private_plain_words' => array( 'lattice', 'Pennant' ),
		);
		$db              = new ZPrepIo_Sqlite_DB();
		$GLOBALS['wpdb'] = $db;
		$table           = 'wp_' . ZDZ_Item_Engine::ITEMS_TABLE;
		$db->statement( "CREATE TABLE `{$table}` ( id TEXT, type TEXT, subtype TEXT, display_name TEXT, aliases TEXT, negative_aliases TEXT, attributes TEXT, sellable TEXT, consumes TEXT, pricing_scheme_id TEXT, rules TEXT, external_refs TEXT, unit_noun_singular TEXT, unit_noun_plural TEXT, parent_item_id TEXT, match_priority INTEGER, countable INTEGER, active INTEGER, sort_order INTEGER )" );
		$db->insert( $table, array( 'id' => 'corner-gusset', 'type' => 'product', 'subtype' => '', 'display_name' => 'Corner Gusset with Access Lid', 'aliases' => json_encode( array( array( 'value' => 'gussie' ), 'web plate' ) ), 'negative_aliases' => '[]', 'attributes' => '{"brand":"Examplebrand"}', 'sellable' => 'standalone', 'consumes' => '{}', 'pricing_scheme_id' => '', 'rules' => '[]', 'external_refs' => '{}', 'unit_noun_singular' => 'gusset', 'unit_noun_plural' => 'gussets', 'parent_item_id' => '', 'match_priority' => 0, 'countable' => 1, 'active' => 1, 'sort_order' => 1 ) );
		ZDZ_Item_Engine::flush();
		ZPREP_Reader_Words::flush();
		foreach ( array( 'gusset', 'gussets', 'gussie', 'gussies', 'web', 'plate', 'foam', 'pennant', 'pennants', 'oilskin', 'cloth' ) as $w ) {
			$this->assertSame( 'D', ZPREP_Reader_Words::known( $w ), $w );
		}
		$this->assertTrue( ZPREP_Reader_Words::is_colour( 'sea' ), 'a roll\'s colour is a colour, on hand or not' );
		$this->assertTrue( ZPREP_Reader_Words::is_brand( 'examplebrand' ), 'an item\'s brand is a brand' );
		$this->assertSame( 'C', ZPREP_Reader_Words::known( 'access' ), 'a word of an item\'s name that is an ordinary word stays one' );
		$this->assertSame( 'C', ZPREP_Reader_Words::known( 'with' ) );
		$this->assertSame( 'C', ZPREP_Reader_Words::known( 'lattice' ), 'a plain word is an ordinary one' );
		$this->assertStringContainsString( 'gusset', ZPREP_Reader_Words::pieces_alt() );
		$this->assertTrue( ZPREP_Reader_Words::is_shape_run( 'Sea Circle' ) );
	}

	public function test_the_words_of_preps_own_kinds(): void {
		$this->assertSame(
			array( 'Corner gusset', 'gusset', 'web plate', 'Pennant', '' ),
			ZPREP_Reader_Words::kind_texts( array( 'a' => array( 'key' => 'a', 'label' => 'Corner gusset', 'words' => array( 'gusset', 'web plate', 12 ) ), 'b' => array( 'label' => 'Pennant', 'words' => 'x' ), 'c' => array(), 'd' => 'x' ) )
		);
	}

	/** A business word that is also a surname or a first name is held to a name's rules, unless it is a plain word. */
	public function test_a_business_word_that_is_a_name(): void {
		$this->words( array( 'pieces' => array( 'bookcase', 'bench', 'rod' ), 'brands' => array( 'Examplebrand' ) ) );
		$this->assertFalse( ZPREP_Reader_Words::namey( 'bookcase' ) );
		$this->assertTrue( ZPREP_Reader_Words::namey( 'bench' ), 'a surname' );
		$this->assertTrue( ZPREP_Reader_Words::first_name_thing( 'rod' ) );
		$this->assertFalse( ZPREP_Reader_Words::first_name_thing( 'bookcase' ) );
		$this->seed( self::PLAIN );
		$this->assertRead( array( 'Bookcase Installation', 'Bookcase shelf 30 x 60', 'Bookcases to cut: 2', '3 Bench 12 x 24' ) );
		$this->assertKept( array( 'the Bench install is Friday' => 'Bench', 'Bench door' => 'Bench', 'white for Bench panels' => 'Bench', 'Rod White: 2 bookcase' => 'Rod', 'for Examplebrand' => 'Examplebrand', 'the Examplebrand job' => 'Examplebrand' ) );
		$GLOBALS['zdz_test_options']['zdz_private_plain_words'] = array( 'bench' );
		ZPREP_Reader_Words::flush();
		ZDZ_Private::flush_lists();
		$this->assertFalse( ZPREP_Reader_Words::namey( 'bench' ), 'the business says it is never a name' );
		$this->assertRead( array( 'white for Bench panels', 'Bench Installation', 'Bench door' ) );
		$this->assertKept( array( 'the Bench job is Friday' => 'Bench', "Bench's panel" => 'Bench', 'Bench called' => 'Bench' ), 'what only a person is or does still holds the line' );
	}

	/** Core's lists agree with each other, and hold single lower-case words. */
	public function test_the_lists_agree(): void {
		$c   = new ReflectionClass( 'ZPREP_Reader_Words' );
		$bad = array();
		$set = array();
		foreach ( $c->getConstants() as $name => $v ) {
			if ( ! is_string( $v ) || 'OPT' === $name ) {
				continue;
			}
			$set[ $name ] = explode( ' ', $v );
			foreach ( $set[ $name ] as $w ) {
				if ( ! preg_match( '/^[a-z]+(?:-[a-z]+)?$/', $w ) ) {
					$bad[] = $name . ': "' . $w . '"';
				}
			}
			if ( count( $set[ $name ] ) !== count( array_unique( $set[ $name ] ) ) ) {
				$bad[] = $name . ' holds a word twice: ' . implode( ' ', array_diff_assoc( $set[ $name ], array_unique( $set[ $name ] ) ) );
			}
		}
		$listed = array_merge( $set['THINGS'], $set['ORDINARY'], $set['JOB_WORDS'] );
		foreach ( array( 'NAMEY', 'SIGNAL', 'NUMBER_WORDS', 'ACTORS', 'OPENING_LABELS', 'EVERYDAY', 'AFTER_COVER', 'HELD_BY_A_NUMBER', 'DAYS', 'NAME_DAYS', 'NEVER_CAPITAL', 'SUBJECTS', 'OPENERS', 'FIRST_NAME_THINGS' ) as $l ) {
			$extra = array_diff( $set[ $l ], $listed );
			if ( $extra ) {
				$bad[] = $l . ' names words on no list: ' . implode( ' ', $extra );
			}
		}
		foreach ( array( 'COLOURABLE', 'DOING', 'GENERIC', 'COLOURS', 'QUIET', 'SURNAME_THINGS', 'HEADINGS', 'FITTED' ) as $l ) {
			$extra = array_diff( $set[ $l ], $set['THINGS'], 'COLOURABLE' === $l ? array( 'rest', 'others', 'other' ) : array() );
			if ( $extra ) {
				$bad[] = $l . ' names words that are no things: ' . implode( ' ', $extra );
			}
		}
		$both = array_intersect( $set['ORDINARY'], $set['JOB_WORDS'] );
		if ( $both ) {
			$bad[] = 'on both ordinary lists: ' . implode( ' ', $both );
		}
		if ( array_intersect( $set['FITTED'], $set['NAMEY'] ) ) {
			$bad[] = 'a fitted thing is a name: ' . implode( ' ', array_intersect( $set['FITTED'], $set['NAMEY'] ) );
		}
		$this->assertSame( array(), $bad );
	}
}
