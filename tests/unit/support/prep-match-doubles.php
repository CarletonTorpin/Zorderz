<?php
/**
 * What the tests of Prep's job check share: a shop with a few kinds of piece, and notes and documents to hold a job
 * against. Builds on prep-internal-doubles.php (the same tables, the same six accounts).
 *
 * The kinds, all made up:
 *
 *   side    Side panel    a standard size, 12 x 12, for a line with no size
 *   base    Base panel    a standard size, 20 x 10
 *   top     Table top     always cut from its blank: 40 x 20, or the measured size made 5 inches wider and longer ("desk top" too)
 *   shelf   Shelf         has to be measured: never added by code
 *
 * @package Zorderz\Tests
 */

// The headings Prep shares with the Estimates app and the CRM, as app.php defines them.
defined( 'ZPREP_CONTRACT_MEAS_MARKER' ) || define( 'ZPREP_CONTRACT_MEAS_MARKER', 'ZDZ Measurements' );
defined( 'ZPREP_CONTRACT_MEAS_MARKER2' ) || define( 'ZPREP_CONTRACT_MEAS_MARKER2', 'FULL MEASUREMENTS' );
defined( 'ZPREP_CONTRACT_CUT_COMPLETE' ) || define( 'ZPREP_CONTRACT_CUT_COMPLETE', "=== Zorderz Prep \u{2014} Cut Plan Complete v1 ===" );
defined( 'ZPREP_CONTRACT_SIGNATURE' ) || define( 'ZPREP_CONTRACT_SIGNATURE', 'Zorderz Prep' );

require_once __DIR__ . '/prep-internal-doubles.php';

foreach ( array( 'notes', 'kinds', 'match', 'match-store', 'match-notices', 'match-desk', 'match-admin', 'billing', 'billing-chain', 'install-date', 'install-fallback', 'plan-preview' ) as $zprepmatch_file ) {
	require_once dirname( __DIR__, 3 ) . '/zorderz-apps/apps/prep/includes/class-zprep-' . $zprepmatch_file . '.php';
}
unset( $zprepmatch_file );

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
}
if ( ! function_exists( 'remove_filter' ) ) {
	function remove_filter( ...$a ) { return true; }
}

if ( ! class_exists( 'ZPrepMatch_Crm' ) ) {
	/** A CRM that has these leads (id => notes), and keeps what it was asked. */
	class ZPrepMatch_Crm {
		public $leads;
		public $asked = array(); // estimate numbers searched for
		public $got   = array(); // leads opened by id
		public $ready = true;
		public function __construct( array $leads = array() ) { $this->leads = $leads; }
		public function is_ready(): bool { return $this->ready; }
		public function get_lead_by_id( int $id ): ?array {
			$this->got[] = $id;
			return isset( $this->leads[ $id ] ) ? array( 'id' => $id, 'notes' => $this->leads[ $id ] ) : null;
		}
		public function find_lead_by_estimate_number( string $number, float $until = 0.0 ): ?array {
			$this->asked[] = $number;
			foreach ( $this->leads as $id => $notes ) {
				if ( ZPREP_Notes::block_number( ZPREP_Notes::pick_block( $notes ) ) === $number ) {
					return array( 'id' => $id, 'notes' => $notes );
				}
			}
			return null;
		}
	}
}

if ( ! class_exists( 'ZPrepMatch_Case' ) ) {
	abstract class ZPrepMatch_Case extends ZPrepIo_Case {

		/** When the made-up measurements were written, and a day in seconds. */
		const MEASURED = '2026-11-10T16:00:00Z';
		const DAY      = 86400;

		protected function setUp(): void {
			parent::setUp();
			ZPREP_Kinds::flush();
			ZPREP_Match_Store::$delta = array( $this->db, 'delta' );
		}

		protected function tearDown(): void {
			parent::tearDown();
			ZPREP_Kinds::flush();
			ZPREP_Match_Store::$delta = null;
			ZPREP_Match_Desk::$lists  = null;
			ZPREP_Match_Desk::$reader = null;
			ZPREP_Match::$reader      = null;
		}

		/** Switch the check on, with these settings over its defaults. */
		protected function check_on( array $set = array() ): void {
			$GLOBALS['zdz_test_options'][ ZPREP_Match::OPT ] = array_merge( array( 'on' => true ), $set );
		}

		protected function spare_sheet(): void {
			$GLOBALS['zdz_test_options'][ ZPREP_Kinds::SHEET_OPT ] = array( 'w' => 40, 'h' => 24, 'label' => 'Spare sheet' );
		}

		/** A billing document's lines: these pieces, among the lines every document has. */
		protected static function lines( array $pieces ): array {
			$out = array(
				array( 'name' => 'Location', 'description' => '1 Example St, Springfield', 'qty' => 1 ),
				array( 'name' => 'Side panel installation', 'description' => 'Two people, one day', 'qty' => 1 ),
			);
			foreach ( $pieces as $name => $qty ) {
				$out[] = array( 'name' => $name, 'description' => 'Grey, cut to fit', 'qty' => $qty );
			}
			return $out;
		}

		/** A row of the approved-estimates list, as Prep keeps one. */
		protected static function est_row( string $number, string $id, array $pieces, array $over = array() ): array {
			return array_merge( array( 'estimate_number' => $number, 'estimate_id' => $id, 'customer_name' => 'Example Co', 'created_at' => '2026-11-01', 'updated' => '2026-11-10 16:00:00', 'invoice_statuses' => array(), 'pieces' => ZPREP_Match::tally_lines( self::lines( $pieces ) ) ), $over );
		}

		/** A row of the recent-invoices list. */
		protected static function inv_row( string $number, string $estimate_id, array $pieces, array $over = array() ): array {
			return array_merge( array( 'invoice_number' => $number, 'estimateid' => $estimate_id, 'customer_name' => 'Example Co', 'created_at' => '2026-11-10', 'updated' => '2026-11-10 17:00:00', 'pieces' => ZPREP_Match::tally_lines( self::lines( $pieces ) ) ), $over );
		}

		/** The bill's side of estimate 1001, with or without an invoice (number 5001); null: that document is not among those read. */
		protected static function bill( ?array $est, ?array $inv = null, array $seen = array(), array $dates = array() ): array {
			$ix  = ZPREP_Match::index_lists(
				null !== $est ? array( self::est_row( '1001', '77', $est ) ) : array(),
				null !== $inv ? array( self::inv_row( '5001', '77', $inv ) ) : array()
			);
			// An invoice whose estimate is not in the list is known by its own card.
			$doc = ZPREP_Match::doc_side( null === $est ? array( 'estimate_number' => '5001', 'billing_source' => 'invoice' ) : array( 'estimate_number' => '1001' ), $ix );
			if ( $seen ) {
				$doc['seen'] = $seen;
			}
			$doc['dates'] = array_merge( $doc['dates'], $dates );
			return $doc;
		}

		/** A block of estimate 1001 with these pieces, each on one line with a size: words => how many. */
		protected static function measured( array $pieces, string $estimate = '1001', array $stamps = array( 'written' => self::MEASURED ) ): string {
			$rows = array();
			foreach ( $pieces as $words => $qty ) {
				$rows[] = array( $words, $qty, '12x24' );
			}
			return self::block( $estimate, $rows, $stamps );
		}

		/** A queue card from the CRM, with its notes' side as the CRM adapter puts it there. */
		protected static function card( string $estimate, int $lead, array $notes, array $over = array() ): array {
			return array_merge( array( 'lead_id' => $lead, 'customer' => 'Example Co', 'estimate_number' => $estimate, 'cut_count' => 0, 'match_c' => ZPREP_Match::lead_side( $notes ) ), $over );
		}

		/** Prep's CRM adapter over this client (null: no CRM is connected). */
		protected static function crm( $client = null ): ZPREP_Crm {
			$crm  = ( new ReflectionClass( 'ZPREP_Crm' ) )->newInstanceWithoutConstructor();
			$core = new ReflectionProperty( 'ZPREP_Crm', 'core' );
			$core->setAccessible( true );
			$core->setValue( $crm, $client );
			return $crm;
		}

		/** Give the shop its four kinds. */
		protected function kinds(): void {
			$GLOBALS['zdz_test_options'][ ZPREP_Kinds::OPT ] = array_values( ZPREP_Kinds::clean_kinds( array(
				array( 'key' => 'side', 'label' => 'Side panel', 'words' => array( 'side panel' ), 'blank' => array( 'w' => 12, 'h' => 12 ) ),
				array( 'key' => 'base', 'label' => 'Base panel', 'words' => array( 'base panel' ), 'blank' => array( 'w' => 20, 'h' => 10 ) ),
				array( 'key' => 'top', 'label' => 'Table top', 'words' => array( 'table top', 'desk top' ), 'blank' => array( 'w' => 40, 'h' => 20 ), 'extra' => 5 ),
				array( 'key' => 'shelf', 'label' => 'Shelf', 'words' => array( 'shelf' ), 'needs_size' => true ),
			) ) );
		}

		/** One row of a measurement note: "1. Side panel [12" x 24"] × 3". */
		protected static function row( int $n, string $words, int $qty, string $size = '' ): string {
			return $n . '. ' . $words . ( '' !== $size ? ' [' . preg_replace( '/^(\S+)x(\S+)$/', '$1" x $2"', $size ) . ']' : '' ) . " \u{00D7} " . $qty;
		}

		/** A measurement block. $rows: [ words, qty, size ]. $stamps: 'added', 'written'. */
		protected static function block( string $estimate, array $rows, array $stamps = array() ): string {
			$added = isset( $stamps['added'] );
			$out   = array( '=== ZDZ Measurements - FULL MEASUREMENTS' . ( $added ? ' - MEASUREMENTS ADDED' : '' ) . ' ===', 'Customer: Example Co' );
			if ( '' !== $estimate ) {
				$out[] = 'Estimate #: ' . $estimate;
			}
			if ( $added ) {
				$out[] = 'Measurements added: ' . $stamps['added'] . ' by AB';
			}
			if ( isset( $stamps['written'] ) ) {
				$out[] = 'Note written: ' . $stamps['written'];
			}
			$out[] = '';
			foreach ( array_values( $rows ) as $i => $r ) {
				$out[] = self::row( $i + 1, $r[0], $r[1], $r[2] ?? '' );
			}
			return implode( "\n", $out );
		}

		/** A note of a change saved in the Estimates app. */
		protected static function saved_change( array $lines, array $stamps = array(), string $heading = 'CHANGES SAVED' ): string {
			$out = array( '=== ZDZ Measurements - ' . $heading . ' ===' );
			foreach ( array( 'estimate' => 'Estimate #:', 'written' => 'Note written:', 'saved' => 'Change saved:' ) as $k => $label ) {
				if ( isset( $stamps[ $k ] ) ) {
					$out[] = $label . ' ' . $stamps[ $k ];
				}
			}
			return implode( "\n", array_merge( $out, $lines ) );
		}
	}
}
