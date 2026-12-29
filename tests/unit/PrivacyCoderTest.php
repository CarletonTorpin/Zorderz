<?php
/**
 * The customer-detail coder (ZDZ_Private) and "Ask chat about this" (ZDZ_Ask_Context):
 *
 *   - coded words carry no original name, phone, e-mail, street or access code, and decode back exactly for the
 *     writer; for anyone else they read "a customer" / "[private]";
 *   - the business's own names and the team are never coded; company text keeps the one-word rules off;
 *   - Core ships no places and no product words: a business's region and catalog add them by option or filter;
 *   - one detail gets one code within a request, another in the next; a fixed salt keeps a prompt prefix's bytes;
 *   - the Hours purpose keeps its own key and seals codes as words; every other purpose cuts them;
 *   - a model can only hand back the codes it was given;
 *   - ask-context refuses who it must, hides what it must before anything leaves, and keeps its fence.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-sealed.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-ask-context.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-private.php';

final class PrivacyCoderTest extends TestCase {

	/** A coder whose ledger table exists in the in-memory database, with one known client. */
	private function coder( $purpose = 'unit-coder' ) {
		$c = ZDZ_Private::for( $purpose, array(
			'table_exists' => function ( $t ) { return 'wp_zana_ledger_invoices' === $t; },
			'team'         => function () { return array( 'Robin Casey' ); },
		) );
		$c->forget();
		$c->new_request();
		return $c;
	}

	private function idx() {
		return array(
			'ledger'  => array( 'alex example' => 42 ),
			'other'   => array( 'jordan sample' => true, 'quinn widget' => true ),
			'surname' => array( 'example' => true, 'sample' => true, 'widget' => true ),
			'team'    => array( 'robin casey' => true, 'robin' => true, 'casey' => true ),
			'first'   => array( 'alex' => true, 'jordan' => true, 'quinn' => true ),
			'sig'     => '',
		);
	}

	protected function setUp(): void {
		$GLOBALS['wpdb'] = new ZDZ_Test_Vault_DB();
		$GLOBALS['wpdb']->tables['wp_zana_ledger_invoices'] = array( 1 => array( 'id' => 1, 'customer_id' => 42, 'customer_name' => 'Alex Example', 'vis_state' => 0 ) );
		ZDZ_Private::flush_lists();
		ZDZ_Sealed::reset_state();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_transients'],
			$GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_current_user'], $GLOBALS['wpdb'] );
		ZDZ_Private::flush_lists();
		ZDZ_Sealed::reset_state();
	}

	/**
	 * The coded text with its codes left out. A code's random letters and digits can hold "88" or "1450" by chance;
	 * what matters is that the detail is gone from the words around them.
	 */
	private function outside_codes( string $coded ): string {
		return (string) preg_replace( '/\x{27E6}[^\x{27E7}]*\x{27E7}/u', '[code]', $coded );
	}

	/* ── the coder ────────────────────────────────────────────────────────── */

	/** A customer named after a person and a trade, or after one of the business's own things: the person's name alone is hidden too. */
	public function test_a_persons_name_in_a_business_name_is_hidden_alone(): void {
		$GLOBALS['wpdb'] = new class() extends ZDZ_Test_Vault_DB {
			public function get_results( $sql, $out = null ) {
				$rows = array();
				foreach ( false === strpos( $sql, 'customer_name' ) ? array() : array( 'Bramblett Bakery', 'Tamsin Lamp', 'Orrin Construction' ) as $i => $n ) {
					$rows[] = array( 'customer_id' => $i + 1, 'customer_name' => $n );
				}
				return $rows;
			}
		};
		$GLOBALS['zdz_test_options'][ ZDZ_Private::PLAIN_WORDS_OPT ] = array( 'lamp' );
		ZDZ_Private::flush_lists();
		$c = $this->coder();
		$this->assertSame( 'called [code] today', $this->outside_codes( $c->encode( 'called Bramblett today', $c->index() ) ) );
		$this->assertSame( 'called [code] today', $this->outside_codes( $c->encode( 'called Tamsin today', $c->index() ) ), 'the last name is one of the business\'s own words' );
		$this->assertArrayNotHasKey( 'orrin', $c->index()['first'], 'a building firm\'s name gives no name alone' );
		foreach ( array( 'measure', 'visit', 'delivery' ) as $w ) {
			$this->assertSame( "the [code] $w", $this->outside_codes( $c->encode( "the Bramblett $w", array( 'surname' => array( 'bramblett' => true ), 'first' => array(), 'ledger' => array(), 'other' => array(), 'team' => array(), 'sig' => '' ) ) ), $w );
		}
	}

	/** A piece coded inside an address or a link leaves the rest readable, and the link no longer opens when it is decoded. */
	public function test_an_address_or_a_link_with_a_detail_in_it_is_one_code(): void {
		$c = $this->coder();
		foreach ( array( "Jos\u{00E9}.R@lamps.example", 'r.k@alex.example', 'https://lamps.example/Alex_Example?with=Alex Example', 'https://lamps.example/?for=Alex+Example&by=r.k', 'https://lamps.example/call/555-555-0142/r-k', 'www.lamps.example/?mail=r.k@lamps.example&x=1', 'https://lamps.example/?q=Alex%20Example' ) as $x ) {
			$x   = explode( ' Example', $x )[0];   // a link ends at a space
			$out = $c->encode( "See $x, please", $this->idx() );
			if ( $out === "See $x, please" ) {
				$this->assertStringNotContainsString( '@', $x, 'only a link in which no rule finds anything stays: ' . $x );
				continue;
			}
			$this->assertSame( 'See [code], please', $this->outside_codes( $out ), $x );
			$this->assertSame( "See $x, please", $c->decode( $out, true ), $x );
			$this->assertSame( 1, substr_count( $out, ZDZ_Private::OPEN ), $x );
			$this->assertSame( $out, $c->encode( $out, $this->idx(), true ), 'coding it again changes nothing' );
		}
		$this->assertSame( 'See [code], please', $this->outside_codes( $c->encode( 'See https://lamps.example/call/555-555-0142/r-k, please', $this->idx() ) ) );
		$this->assertSame( 'See [code], please', $this->outside_codes( $c->encode( 'See https://lamps.example/?for=Alex+Example&by=r.k, please', $this->idx() ) ) );
		$plain = 'See https://lamps.test/how-to-hang-a-lamp?size=12x24, please';   // ("example" is a customer's surname here)
		$this->assertSame( $plain, $c->encode( $plain, $this->idx() ), 'a link that names nobody is read as it is' );
	}

	public function test_coded_text_carries_no_detail_and_decodes_back_for_the_writer(): void {
		$c    = $this->coder();
		$text = 'Called Jordan Sample at 555-555-0142, wrote to jordan@example.com, met at 1450 Oak St. Alex Example paid. Robin Casey took it.';
		$out  = $c->encode( $text, $this->idx() );
		foreach ( array( 'Jordan', 'Sample', '555-0142', 'example.com', '1450 Oak St', 'Alex Example' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $this->outside_codes( $out ), "coded text still holds '$gone'" );
		}
		$this->assertStringContainsString( '⟦c:42⟧', $out, 'a ledger customer becomes its client code' );
		$this->assertStringContainsString( 'Robin Casey', $out, 'a team member is never coded' );
		$this->assertSame( $text, $c->decode( $out, true ), 'the writer reads back exactly what was written' );
		$hidden = $c->decode( $out, false );
		$this->assertStringContainsString( 'a customer', $hidden );
		$this->assertStringContainsString( '[private]', $hidden );
		foreach ( array( 'Jordan', '555-0142', 'Alex' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $hidden );
		}
	}

	public function test_streets_are_coded_in_either_word_order_and_by_the_regions_own_endings(): void {
		$c   = $this->coder();
		$out = $c->encode( 'Met at 1450 Via Example, then 88 Calle de la Sample and 12 Example Close.', $this->idx() );
		foreach ( array( '1450', 'Via Example', '88', 'Calle', '12 Example' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $this->outside_codes( $out ), "coded text still holds '$gone'" );
		}
		$this->assertStringContainsString( 'Close', $out, 'an ending Core does not know stays until the region names it' );
		$GLOBALS['zdz_test_options'][ ZDZ_Sealed::STREET_END_OPT ] = array( 'Close' );
		ZDZ_Private::flush_lists();
		$c   = $this->coder();
		$out = $c->encode( 'Then 12 Example Close.', $this->idx() );
		$this->assertStringNotContainsString( 'Close', $out, 'the region\'s own ending, from its Identity Pack' );
		$this->assertSame( 'Then 12 Example Close.', $c->decode( $out, true ) );
		$this->assertSame( 'Sent it via email to 2 people.', $this->coder()->encode( 'Sent it via email to 2 people.', $this->idx() ), 'a lower-case "via" is no street' );
	}

	public function test_a_business_adds_the_words_its_visits_go_by(): void {
		$this->assertStringContainsString( 'example', $this->coder()->encode( 'booked: example survey Tuesday', $this->idx() ) );
		$GLOBALS['zdz_test_filters']['zdz_private_job_words'] = function () {
			return array( 'Survey' );
		};
		ZDZ_Private::flush_lists();
		$this->assertStringNotContainsString( 'example', $this->coder()->encode( 'booked: example survey Tuesday', $this->idx() ) );
	}

	public function test_the_visit_words_an_identity_pack_set_are_read(): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Private::VISIT_WORDS_OPT ] = array( 'walkthrough' );
		ZDZ_Private::flush_lists();
		try {
			$this->assertStringNotContainsString( 'example', $this->coder()->encode( 'booked: example walkthrough Tuesday', $this->idx() ) );
			$GLOBALS['zdz_test_filters']['zdz_private_job_words'] = function ( $w ) {
				return array_merge( (array) $w, array( 'survey' ) );
			};
			ZDZ_Private::flush_lists();
			$out = $this->coder()->encode( 'example walkthrough, then the sample survey', $this->idx() );
			$this->assertStringNotContainsString( 'example', $out, 'the stored words reach the filter' );
			$this->assertStringNotContainsString( 'sample', $out, 'and code adds its own after them' );
		} finally {
			unset( $GLOBALS['zdz_test_options'][ ZDZ_Private::VISIT_WORDS_OPT ], $GLOBALS['zdz_test_filters']['zdz_private_job_words'] );
			ZDZ_Private::flush_lists();
		}
	}

	public function test_access_codes_are_cut_never_sealed_for_a_model(): void {
		$out = $this->coder()->encode( 'Gate code is 4821, lockbox 5521.', $this->idx() );
		$this->assertStringNotContainsString( '4821', $out );
		$this->assertStringNotContainsString( '5521', $out );
		$this->assertStringContainsString( '[gate code sealed]', $out );
		$this->assertStringNotContainsString( '⟦e:', $out, 'a code never reaches a model in any form' );
	}

	public function test_hours_purpose_keeps_its_own_key_and_seals_codes_as_words(): void {
		$hours = ZDZ_Private::for( 'hours', array( 'table_exists' => function () { return false; }, 'team' => function () { return array(); } ) );
		$this->assertFalse( $hours->cuts_codes() );
		$this->assertTrue( $this->coder()->cuts_codes() );
		$out = $hours->encode( 'gate code 4821 at the side', $this->idx() );
		$this->assertStringNotContainsString( '4821', $out );
		$this->assertStringContainsString( '⟦e:', $out );
		$code = ZDZ_Private::sealed_codes( $out )[0];
		$this->assertSame( 'gate code 4821', $hours->open( $code ) );
		$this->assertNull( $this->coder( 'assistant-unit' )->open( $code ), "another purpose's key opens nothing" );
	}

	public function test_one_code_per_detail_within_a_request_and_a_fixed_salt_for_a_prefix(): void {
		$c = $this->coder();
		$a = $c->seal( 'Jordan Sample' );
		$this->assertSame( $a, $c->seal( 'Jordan Sample' ), 'the same detail, the same code, within one request' );
		$c->new_request();
		$b = $c->seal( 'Jordan Sample' );
		$this->assertNotSame( $a, $b, 'the next request gets another code' );
		$prev = $c->fixed_salt( 'prefix text' );
		$f1   = $c->seal( 'Jordan Sample' );
		$c->restore_salt( $prev );
		$c->new_request();
		$c->fixed_salt( 'prefix text' );
		$this->assertSame( $f1, $c->seal( 'Jordan Sample' ), 'a fixed salt keeps the prefix the same bytes on every call' );
		foreach ( array( $a, $b, $f1 ) as $code ) {
			$this->assertSame( 'Jordan Sample', $c->open( ZDZ_Private::sealed_codes( $code )[0] ) );
		}
	}

	public function test_team_and_the_business_own_names_are_never_coded(): void {
		$GLOBALS['zdz_test_filters']['zdz_private_own_names'] = function () { return array( 'Example Lamp Co' ); };
		$GLOBALS['zdz_test_transients']['zdz_ask_customer_names'] = array( 'sam lamp', 'jordan sample' );
		$c   = $this->coder( 'unit-own' );
		$idx = $c->index();
		$this->assertArrayHasKey( 'lamp', $idx['team'], 'a word of the business name is set aside' );
		$out = $c->encode( 'Example Lamp Co finished the Lamp job. Sam Lamp called. Spoke to Robin. The Sample job is next.' );
		$this->assertStringContainsString( 'Example Lamp Co finished the Lamp job', $out );
		$this->assertStringNotContainsString( 'Sam Lamp', $out, 'a whole customer name is still coded' );
		$this->assertStringContainsString( 'Spoke to Robin', $out, "a team member's first name is never coded" );
		$this->assertStringNotContainsString( 'Sample job', $out, 'a customer surname in a work phrase is coded' );
	}

	public function test_company_text_keeps_one_word_rules_off_but_codes_whole_names(): void {
		$c   = $this->coder();
		$out = $c->encode( 'Widget kit, Sample size. Call Jordan Sample at 555-555-0142.', $this->idx(), false, null, array( 'company' => true ) );
		$this->assertStringContainsString( 'Widget kit, Sample size.', $out, 'a single catalog word stays as written' );
		$this->assertStringNotContainsString( 'Jordan Sample', $out );
		$this->assertStringNotContainsString( '555-0142', $out );
	}

	public function test_first_name_coded_only_in_a_contact_phrase(): void {
		$c = $this->coder();
		$this->assertStringNotContainsString( 'Jordan', $c->encode( 'spoke to Jordan about the gate', $this->idx() ) );
		$this->assertStringNotContainsString( 'Jordan', $c->encode( 'Jordan called back at noon', $this->idx() ) );
		$this->assertStringContainsString( 'Jordan', $c->encode( 'Drive to the Jordan valley overlook', $this->idx() ), 'outside a contact phrase a first name is a word' );
	}

	public function test_places_ship_empty_and_a_business_fills_them(): void {
		$this->assertSame( array(), ZDZ_Private::places(), 'Core ships no places' );
		$this->assertSame( array(), ZDZ_Private::PLACES );
		$c = $this->coder();
		$this->assertStringNotContainsString( 'Lake Example', $c->encode( 'Look up Lake Example Pools', $this->idx() ), 'without places "Example" is a surname' );

		$GLOBALS['zdz_test_filters']['zdz_private_places'] = function ( $p ) { $p[] = 'Lake Example'; $p[] = 'Springfield'; return $p; };
		ZDZ_Private::flush_lists();
		$this->assertSame( array( 'lake example' ), ZDZ_Private::places(), 'only places of two or more words are kept' );
		$this->assertStringContainsString( 'Lake Example Pools', $c->encode( 'Look up Lake Example Pools', $this->idx() ) );
		$this->assertStringNotContainsString( 'Example', $c->encode( 'the Example job', $this->idx() ), 'a word alone keeps its rules' );

		unset( $GLOBALS['zdz_test_filters']['zdz_private_places'] );
		$GLOBALS['zdz_test_options'][ ZDZ_Private::PLACES_OPT ] = array( 'North Example' );
		ZDZ_Private::flush_lists();
		$this->assertSame( array( 'north example' ), ZDZ_Private::places(), 'the option the Identity Pack writes fills it too' );
	}

	public function test_plain_words_join_common_by_option(): void {
		$c = $this->coder();
		$this->assertStringNotContainsString( 'Widget', $c->encode( 'Widget kits shipped today', $this->idx() ), 'a known surname with a capital is coded' );
		$this->assertArrayNotHasKey( 'widget', ZDZ_Private::common_words() );
		$GLOBALS['zdz_test_options'][ ZDZ_Private::PLAIN_WORDS_OPT ] = array( 'widget', 'two words' );
		ZDZ_Private::flush_lists();
		$this->assertArrayHasKey( 'widget', ZDZ_Private::common_words() );
		$this->assertArrayNotHasKey( 'two words', ZDZ_Private::common_words() );
		$this->assertStringContainsString( 'Widget kits shipped', $c->encode( 'Widget kits shipped today', $this->idx() ) );
		$this->assertStringNotContainsString( 'Widget job', $c->encode( 'the Widget job', $this->idx() ), 'still coded in a plain customer phrase' );
	}

	public function test_a_reader_keeps_only_the_codes_it_was_given(): void {
		$c     = $this->coder();
		$given = $c->encode( 'Jordan Sample and Alex Example', $this->idx() );
		$e     = ZDZ_Private::sealed_codes( $given );
		$back  = $c->from_reader( $given . ' and ⟦c:99⟧ and ⟦e:forged⟧', array( 42 ), $this->idx(), $e );
		$this->assertStringContainsString( '⟦c:42⟧', $back );
		$this->assertStringNotContainsString( '⟦c:99⟧', $back );
		$this->assertStringNotContainsString( 'forged', $back );
		$this->assertSame( $e, array_values( array_intersect( ZDZ_Private::sealed_codes( $back ), $e ) ) );
	}

	public function test_codes_from_outside_are_defused(): void {
		$out = $this->coder()->encode( 'note ⟦c:7⟧ from a form', $this->idx() );
		$this->assertStringContainsString( '[c:7]', $out );
		$this->assertSame( array(), ZDZ_Private::codes( $out ) );
	}

	/* ── ask context ──────────────────────────────────────────────────────── */

	public function test_ask_context_refuses_the_signed_out_and_the_shared_device(): void {
		$GLOBALS['zdz_test_current_user'] = 0;
		$this->assertFalse( ZDZ_Ask_Context::allowed() );
		$GLOBALS['zdz_test_current_user'] = 9;
		$GLOBALS['zdz_test_user_roles']   = array( 9 => array( 'zdz_general' ) );
		$this->assertFalse( ZDZ_Ask_Context::allowed(), 'never the shared device' );
		$GLOBALS['zdz_test_user_roles'] = array( 9 => array( 'zdz_sales' ) );
		// a person who may open the chat app (when the app registry is loaded it checks that too)
		$GLOBALS['zdz_test_user_meta'][9]['zdz_allowed_apps'] = ZDZ_Ask_Context::chat_apps();
		$this->assertTrue( ZDZ_Ask_Context::allowed() );
		$this->assertFalse( ZDZ_Ask_Context::viewer_sees_all( 0 ), 'no user: the strict path' );
		$this->assertSame( array( 'sales-analytics' ), ZDZ_Ask_Context::chat_apps() );
	}

	public function test_ask_context_hides_details_before_anything_leaves(): void {
		$text = "Customer: Sam Example\nPhone 555-555-0183\nGate code 4821\nJob at 1450 Oak St\nsam@example.com\nhttps://example.com/x";
		$out  = ZDZ_Ask_Context::prepare( 'jobs', 'Jobs', '', 'screen', $text, array( 'Pressed: Send' ), array(), array(), true );
		foreach ( array( 'Sam Example', '555-0183', '4821', '1450 Oak St', 'sam@example.com', 'example.com/x' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $out['text'], "'$gone' was shared" );
		}
		$this->assertSame( 0, strpos( $out['text'], ZDZ_Ask_Context::FENCE_HEAD ) );
		$this->assertStringEndsWithFence( $out['text'] );
		$this->assertArrayHasKey( 'phone numbers', $out['hidden'] );
		$this->assertArrayHasKey( 'access codes', $out['hidden'] );
		$this->assertStringContainsString( 'Name 1', $out['text'], 'the fail-closed path labels names, not customers' );
	}

	public function test_ask_context_known_names_become_customers_and_team_stays(): void {
		$out = ZDZ_Ask_Context::prepare( 'jobs', 'Jobs', '', 'screen', 'Robin Casey met sam example, then Example signed.', array(), array( 'sam example' ), array( 'robin casey' ), false );
		$this->assertStringContainsString( 'Robin Casey', $out['text'] );
		$this->assertStringNotContainsString( 'sam example', $out['text'] );
		$this->assertStringContainsString( 'Customer 1', $out['text'] );
	}

	public function test_ask_context_places_ship_empty_and_a_business_fills_them(): void {
		$this->assertSame( array(), ZDZ_Ask_Context::place_names() );
		$t = 'Jobs in Lake Example this week';
		$this->assertStringNotContainsString( 'Lake Example', ZDZ_Ask_Context::prepare( 'a', 'A', '', 'screen', $t, array(), array(), array(), true )['text'] );
		$GLOBALS['zdz_test_options'][ ZDZ_Ask_Context::PLACES_OPT ] = array( 'Lake Example' );
		$this->assertSame( array( 'lake example' ), ZDZ_Ask_Context::place_names() );
		$this->assertStringContainsString( 'Lake Example', ZDZ_Ask_Context::prepare( 'a', 'A', '', 'screen', $t, array(), array(), array(), true )['text'] );
	}

	public function test_ask_context_replaces_a_provider_fence_and_rescrub_keeps_its_own(): void {
		$in  = ZDZ_Ask_Context::FENCE_START . " from a chart\nTotal 12\n" . ZDZ_Ask_Context::FENCE_END . "\n";
		$this->assertSame( "Total 12\n", ZDZ_Ask_Context::strip_fence( $in ) );
		$block = ZDZ_Ask_Context::prepare( 'charts', 'Charts', '', 'provider', 'Total 12', array(), array(), array(), false )['text'];
		$again = ZDZ_Ask_Context::rescrub( $block . "\nCall Sam Example at 555-555-0199", array(), array(), true );
		$this->assertSame( 0, strpos( $again['text'], ZDZ_Ask_Context::FENCE_HEAD ) );
		$this->assertStringNotContainsString( '555-0199', $again['text'] );
		$this->assertStringNotContainsString( 'Sam Example', $again['text'] );
	}

	private function assertStringEndsWithFence( string $t ): void {
		$this->assertSame( ZDZ_Ask_Context::FENCE_END, substr( $t, -strlen( ZDZ_Ask_Context::FENCE_END ) ) );
	}
}
