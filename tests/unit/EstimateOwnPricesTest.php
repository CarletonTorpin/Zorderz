<?php
/**
 * The next estimate of somebody who works alone (ZEST_Own_Prices): what they wrote once, with its price, is known when they say it
 * again in other words; and what says more than that is other work, whose price is asked for.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-stubs.php';

/**
 * In processes of their own: the price list here is one in memory.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class EstimateOwnPricesTest extends TestCase {

	protected function setUp(): void {
		require_once __DIR__ . '/support/prices-in-memory.php';
		$apps = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/';
		require_once $apps . 'estimate/includes/interface-zest-ai-provider.php';
		foreach ( array( 'home-start', 'private', 'privacy-view', 'plain-words', 'sealed', 'setup' ) as $f ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-' . $f . '.php';
		}
		foreach ( array( 'poe-client', 'catalog', 'engine', 'dashboard', 'doc-renderer', 'sheet', 'usual', 'known-here', 'own-text' ) as $f ) {
			require_once $apps . 'estimate/includes/class-zest-' . $f . '.php';
		}
		$GLOBALS['zdz_test_options'] = array( ZDZ_Home_Start::SOLO => '1' );
		$GLOBALS['zdz_test_filters'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['wpdb'] );
	}

	/** What "Remember these prices for next time" puts on the list. */
	private static function on_the_list( array $prices, bool $own = true ): void {
		ZDZ_Item_Engine::$items = array();
		++ZDZ_Item_Engine::$v;
		foreach ( $prices as $name => $price ) {
			$id                            = 'i' . count( ZDZ_Item_Engine::$items );
			ZDZ_Item_Engine::$items[ $id ] = array( 'id' => $id, 'display_name' => $name, 'aliases' => ZDZ_Setup::forms( $name ), 'attributes' => $own ? array( ZDZ_Setup::OWN_WORDS => true ) : array(), 'pricing_scheme_id' => 'price-' . $id, 'rate' => $price, 'active' => true );
		}
	}

	private static function lines( string $typed ): array {
		$ai = new class() implements ZEST_AI_Provider {
			public function is_configured(): bool { return false; }
			public function complete( array $messages, array $opts = array() ): array { throw new LogicException( 'no Ai here' ); }
			public function parse_json( string $text ): ?array { return null; }
		};
		return ( new ZEST_Estimate_Engine( $ai ) )->parse( ZDZ_Sealed::cut( ZEST_Any_Words::gates( $typed ) ) )['estimate'] ?? array();
	}

	/** "3 x Labor (per hour) 65, Fix the fence 200 | Riley Reed"; "Labor (per hour) 65 (hours?)" where the page asks how many. */
	private static function says( string $typed ): string {
		$e = self::lines( $typed );
		return implode( ', ', array_map( static function ( array $i ): string {
			return ( 1.0 === (float) $i['quantity'] ? '' : $i['quantity'] . ' x ' ) . $i['description'] . ( (float) $i['unit_price'] > 0 ? ' ' . (float) $i['unit_price'] : '' ) . ( empty( $i['how_many'] ) ? '' : ' (' . $i['how_many'] . '?)' );
		}, $e['line_items'] ?? array() ) ) . ' | ' . ( $e['customer']['name'] ?? '' );
	}

	private function reads( array $all ): void {
		foreach ( $all as $typed => $is ) {
			$this->assertSame( $is, self::says( $typed ), $typed );
		}
	}

	public function test_the_hours_at_the_rate_they_said_before(): void {
		self::on_the_list( array( 'Labor (per hour)' => 65, 'New latch' => 18.5 ) );
		$this->reads( array(
			'3 hours labor'                     => '3 x Labor (per hour) 65 | ',
			'labor 3 hours'                     => '3 x Labor (per hour) 65 | ',
			'3h of labor, new latch'            => '3 x Labor (per hour) 65, New latch 18.5 | ',
			'labor 2.5 hrs for Riley Reed'      => '2.5 x Labor (per hour) 65 | Riley Reed',
			'labor x 3'                         => '3 x Labor (per hour) 65 | ',
			'4 hours'                           => '4 x Labor (per hour) 65 | ',        // one thing has its price by the hour
			'labor'                             => 'Labor (per hour) 65 (hours?) | ',   // nobody said how many
			'labor Mike'                        => 'Labor (per hour) 65 (hours?) | Mike',
			'Labor (per hour) $65.00'           => 'Labor (per hour) 65 (hours?) | ',   // a tap under "What you do most"
			'labor 70 an hour'                  => 'Labor (per hour) 70 (hours?) | ',
			'1 hour labor at 65'                => 'Labor (per hour) 65 | ',
			'labor 200'                         => 'Labor 200 | ',                      // all of it, and no hour
			'materials and 3 hours labor'       => 'Materials, 3 x Labor (per hour) 65 | ',
		) );
	}

	public function test_by_the_foot_and_by_the_yard(): void {
		self::on_the_list( array( 'Install gutter (per ft)' => 9, 'Gravel (per yard)' => 45, 'Paint fence (per sq ft)' => 2.5, 'Bags of concrete' => 6 ) );
		$this->reads( array(
			'install 60 ft of gutter'   => '60 x Install gutter (per ft) 9 | ',
			'gravel 3 yards'            => '3 x Gravel (per yard) 45 | ',
			'gravel'                    => 'Gravel (per yard) 45 (yards?) | ',
			'paint the fence 200 sq ft' => '200 x Paint fence (per sq ft) 2.5 | ',
			'concrete 6 bags'           => '6 x Bags of concrete 6 | ',
		) );
	}

	public function test_the_same_thing_in_other_words(): void {
		self::on_the_list( array( 'Fix fence' => 200, 'Hang doors' => 85, 'Lawn mowing' => 45, 'Trim hedge' => 30 ) );
		$this->reads( array(
			'fix the fence'                   => 'Fix the fence 200 | ',
			'fixing my fence'                 => 'Fixing my fence 200 | ',
			'fix 2 fences'                    => '2 x Fix fences 200 | ',
			'hang a door'                     => 'Hang a door 85 | ',
			'hang 3 doors, riley reed'        => '3 x Hang doors 85 | Riley Reed',
			'mow the lawn'                    => 'Mow the lawn 45 | ',
			'mow lawn 4 times'                => '4 x Mow lawn 45 | ',
			'mow lawn trim hedge'             => 'Mow lawn 45, Trim hedge 30 | ',       // no comma, and no price
			'mow lawn and trim the hedge Mike' => 'Mow lawn 45, Trim the hedge 30 | Mike',
			'mow lawn Riley Reed'             => 'Mow lawn 45 | Riley Reed',
			'fix fence 250'                   => 'Fix fence 250 | ',
		) );
	}

	/** Nothing is cut off what they wrote, and nothing gets the price of something else. */
	public function test_what_says_more_is_other_work(): void {
		self::on_the_list( array( 'Door' => 300, 'Mow lawn' => 45, 'Haul away' => 80, 'Materials' => 90, 'Mulch (per hour)' => 40 ) );
		$this->reads( array(
			'paint door frame'           => 'Paint door frame | ',
			'mow lawn and edge'          => 'Mow lawn and edge | ',
			'haul away the old fence'    => 'Haul away the old fence | ',
			'mow lawn front yard'        => 'Mow lawn front yard | ',
			'mow lawn 3'                 => 'Mow lawn 3 | ',                             // three of what?
			'door trim'                  => 'Door trim | ',
			'materials + 2 hours mulch'  => 'Materials 90, 2 x Mulch (per hour) 40 | ', // the 2 is not for both
		) );
	}

	/** Another price than the list has: the page offers to keep it from now on ("This is my price from now on"). */
	public function test_another_price_is_offered_to_the_list(): void {
		self::on_the_list( array( 'Fix fence' => 200 ) );
		$own = static function ( string $typed ): array { $l = self::lines( $typed )['line_items'][0]; return array( $l['item_id'], ! empty( $l['own_price'] ) ); };
		$this->assertSame( array( 'i0', true ), $own( 'fix the fence 250' ) );
		$this->assertSame( array( 'i0', false ), $own( 'fix the fence 200' ) );
		$this->assertSame( array( 'i0', false ), $own( 'fix the fence' ) );
	}

	/** What came with a setup file, or was made in the Item Engine, is found as ever: by its name anywhere in the words. */
	public function test_a_list_that_somebody_else_made(): void {
		self::on_the_list( array( 'Door' => 300 ), false );
		$this->assertSame( 'Door 300 | ', self::says( 'the door of the shed' ) );
	}

	/** "Add a line" without a price asks the list as well. */
	public function test_a_line_that_is_added_by_hand(): void {
		self::on_the_list( array( 'Door' => 300 ) );
		$this->assertSame( 300.0, ZEST_Catalog::price_for_text( 'the door' ) );
		$this->assertNull( ZEST_Catalog::price_for_text( 'paint door frame' ) );
		$GLOBALS['zdz_test_options'] = array();
		$this->assertSame( 300.0, ZEST_Catalog::price_for_text( 'paint door frame' ), 'a team keeps its own list, with names chosen with care' );
	}
}
