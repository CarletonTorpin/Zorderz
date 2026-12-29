<?php
/**
 * A library document in an answer of the chat has its title and its address, for the person. When that answer goes back to the
 * model with the next question it is a number again (ZANA_Vault_Links::numbers_only()): a title, and the address made of it, can
 * hold a customer's name.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz-apps/class-loader.php';
foreach ( array( 'vault-links', 'llm-client', 'turn-planner', 'digest' ) as $zdz_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-' . $zdz_f . '.php';
}

final class AssistantVaultNumbersTest extends TestCase {

	private const DOCS = array(
		'letter-to-morgan-example' => array( 'id' => 12, 'slug' => 'letter-to-morgan-example', 'title' => 'Letter to Morgan Example' ),
		'price-list'               => array( 'id' => 13, 'slug' => 'price-list', 'title' => 'Price List' ),
		'warranty-for-josé'        => array( 'id' => 14, 'slug' => 'warranty', 'title' => 'Warranty for José (Example Homes) & "Partner"' ),
	);

	protected function setUp(): void {
		ZANA_Vault_Links::forget();
		ZANA_Vault_Links::$base     = 'https://app.example.com';
		ZANA_Vault_Links::$hosts    = array( 'app.example.com' );
		ZANA_Vault_Links::$resolver = static function ( $kind, $key, $uid ) {
			foreach ( self::DOCS as $d ) {
				if ( ( 'slug' === $kind && $d['slug'] === $key ) || ( 'id' === $kind && (string) $d['id'] === $key ) ) {
					return $d + array( 'visibility' => 'staff' );
				}
			}
			return 'slug_like' === $kind ? array() : null;
		};
	}

	protected function tearDown(): void {
		ZANA_Vault_Links::$base = ZANA_Vault_Links::$hosts = ZANA_Vault_Links::$resolver = ZANA_Vault_Links::$recipient = ZANA_Vault_Links::$access = null;
		ZANA_Vault_Links::forget();
	}

	public function test_what_was_linked_for_the_person_goes_back_as_the_model_wrote_it(): void {
		$wrote = 'It is in [VAULT-12], and the prices are in [VAULT-13].';
		$read  = ZANA_Vault_Links::apply( $wrote, 7 )['text'];
		$this->assertStringContainsString( '[Letter to Morgan Example](https://app.example.com/vault/letter-to-morgan-example)', $read );
		$this->assertSame( $wrote, ZANA_Vault_Links::numbers_only( $read ) );
		$this->assertSame( $read, ZANA_Vault_Links::apply( ZANA_Vault_Links::numbers_only( $read ), 7 )['text'], 'and can be linked again' );
	}

	/** @return array<string,array{0:string,1:string}> */
	public function writings(): array {
		$u = 'https://app.example.com/vault/letter-to-morgan-example';
		return array(
			'a bare address'                  => array( "See $u.", 'See [VAULT-12]' ),
			'without https'                   => array( 'See app.example.com/vault/letter-to-morgan-example now', 'See [VAULT-12] now' ),
			'the path alone'                  => array( 'See /vault/letter-to-morgan-example now', 'See [VAULT-12] now' ),
			'an HTML link'                    => array( "<a class=\"x\" href=\"$u\">Letter to Morgan Example</a>", '[VAULT-12]' ),
			'as JSON'                         => array( '{"link":"https:\/\/app.example.com\/vault\/letter-to-morgan-example"}', '{"link":"[VAULT-12]"}' ),
			'the title beside its address'    => array( "Letter to Morgan Example: $u", '[VAULT-12]: [VAULT-12]' ),
			'in bold, over two lines'         => array( "**Letter to\nMorgan Example** [open](<$u>)", '**[VAULT-12]** [VAULT-12]' ),
			'cut short'                       => array( "Letter to Morgan\u{2026} [open]($u \"Letter to Morgan Example\")", '[VAULT-12] [VAULT-12]' ),
			'brackets in the title'           => array( "[Letter [copy] to Morgan]($u)", '[VAULT-12]' ),
			'inside another address'          => array( 'https://app.example.com/?next=https%3A%2F%2Fapp.example.com%2Fvault%2Fletter-to-morgan-example', 'https://app.example.com/?next=[VAULT-12]' ),
			'on a copy of the site'           => array( 'https://test.example.com/vault/letter-to-morgan-example', '[VAULT-12]' ),
			'one that is not known'           => array( '[Letter to Robin](https://app.example.com/vault/letter-to-robin)', '(a library document)' ),
			'a link for somebody outside'     => array( 'https://app.example.com/vault/l/abc123/file?dl=1', '(a library page)' ),
			'letters with marks, signs'       => array( "Warranty for Jos\u{00E9} (Example Homes) &amp; \"Partner\" https://app.example.com/vault/warranty", '[VAULT-14]" [VAULT-14]' ),
			'a short title in a sentence'     => array( 'The price, list by list: [Price List](https://app.example.com/vault/price-list)', 'The price, list by list: [VAULT-13]' ),
		);
	}

	/** @dataProvider writings */
	public function test_however_it_is_written( string $text, string $want ): void {
		$got = ZANA_Vault_Links::numbers_only( $text );
		$this->assertStringContainsString( $want, $got );
		$this->assertDoesNotMatchRegularExpression( '/morgan|robin|jos(?:e|\x{e9})|abc123/iu', $got );
	}

	public function test_other_texts_are_left_as_they_are(): void {
		foreach ( array( 'What did we sell in May?', 'Open https://www.example.com/vaulting/horses', 'https://other.example.org/vault/their-own-page', "Half a letter: \xE2\x82 and no link", '[VAULT-12]', '' ) as $t ) {
			$this->assertSame( $t, ZANA_Vault_Links::numbers_only( $t ) );
		}
		$this->assertSame( 'Letter to Morgan Example, see [VAULT-12]', ZANA_Vault_Links::numbers_only( 'Letter to Morgan Example, see /vault/letter-to-morgan-example', false ), 'in the data of a question the words stay: they go through the site\'s coder' );
	}

	public function test_the_line_under_a_draft_names_the_document_to_the_person_only(): void {
		ZANA_Vault_Links::$recipient = static function ( $who ) { return array( 'uid' => 8, 'name' => 'Jordan', 'kind' => 'dm' ); };
		ZANA_Vault_Links::$access    = static function ( $who, $doc ) { return '(it is admin-only in the library)'; };
		$read = ZANA_Vault_Links::apply( '[ZANA_DM_DRAFT:@jordan]Read [VAULT-12][/ZANA_DM_DRAFT]', 7 )['text'];
		$this->assertStringContainsString( 'open "Letter to Morgan Example"', $read );
		$back = ZANA_Vault_Links::numbers_only( $read );
		$this->assertStringContainsString( '[ZANA_DM_DRAFT:@jordan]Read [VAULT-12][/ZANA_DM_DRAFT]', $back );
		$this->assertStringContainsString( 'be able to open a library document in it.', $back );
		$this->assertStringNotContainsString( 'Morgan', $back );
	}

	public function test_every_road_to_the_model_goes_through_it(): void {
		$answer = 'It is in [Letter to Morgan Example](https://app.example.com/vault/letter-to-morgan-example).';
		$data   = "LIBRARY\n  Link: https://app.example.com/vault/letter-to-morgan-example (or write [VAULT-12])";
		list( $system, $msgs ) = ZANA_LLM_Client::to_router( array(
			array( 'role' => 'system', 'content' => $data ),
			array( 'role' => 'user', 'content' => 'Where is it?' ),
			array( 'role' => 'assistant', 'content' => $answer ),
			array( 'role' => 'user', 'content' => array( array( 'type' => 'text', 'text' => 'And who may open it?' ) ) ),
		) );
		$this->assertSame( "LIBRARY\n  Link: [VAULT-12] (or write [VAULT-12])", $system );
		$this->assertSame( array( 'Where is it?', 'It is in [VAULT-12].', 'And who may open it?' ), array_column( $msgs, 'content' ) );
		$plan = ZANA_Turn_Planner::messages( 'And now?', array( array( 'role' => 'assistant', 'content' => $answer ) ) );
		$this->assertSame( array( 'It is in [VAULT-12].', 'And now?' ), array_column( $plan, 'content' ), 'the planner' );
		$pairs = ZANA_Digest::pairs( array( array( 'role' => 'user', 'body' => 'Where is it?' ), array( 'role' => 'assistant', 'body' => str_repeat( 'Words. ', 32 ) . $answer ) ) );
		$this->assertDoesNotMatchRegularExpression( '/Morgan|Letter/', $pairs[0]['a'], 'the email about a day of chats, also where the answer is cut' );
	}
}
