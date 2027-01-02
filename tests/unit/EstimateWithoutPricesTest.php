<?php
/**
 * New estimate for one person, where nothing that was typed has a price, or only a part of it (ZEST_Typed_Parts): each thing is a line
 * whose price is asked for, the customer stands in their boxes, and nothing is taken for an address or a name that is none.
 *
 * Each sentence goes the whole way in, as on a site: ZEST_Any_Words::gates(), then ZDZ_Sealed, then the reader.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-stubs.php';

/**
 * In processes of their own: the classes loaded here are ones other tests look for.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class EstimateWithoutPricesTest extends TestCase {

	protected function setUp(): void {
		$apps = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/';
		require_once $apps . 'estimate/includes/interface-zest-ai-provider.php';
		foreach ( array( 'home-start', 'private', 'privacy-view', 'plain-words', 'sealed' ) as $f ) {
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

	private static function read( string $typed ): array {
		$ai = new class() implements ZEST_AI_Provider {
			public function is_configured(): bool { return false; }
			public function complete( array $messages, array $opts = array() ): array { throw new LogicException( 'no Ai here' ); }
			public function parse_json( string $text ): ?array { return null; }
		};
		return ( new ZEST_Estimate_Engine( $ai ) )->parse( ZDZ_Sealed::cut( ZEST_Any_Words::gates( $typed ) ) );
	}

	/** "3 x Shelves, Hang a door 90 | Riley Reed, 701 555 0133, 14 Elm St, Fargo" */
	private static function says( string $typed ): string {
		$r = self::read( $typed );
		$l = array_map( static function ( array $i ): string {
			return ( 1.0 === (float) $i['quantity'] ? '' : $i['quantity'] . ' x ' ) . $i['description'] . ( (float) $i['unit_price'] > 0 ? ' ' . (float) $i['unit_price'] : '' );
		}, $r['estimate']['line_items'] ?? array() );
		$c = $r['estimate']['customer'] ?? array();
		$q = array_column( array_filter( $r['rejected'] ?? array(), static function ( array $x ): bool { return ! empty( $x['maybe_name'] ); } ), 'text' );
		return implode( ', ', $l ) . ' | ' . implode( ', ', array_filter( array( $c['name'] ?? '', $c['phone'] ?? '', $c['email'] ?? '', $c['street'] ?? '', $c['city'] ?? '', $c['state'] ?? '', $c['zip'] ?? '' ), 'strlen' ) ) . ( $q ? ' ? ' . implode( ', ', $q ) : '' );
	}

	private function reads( array $all ): void {
		foreach ( $all as $typed => $is ) {
			$this->assertSame( $is, self::says( $typed ), $typed );
		}
	}

	public function test_what_is_to_be_done_and_whose_it_is(): void {
		$this->reads( array(
			'3 shelves, hang a door, Riley Reed 701 555 0133'          => '3 x Shelves, Hang a door | Riley Reed, 701 555 0133',
			'fix fence, Riley Reed, 701 555 0133'                      => 'Fix fence | Riley Reed, 701 555 0133',
			'fix fence, riley reed 701 555 0133'                       => 'Fix fence | Riley Reed, 701 555 0133',
			'change lock, Mrs. Adeyemi 701 555 0133'                   => 'Change lock | Mrs. Adeyemi, 701 555 0133',
			'Riley Reed 701 555 0133 fix the garage door, trim hedge, 6 signs' => 'Fix the garage door, Trim hedge, 6 x Signs | Riley Reed, 701 555 0133',
			"11 chairs\nreplace the faucet"                            => '11 x Chairs, Replace the faucet | ',
			'2 hours labor, hang 3 doors'                              => '2 x Labor (per hour), Hang 3 doors | ',
			'labor, materials'                                         => 'Labor, Materials | ',
			'3 shelves, hang a door, riley@example.com'                => '3 x Shelves, Hang a door | riley@example.com',
			'3 shelves. hang a door. Riley Reed'                       => '3 x Shelves, Hang a door | Riley Reed',
			'3 shelves, hang a door!!'                                 => '3 x Shelves, Hang a door | ',
			'mow lawn Riley Reed'                                      => 'Mow lawn | Riley Reed',
			'4 faucets Riley Reed'                                     => '4 x Faucets | Riley Reed',
			'hang a door for the Millers, 3 shelves'                   => 'Hang a door, 3 x Shelves | the Millers',
			'3 shelves, 2 hooks, customer: Berat Demir'                => '3 x Shelves, 2 x Hooks | Berat Demir',
		) );
	}

	public function test_beside_something_that_has_its_price(): void {
		$this->reads( array(
			"3 shelves\nhang a door 90\nsam"           => '3 x Shelves, Hang a door 90 | Sam',
			'lamps x 10, fix gate 90'                  => '10 x Lamps, Fix gate 90 | ',
			"new faucet\nlabor 3 hours at 65\nMike Alvarez 701 555 0133" => 'New faucet, 3 x Labor (per hour) 65 | Mike Alvarez, 701 555 0133',
		) );
	}

	public function test_where_it_is(): void {
		$this->reads( array(
			'901 Main Street, West Fargo, Casey Example, 4 doors'       => '4 x Doors | Casey Example, 901 Main Street, West Fargo',
			'3 shelves, 14 Elm, Fargo'                                  => '3 x Shelves | 14 Elm, Fargo',
			'3 shelves, 14 lamps, Fargo'                                => '3 x Shelves, 14 x Lamps | Fargo',
			'fix fence, Riley Reed, Fargo ND 58102'                     => 'Fix fence | Riley Reed, Fargo, ND, 58102',
			'fix fence, Fargo'                                          => 'Fix fence | Fargo',
			'mike alvarez 701 555 0174 14 Elm St, materials, lamps x 2' => 'Materials, 2 x Lamps | Mike Alvarez, 701 555 0174, 14 Elm St',
		) );
		$this->assertSame( 'Fargo', self::read( 'fix fence, Fargo' )['estimate']['customer']['city'], 'a town, and nobody who is called so' );
	}

	public function test_how_many_of_them(): void {
		$this->reads( array(
			'hooks (10), chairs (8)'                   => '10 x Hooks, 8 x Chairs | ',
			'lamps qty 12, 3 rugs'                     => '12 x Lamps, 3 x Rugs | ',
			"lamps \u{00D7} 12"                        => '12 x Lamps | ',
			'install 22 shelves'                       => 'Install 22 shelves | ',       // "she" is in it, and no $22
			'replace 22 sockets'                       => 'Replace 22 sockets | ',
			'trim 20 hedges'                           => 'Trim 20 hedges | ',           // and nobody is called Hedges
			'delivery 30 miles'                        => 'Delivery 30 miles | ',
			'hang a gate, chairs x 10'                 => 'Hang a gate, 10 x Chairs | ', // beside a gate
			'hang a gate, 112 linear ft of crown molding' => 'Hang a gate, 112 x Linear ft of crown molding | ',
			'fix fence 90 brooks'                      => 'Fix fence 90 | Brooks',
			'faucet replacement 450 mrs park'          => 'Faucet replacement 450 | Mrs Park',
		) );
	}

	public function test_two_things_and_one_job(): void {
		$this->reads( array(
			'3 shelves and hang a door'             => '3 x Shelves, Hang a door | ',
			'hang a door and install shelves x 4'   => 'Hang a door, 4 x Install shelves | ',
			'3 shelves and a door'                  => '3 x Shelves, Door | ',
			'two shelves and one door'              => '2 x Shelves, Door | ',
			'paint the hall and 2 doors'            => 'Paint the hall and 2 doors | ',
			'paint the hall and doors x 2'          => 'Paint the hall and 2 doors | ',
			'2 doors and frames'                    => '2 x Doors and frames | ',
			'mow lawn and trim hedge'               => 'Mow lawn and trim hedge | ',
			"1. fix sink\n2. hang door\n3. mow lawn" => 'Fix sink, Hang door, Mow lawn | ',
			"1) fix sink 90\n2) hang 2 doors 120 each" => 'Fix sink 90, 2 x Hang doors 120 | ',
			'3 shelves / hang a door / mow lawn'    => '3 x Shelves, Hang a door, Mow lawn | ',
			'supply / install fan 90'               => 'Supply / install fan 90 | ',
		) );
	}

	/** What an hour costs is asked for, and the list knows it from then on. */
	public function test_the_hours_are_so_many_times_what_one_costs(): void {
		$this->reads( array(
			'labor 3 hours'                  => '3 x Labor (per hour) | ',
			'3 hours of labor, Riley Reed'   => '3 x Labor (per hour) | Riley Reed',
			'4 hours'                        => '4 x Labor (per hour) | ',
			'labor 1.5 hours'                => '1.5 x Labor (per hour) | ',
			'half an hour of labor'          => '0.5 x Labor (per hour) | ',
			'2 days labor, 3 shelves'        => '2 x Labor (per day), 3 x Shelves | ',
			'labor 3 hours and materials'    => '3 x Labor (per hour), Materials | ',
			'hang a door and labor 2 hours'  => 'Hang a door, 2 x Labor (per hour) | ',
		) );
	}

	/** Behind a comma stands more about the same thing, too. */
	public function test_more_about_it(): void {
		$this->reads( array(
			'4 picture frames, 2 are 24x36 and 2 are 30x40' => '4 x Picture frames, 2 are 24x36 and 2 are 30x40 | ',
			'4 shelves, with brackets, in white' => '4 x Shelves, with brackets, in white | ',
			'paint the patio, 200 sq ft'         => 'Paint the patio, 200 sq ft | ',
			'fix fence 200, in the back, Riley Reed' => 'Fix fence, in the back 200 | Riley Reed',
			'one 36x80 door, a sink'             => '36x80 door, Sink | ',
			'a few shelves'                      => 'A few shelves | ',
		) );
		$this->assertSame( 0.0, (float) ( self::read( 'fix fence, tax' )['estimate']['tax']['percent'] ?? 0 ) );
		$this->assertSame( array( 'Fix fence' ), array_column( self::read( 'fix fence, tax' )['estimate']['line_items'], 'description' ), 'a tax is no work' );
	}

	/** A thing that somebody may be called as well is a thing, unless a first name stands before it. */
	public function test_a_shower_head_is_nobody(): void {
		$this->reads( array(
			'tv mount, 5 signs'          => 'TV mount, 5 x Signs | ',
			'shower head, curtain rod'   => 'Shower head, Curtain rod | ',
			"van wash\n8 hooks"          => 'Van wash, 8 x Hooks | ',
			"Grant Hood\n8 hooks"        => '8 x Hooks | Grant Hood',
			'3 hooks, casey hood'        => '3 x Hooks | Casey Hood',
			'3 shelves, Berat Demir, Xiomara Quispe' => '3 x Shelves |  ? Berat Demir, Xiomara Quispe',   // which of them?
		) );
	}

	/** A team's words are read as before: what has no price, and is not in their list, is none of this reader's. */
	public function test_a_team_is_read_as_before(): void {
		$GLOBALS['zdz_test_options'] = array();
		$r                           = self::read( "Riley Reed\n701 555 0133\n\n3 shelves, hang a door \$90" );
		$this->assertSame( array( 'Hang a door' ), array_column( $r['estimate']['line_items'], 'description' ) );
		$this->assertSame( array( '3 shelves' ), array_column( $r['rejected'], 'text' ) );
	}
}
