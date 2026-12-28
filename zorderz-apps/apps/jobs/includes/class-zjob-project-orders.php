<?php
/**
 * ZJOB_Project_Orders — the material order on a Project, checked by two people, with a purchase-order number that
 * comes from the job.
 *
 *   estimate lines --fill()-----> ORDER (units, parts, notes, what it is for)   <-- the seller side edits / confirms
 *                                        |                                     <-- the operator side edits / confirms
 *                                        |  each confirmation is a SNAPSHOT of the record at that revision (and PO)
 *                                        v
 *                      compare(seller snapshot, operator snapshot) -> the differences, in words
 *                                        v
 *                      Ordered (who placed it, how, when) — the operator side only, on the record it confirmed
 *
 * IT IS FILLED IN FROM THE ESTIMATE, AND NEVER GUESSES. Which lines a form takes, where each of its fields' value is from
 * and how a size is written is the form's own data (ZJOB_Order_Fill, which also says what was left out and why). Each value
 * is marked with where it is from until somebody changes it.
 *
 * BESIDE THE ORDER: what to check before confirming, each to tick or answer (ZJOB_Order_Checks); what the supplier charges,
 * for whoever may see it (ZJOB_Order_Costs); and the notices to the people an order waits for (ZJOB_Order_Notices).
 *
 * THE FORMS are the business's: each supplier's order form (its fields, and where each goes on the supplier's own
 * paper) is a mapping the business supplies (option zjob_order_forms, written from its Identity Pack or the Jobs
 * settings' form upload, or the filter `zjob_order_forms`). Core ships one neutral form, "Materials list" (item,
 * quantity, size, colour, note) with a neutral sample blank, so the feature works before any supplier is configured.
 * Printing an order on a form's paper is ZJOB_Order_Paper.
 *
 * WHO (worked out each time; nothing is stored as a permission):
 *   seller side    anyone tied to the work (the Projects visibility rule's `related`) and administrators;
 *   operator side  the people an administrator named as the ones who check and order materials (option
 *                  zjob_order_operators) and administrators. Until somebody is named, only administrators.
 *   An operator may sign off an order that is their own (their sale, they started it, or they confirmed it as sold) only
 *   when an administrator has said so for them ("orders own sales without a second check"); otherwise another operator or
 *   an administrator signs it off. Nor does one person stand for both sides of an order as it is now, but for such an
 *   operator and an administrator. Once it is signed off, anyone on the operator side marks it ordered.
 *   A side acts on the Projects it may open. Never the shared device. Anyone else who may see the Project sees the order,
 *   read-only.
 *   COSTS from the price book go to whoever ZDZ_Price_Book::cost_visible() allows (the admin rung) and, where the business
 *   says so (option zjob_order_rules, operators_see_costs), to the operator side.
 *
 * PURCHASE ORDERS. An order's number is made by po_of(), never typed; how it is written is the business's setting
 * (Materials desk, or its Identity Pack). Where the supplier requires a number (every supplier, unless the business
 * says otherwise) an order without one stays a draft. An order for no customer needs an approver's yes first.
 *
 * THE GO SIGN. Placing an order (Mark ordered, the supplier's form) also waits for the customer's agreement
 * (ZJOB_Order_Gate). Starting, saving, confirming and discarding stay open, so an order can be ready the moment it may go.
 *
 * WHAT SHOWS FIRST. An opened Project shows its order forms straight away only where what was sold calls for a
 * supplier's order (sold_needs_order(): the kinds of work the business orders materials for, the list My next's
 * "order" step reads too). On any other job the panel is one line that opens the same forms. This is what the screen
 * shows first and nothing else: no handler asks it, and an order can be started on any Project.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zjob-order-fill.php';
require_once __DIR__ . '/class-zjob-order-checks.php';
require_once __DIR__ . '/class-zjob-order-costs.php';
require_once __DIR__ . '/class-zjob-order-notices.php';

class ZJOB_Project_Orders {

	const OPT_READY     = 'zjob_orders_ready';
	const OPT_OPERATORS = 'zjob_order_operators';
	const OPT_PO        = 'zjob_order_po';
	const OPT_FORMS     = 'zjob_order_forms';
	const OPT_RULES     = 'zjob_order_rules';

	/** The shape of the table, kept in OPT_READY: a higher number here makes the next request bring the table up to it. */
	const SCHEMA = 2;

	const SIDE_SELLER   = 'seller';
	const SIDE_OPERATOR = 'operator';

	const ST_OPEN      = 'open';
	const ST_ORDERED   = 'ordered';
	const ST_DISCARDED = 'discarded';

	/** Shop-stock orders hang from no customer job: this project id. */
	const STOCK_PROJECT = 'stock';

	const MAX_ORDERS_PER_PROJECT = 12;
	const MAX_ROWS               = 40;   // lines on one order, where its form does not say
	const MOST_ROWS              = 200;  // and the most a form may say
	const MAX_OPEN_STOCK         = 20;

	/** How long the desk shows a shop-stock order after it was ordered. */
	const STOCK_DAYS = 120;

	/** How an order was placed (kept apart from the PO, which only says which job). */
	const VIA = array( 'counter', 'phone', 'email', 'form' );

	/** What an order is for. The last one belongs to earlier work, and names that job (orig_project()). */
	const KINDS = array( 'new', 'addon', 'warranty' );

	/** The prefix and the word for shop stock until the business sets its own. */
	const PO_PREFIX_DEFAULT = 'PO';
	const PO_STOCK_DEFAULT  = 'STOCK';

	/** Core's catch-all job kind (zjob_components()): a job filed under it names no kind of work. */
	const KIND_CATCH_ALL = 'other';

	private static $memo = array();

	public static function init(): void {
		add_action( 'wp_ajax_zjob_order_act', array( __CLASS__, 'ajax_act' ) );
		// No _nopriv variant.
		add_filter( 'zjob_projects_words', array( __CLASS__, 'screen_words' ) );
		ZJOB_Order_Notices::init();
	}

	/** The words of the order panel (assets/js/project-orders.js), in the person's language. @param mixed $words */
	public static function screen_words( $words ): array {
		return ( is_array( $words ) ? $words : array() ) + array(
			'dskAmount' => __( 'Amount', 'zorderz' ),
			'dskApprovers' => __( 'Approves shop-stock requests', 'zorderz' ),
			'dskBill' => __( 'Bill to', 'zorderz' ),
			/* translators: %s: 1 to 5 */
			'dskBillLine' => __( 'Bill to, line %s', 'zorderz' ),
			'dskByHand' => __( 'matched by hand', 'zorderz' ),
			'dskByPo' => __( 'matched by its PO', 'zorderz' ),
			'dskCode' => __( 'Project code', 'zorderz' ),
			/* translators: %s: a purchase order number */
			'dskExample' => __( 'An invoice numbered 01234 gives %s.', 'zorderz' ),
			'dskFailed' => __( 'The desk could not be loaded.', 'zorderz' ),
			'dskFromProfile' => __( 'Not saved yet: these come from the business profile until someone saves them.', 'zorderz' ),
			'dskHow' => __( 'How you know', 'zorderz' ),
			'dskInvDate' => __( 'Invoice date', 'zorderz' ),
			'dskInvNo' => __( 'Invoice number', 'zorderz' ),
			'dskInvPo' => __( 'PO printed on it', 'zorderz' ),
			'dskInvoices' => __( 'Supplier invoices', 'zorderz' ),
			'dskMatch' => __( 'Match', 'zorderz' ),
			'dskNoInvoices' => __( 'No supplier invoices recorded yet.', 'zorderz' ),
			'dskNobody' => __( 'With nobody named, administrators do each of these.', 'zorderz' ),
			'dskNone' => __( 'none', 'zorderz' ),
			'dskNotMatched' => __( 'Not matched.', 'zorderz' ),
			'dskOurs' => __( 'Our details on supplier forms', 'zorderz' ),
			/* translators: %s: a purchase order number */
			'dskPo' => __( 'PO %s', 'zorderz' ),
			'dskPoNumbers' => __( 'Purchase order numbers', 'zorderz' ),
			'dskPrefix' => __( 'Prefix', 'zorderz' ),
			'dskRecord' => __( 'Record', 'zorderz' ),
			'dskSame' => __( 'Bill to is the same as ship to', 'zorderz' ),
			'dskSave' => __( 'Save', 'zorderz' ),
			'dskSaveOurs' => __( 'Save our details', 'zorderz' ),
			'dskSelfOk' => __( 'May sign off their own sales', 'zorderz' ),
			'dskSep' => __( 'Separator', 'zorderz' ),
			'dskShip' => __( 'Ship to', 'zorderz' ),
			/* translators: %s: 1 to 5 */
			'dskShipLine' => __( 'Ship to, line %s', 'zorderz' ),
			'dskStockWord' => __( 'Shop stock word', 'zorderz' ),
			'dskSupplier' => __( 'Supplier', 'zorderz' ),
			'dskWho' => __( 'Who checks and orders materials', 'zorderz' ),
			'dskZeros' => __( 'Drop leading zeros', 'zorderz' ),
			'ordAddLine' => __( 'Add a line', 'zorderz' ),
			'ordAddPart' => __( 'Add a part', 'zorderz' ),
			'ordAgree' => __( 'Both sides confirmed the same order.', 'zorderz' ),
			'ordAllChecked' => __( 'All checked', 'zorderz' ),
			/* translators: 1: how many, 2: an order form's name */
			'ordAlso' => __( 'On the open order "%2$s" too: %1$s of these lines. Do not order them twice.', 'zorderz' ),
			/* translators: 1: how many, 2: an order form's name */
			'ordAlsoOrdered' => __( 'Ordered already, on the order "%2$s": %1$s of these lines. Do not order them twice.', 'zorderz' ),
			'ordAnswer' => __( 'Your answer', 'zorderz' ),
			'ordAnswerHint' => __( 'A word to whoever asked (needed to decline)', 'zorderz' ),
			'ordAnswerIt' => __( 'Answer it', 'zorderz' ),
			/* translators: %s: the answer */
			'ordAnswered' => __( 'Answer: %s', 'zorderz' ),
			'ordApprove' => __( 'Approve', 'zorderz' ),
			'ordApproved' => __( 'Approved', 'zorderz' ),
			'ordAsChecked' => __( 'as checked', 'zorderz' ),
			'ordAsSold' => __( 'as sold', 'zorderz' ),
			'ordAskStock' => __( 'Ask for stock', 'zorderz' ),
			/* translators: %s: a first name */
			'ordAskedBy' => __( 'Asked for by %s:', 'zorderz' ),
			'ordBlank' => __( 'blank', 'zorderz' ),
			/* translators: %s: people's names */
			'ordBlind' => __( 'These people cannot open other people\'s projects yet, so they would not see the orders: %s. Give them "Every project\'s basic info" on their account.', 'zorderz' ),
			'ordCancel' => __( 'Cancel', 'zorderz' ),
			'ordCancelSure' => __( 'Yes, drop what I typed', 'zorderz' ),
			'ordChanged' => __( 'It was changed after it was approved, so it needs a yes again.', 'zorderz' ),
			'ordCheck' => __( 'Check before you confirm', 'zorderz' ),
			'ordChecked' => __( 'Checked', 'zorderz' ),
			'ordClose' => __( 'Close', 'zorderz' ),
			/* translators: %s: "as sold", "as checked" or both */
			'ordConfirm' => __( 'Confirm: %s', 'zorderz' ),
			/* translators: %s: "as sold", "as checked" or both */
			'ordConfirmed' => __( 'Confirmed: %s.', 'zorderz' ),
			/* translators: %s: an amount */
			'ordCost' => __( 'What the supplier charges: %s', 'zorderz' ),
			/* translators: %s: how many lines */
			'ordCostMissing' => __( '%s without a cost in the price book', 'zorderz' ),
			'ordCounter' => __( 'Show at the counter', 'zorderz' ),
			'ordCounterDone' => __( 'Done', 'zorderz' ),
			'ordCounterTitle' => __( 'PO for the counter', 'zorderz' ),
			'ordDate' => __( 'Date on the form', 'zorderz' ),
			'ordDecline' => __( 'Decline', 'zorderz' ),
			'ordDiffer' => __( 'The two confirmations differ:', 'zorderz' ),
			'ordDiscard' => __( 'Discard', 'zorderz' ),
			'ordDiscardSure' => __( 'Yes, discard this order', 'zorderz' ),
			'ordDone' => __( 'Checked', 'zorderz' ),
			'ordDraft' => __( 'Draft, no PO', 'zorderz' ),
			/* translators: %s: a file's name */
			'ordDrafted' => __( 'The email is in your Drafts folder, with %s on it. Nothing was sent: read it and send it from your mailbox.', 'zorderz' ),
			'ordDrafting' => __( 'Making the draft…', 'zorderz' ),
			/* translators: %s: an amount */
			'ordEach' => __( '%s each', 'zorderz' ),
			'ordEdit' => __( 'Edit', 'zorderz' ),
			'ordEmail' => __( 'Email', 'zorderz' ),
			'ordEmpty' => __( 'Nothing on it yet.', 'zorderz' ),
			'ordExcel' => __( 'Excel file', 'zorderz' ),
			'ordFailed' => __( 'That did not work. Try again.', 'zorderz' ),
			'ordFilling' => __( 'Filling the form…', 'zorderz' ),
			'ordFind' => __( 'Find', 'zorderz' ),
			'ordFor' => __( 'For', 'zorderz' ),
			'ordForm' => __( 'Supplier\'s form', 'zorderz' ),
			'ordHow' => __( 'How', 'zorderz' ),
			'ordIsDraft' => __( 'The form is marked DRAFT: the order is not confirmed as it stands now.', 'zorderz' ),
			'ordIsOpen' => __( 'It is open again.', 'zorderz' ),
			'ordIsOrdered' => __( 'Marked ordered.', 'zorderz' ),
			'ordJobPo' => __( 'This job\'s PO:', 'zorderz' ),
			'ordLeftOut' => __( 'Left out:', 'zorderz' ),
			'ordLegend' => __( 'Dashed boxes were filled in from the estimate. Check them.', 'zorderz' ),
			'ordLine' => __( 'Line', 'zorderz' ),
			'ordLines' => __( 'Lines', 'zorderz' ),
			'ordMark' => __( 'Mark ordered', 'zorderz' ),
			'ordMe' => __( 'Me', 'zorderz' ),
			'ordMine' => __( 'Keep mine and save it over theirs', 'zorderz' ),
			'ordNext' => __( 'Next:', 'zorderz' ),
			'ordNo' => __( 'Declined.', 'zorderz' ),
			'ordNoCost' => __( 'no cost in the price book', 'zorderz' ),
			'ordNoForm' => __( 'The form could not be filled.', 'zorderz' ),
			/* translators: %s: a first name */
			'ordNotTheirs' => __( 'not in what %s confirmed', 'zorderz' ),
			'ordNotes' => __( 'Notes for the supplier', 'zorderz' ),
			/* translators: 1: how many are open, 2: all of them */
			'ordOf' => __( '%1$s of %2$s', 'zorderz' ),
			'ordOn' => __( 'On', 'zorderz' ),
			'ordOpen' => __( 'Open', 'zorderz' ),
			'ordOpenDraft' => __( 'Open the draft', 'zorderz' ),
			/* translators: %s: a file's name */
			'ordOpenFile' => __( 'Open %s', 'zorderz' ),
			'ordOpenMail' => __( 'Open in Mail', 'zorderz' ),
			'ordOrdered' => __( 'Ordered', 'zorderz' ),
			/* translators: %s: a project code */
			'ordOrig' => __( 'A warranty or service order goes out on the original job\'s PO. This one names %s.', 'zorderz' ),
			'ordOrigFind' => __( 'The original job: its code, its customer, or its address', 'zorderz' ),
			'ordOrigHint' => __( 'Code, customer, or address', 'zorderz' ),
			'ordOrigNo' => __( 'No job like that whose orders you may work on.', 'zorderz' ),
			'ordOrigNone' => __( 'A warranty or service order goes out on the original job\'s PO. If that is not this job, name it here.', 'zorderz' ),
			'ordOrigSave' => __( 'Save first, then name the original job.', 'zorderz' ),
			'ordOrigSet' => __( 'Saved.', 'zorderz' ),
			'ordOrigThis' => __( 'It is this job', 'zorderz' ),
			'ordOther' => __( 'The other side', 'zorderz' ),
			'ordOtherIn' => __( 'the other side', 'zorderz' ),
			/* translators: %s: how many lines */
			'ordOver' => __( '%s did not fit on one form. Start a second order for them.', 'zorderz' ),
			'ordPart' => __( 'Part', 'zorderz' ),
			'ordParts' => __( 'Parts', 'zorderz' ),
			'ordPdf' => __( 'PDF', 'zorderz' ),
			'ordPick' => __( 'Pick one', 'zorderz' ),
			'ordPickDay' => __( 'Pick the day it was ordered.', 'zorderz' ),
			'ordPickHow' => __( 'Pick how it was placed.', 'zorderz' ),
			'ordPlace' => __( 'Mark it ordered', 'zorderz' ),
			/* translators: %s: a purchase order number */
			'ordPlaceOn' => __( 'Mark it ordered on %s', 'zorderz' ),
			'ordPlacedBy' => __( 'Placed or picked up by', 'zorderz' ),
			'ordPoFor' => __( 'An order stays a draft until it has a PO, for:', 'zorderz' ),
			/* translators: %s: "Line 2" */
			'ordRemove' => __( 'Remove %s', 'zorderz' ),
			'ordSave' => __( 'Save', 'zorderz' ),
			'ordSaveAnswer' => __( 'Save the answer', 'zorderz' ),
			/* translators: %s: "as sold", "as checked" or both */
			'ordSaveConfirm' => __( 'Save and confirm: %s', 'zorderz' ),
			/* translators: %s: a file's name */
			'ordSaveFile' => __( 'Save %s', 'zorderz' ),
			'ordSaved' => __( 'Saved.', 'zorderz' ),
			'ordSaving' => __( 'Saving…', 'zorderz' ),
			'ordSayNo' => __( 'Say why it is declined: whoever asked for it reads that.', 'zorderz' ),
			'ordSayWhy' => __( 'Say why the shop needs this stock: the approver reads it.', 'zorderz' ),
			'ordSeeCosts' => __( 'They see what the supplier charges', 'zorderz' ),
			'ordSeveral' => __( 'several costs for this code', 'zorderz' ),
			'ordSold' => __( 'Sold', 'zorderz' ),
			'ordSomebody' => __( 'somebody', 'zorderz' ),
			'ordSrcDerived' => __( 'Worked out from the estimate', 'zorderz' ),
			'ordSrcEstimate' => __( 'From the estimate', 'zorderz' ),
			'ordSrcText' => __( 'Read from the estimate\'s words', 'zorderz' ),
			'ordStale' => __( 'Somebody else saved this order after you began. What you typed is still here.', 'zorderz' ),
			'ordStart' => __( 'Start an order', 'zorderz' ),
			/* translators: %s: a first name */
			'ordStartedBy' => __( 'started by %s', 'zorderz' ),
			'ordStockTitle' => __( 'Shop stock orders', 'zorderz' ),
			'ordTheirs' => __( 'Take theirs, drop mine', 'zorderz' ),
			'ordTitle' => __( 'Material orders', 'zorderz' ),
			/* translators: %s: how many */
			'ordTold' => __( '%s people were told.', 'zorderz' ),
			'ordToldOne' => __( 'One person was told.', 'zorderz' ),
			'ordUndo' => __( 'Undo', 'zorderz' ),
			'ordUndoOrdered' => __( 'Undo "Ordered"', 'zorderz' ),
			/* translators: %s: how many */
			'ordUsed' => __( 'Filled in from %s lines of the estimate.', 'zorderz' ),
			'ordUsedNone' => __( 'No line of the estimate belongs on this form. Add its lines yourself.', 'zorderz' ),
			'ordUsedOne' => __( 'Filled in from one line of the estimate.', 'zorderz' ),
			'ordWaits' => __( 'Waits for a yes', 'zorderz' ),
			'ordWhichForm' => __( 'Which form', 'zorderz' ),
			'ordWhy' => __( 'Why the shop needs it', 'zorderz' ),
			'ordYes' => __( 'Approved.', 'zorderz' ),
		);
	}

	public static function flush_memo(): void {
		self::$memo = array();
	}

	/* =====================================================================================================================
	 * SCHEMA
	 * ===================================================================================================================== */

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zjob_project_orders';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			project_id VARCHAR(40) NOT NULL DEFAULT '',
			form VARCHAR(64) NOT NULL DEFAULT '',
			status VARCHAR(16) NOT NULL DEFAULT 'open',
			body LONGTEXT NULL,
			rev INT(10) UNSIGNED NOT NULL DEFAULT 1,
			seller_ok TEXT NULL,
			operator_ok TEXT NULL,
			po VARCHAR(48) NOT NULL DEFAULT '',
			orig_project_id VARCHAR(40) NOT NULL DEFAULT '',
			approval TEXT NULL,
			placed_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			placed_via VARCHAR(16) NOT NULL DEFAULT '',
			ordered_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			ordered_at DATETIME NULL DEFAULT NULL,
			ordered_on DATE NULL DEFAULT NULL,
			checks_done LONGTEXT NULL,
			created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY project_id (project_id),
			KEY po (po),
			KEY status (status)
		) " . $wpdb->get_charset_collate() . ';' );
		update_option( self::OPT_READY, self::SCHEMA );
		unset( self::$memo['ready'] );
	}

	public static function ready(): bool {
		if ( ! isset( self::$memo['ready'] ) ) {
			self::$memo['ready'] = function_exists( 'get_option' ) && (int) get_option( self::OPT_READY, 0 ) >= 1;
		}
		return self::$memo['ready'];
	}

	/** Has the table everything this version keeps in it? */
	public static function up_to_date(): bool {
		return (int) get_option( self::OPT_READY, 0 ) >= self::SCHEMA;
	}

	/* =====================================================================================================================
	 * THE FORMS
	 * ===================================================================================================================== */

	/** The neutral form Core ships, printable on the neutral sample blank (ZJOB_Order_Paper::sample_paper()). */
	public static function core_form(): array {
		return array(
			'label'       => __( 'Materials list', 'zorderz' ),
			'supplier'    => '',
			'family'      => '',
			'all_lines'   => true,
			'unit_fields' => array(
				array( 'k' => 'item', 'label' => __( 'Item', 'zorderz' ), 'type' => 'text', 'options' => array(), 'required' => true ),
				array( 'k' => 'qty', 'label' => __( 'Quantity', 'zorderz' ), 'type' => 'number', 'options' => array(), 'required' => true ),
				array( 'k' => 'size', 'label' => __( 'Size', 'zorderz' ), 'type' => 'text', 'options' => array() ),
				array( 'k' => 'colour', 'label' => __( 'Color', 'zorderz' ), 'type' => 'text', 'options' => array() ),
				array( 'k' => 'note', 'label' => __( 'Note', 'zorderz' ), 'type' => 'text', 'options' => array() ),
			),
			'part_fields' => array(),
			'paper'       => class_exists( 'ZJOB_Order_Paper' ) ? ZJOB_Order_Paper::sample_paper() : null,
			'short'       => '',
			'email'       => '',
			'email_file'  => '',
			'cost'        => null,
		) + ZJOB_Order_Fill::clean_form_part( array() );
	}

	/** Shop stock has no customer job: the order hangs from this stand-in "Project". */
	public static function stock_project(): array {
		return array( 'id' => self::STOCK_PROJECT, 'is_stock' => true, 'human_code' => '', 'state' => 'open' );
	}

	/** key => form. The business's forms (validated) plus the Core form. */
	public static function forms(): array {
		if ( isset( self::$memo['forms'] ) ) {
			return self::$memo['forms'];
		}
		$raw = function_exists( 'get_option' ) ? get_option( self::OPT_FORMS, array() ) : array();
		$raw = is_array( $raw ) ? $raw : array();
		$raw = function_exists( 'apply_filters' ) ? apply_filters( 'zjob_order_forms', $raw ) : $raw;
		$out = array( 'materials' => self::core_form() );
		foreach ( (array) $raw as $k => $f ) {
			$k = function_exists( 'sanitize_key' ) ? sanitize_key( (string) $k ) : strtolower( (string) $k );
			$f = self::clean_form( $f );
			if ( '' !== $k && null !== $f ) {
				$out[ $k ] = $f;
			}
		}
		return self::$memo['forms'] = $out;
	}

	/**
	 * A form as data, or null when it is not one (a field needs a key and a label; at least one unit field). How it is filled
	 * from the estimate is ZJOB_Order_Fill's part of it, what it costs ZJOB_Order_Costs'.
	 */
	public static function clean_form( $f ): ?array {
		if ( ! is_array( $f ) ) {
			return null;
		}
		$fields = static function ( $list, bool $fill ): array {
			$out = array();
			foreach ( (array) $list as $fd ) {
				if ( ! is_array( $fd ) ) {
					continue;
				}
				$k = strtolower( (string) preg_replace( '/[^A-Za-z0-9_]/', '', (string) ( $fd['k'] ?? '' ) ) );
				$l = trim( (string) ( $fd['label'] ?? '' ) );
				if ( '' === $k || '' === $l ) {
					continue;
				}
				$type = in_array( (string) ( $fd['type'] ?? 'text' ), array( 'text', 'number', 'choice' ), true ) ? (string) ( $fd['type'] ?? 'text' ) : 'text';
				$opts = array();
				foreach ( (array) ( $fd['options'] ?? array() ) as $o ) {
					if ( is_array( $o ) && isset( $o[0], $o[1] ) ) {
						$opts[] = array( (string) $o[0], (string) $o[1] );
					}
				}
				$row = array( 'k' => $k, 'label' => $l, 'type' => $type, 'options' => $opts );
				if ( ! empty( $fd['required'] ) ) {
					$row['required'] = true;
				}
				if ( isset( $fd['max'] ) && (int) $fd['max'] > 0 ) {
					$row['max'] = min( 600, (int) $fd['max'] );
				}
				if ( '' !== trim( (string) ( $fd['hint'] ?? '' ) ) ) {
					$row['hint'] = mb_substr( trim( wp_strip_all_tags( (string) $fd['hint'] ) ), 0, 120 );
				}
				$out[] = $row + ( $fill ? ZJOB_Order_Fill::clean_field_part( $fd ) : array() );
			}
			return $out;
		};
		$units = $fields( $f['unit_fields'] ?? array(), true );
		if ( ! $units ) {
			return null;
		}
		return array(
			'label'       => trim( (string) ( $f['label'] ?? '' ) ) ?: __( 'Order form', 'zorderz' ),
			'supplier'    => strtolower( (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) ( $f['supplier'] ?? '' ) ) ),
			'family'      => strtolower( (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) ( $f['family'] ?? '' ) ) ),
			'all_lines'   => ! empty( $f['all_lines'] ),
			'unit_fields' => $units,
			'part_fields' => $fields( $f['part_fields'] ?? array(), false ),
			'paper'       => class_exists( 'ZJOB_Order_Paper' ) ? ZJOB_Order_Paper::clean_paper( $f['paper'] ?? null ) : null,
			'short'       => self::clean_text( is_scalar( $f['short'] ?? '' ) ? ( $f['short'] ?? '' ) : '', 40 ),
			'email'       => self::clean_email( $f['email'] ?? '' ),
			'email_file'  => in_array( $f['email_file'] ?? '', array( 'pdf', 'xlsx' ), true ) ? (string) $f['email_file'] : '',
			'cost'        => ZJOB_Order_Costs::clean( $f['cost'] ?? null ),
		) + ZJOB_Order_Fill::clean_form_part( $f );
	}

	/** One email address, or ''. */
	private static function clean_email( $v ): string {
		$v = is_scalar( $v ) ? trim( (string) $v ) : '';
		return strlen( $v ) <= 190 && preg_match( '/\A[^\s@<>"\',;]+@[^\s@<>"\',;]+\.[^\s@<>"\',;]+\z/', $v ) ? $v : '';
	}

	public static function form( string $key ): ?array {
		$all = self::forms();
		return $all[ $key ] ?? null;
	}

	/* =====================================================================================================================
	 * WHO
	 * ===================================================================================================================== */

	private static function is_kiosk( int $uid ): bool {
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) {
			return true;
		}
		return class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) && ZDZ_User_Roles::is_shared_device( $uid );
	}

	/** A site administrator (the hierarchy's own rule). */
	public static function site_admin( int $uid ): bool {
		return $uid > 0 && class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_admin( $uid ) && ! self::is_kiosk( $uid );
	}

	/** The people named to check and order materials (never the shared device). */
	public static function operators(): array {
		$o   = function_exists( 'get_option' ) ? get_option( self::OPT_OPERATORS, array() ) : array();
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) ( is_array( $o ) ? ( $o['ids'] ?? array() ) : array() ) ) ) ) );
		return array_values( array_filter( $ids, static function ( $id ) {
			return $id > 0 && ! self::is_kiosk( $id );
		} ) );
	}

	/** Operators an administrator has allowed to sign off their own sales. */
	public static function self_ok(): array {
		$o = function_exists( 'get_option' ) ? get_option( self::OPT_OPERATORS, array() ) : array();
		$s = array_map( 'intval', (array) ( is_array( $o ) ? ( $o['self_ok'] ?? array() ) : array() ) );
		return array_values( array_intersect( $s, self::operators() ) );
	}

	/**
	 * The sides this person may act on: [] (read-only or nothing), ['seller'], ['operator'] or both.
	 * $rel is the person's relationship to the Project (Zjob_Project_Visibility::REL_*), asked by the caller.
	 */
	public static function sides_for( int $uid, string $rel, bool $is_stock = false ): array {
		if ( $uid <= 0 || self::is_kiosk( $uid ) ) {
			return array();
		}
		$admin = self::site_admin( $uid );
		if ( $is_stock ) {
			return ( $admin || in_array( $uid, self::operators(), true ) ) ? array( self::SIDE_OPERATOR ) : array();
		}
		$out = array();
		if ( $admin || 'all' === $rel || 'related' === $rel ) {
			$out[] = self::SIDE_SELLER;
		}
		if ( $admin || in_array( $uid, self::operators(), true ) ) {
			$out[] = self::SIDE_OPERATOR;
		}
		return $out;
	}

	/** The sides for a Project as stored (asks the visibility rule). */
	public static function sides( int $uid, ?array $project ): array {
		if ( ! $project ) {
			return array();
		}
		$stock = self::STOCK_PROJECT === (string) ( $project['id'] ?? '' );
		// A write gate: the reading grant never makes anyone a side of an order.
		$rel   = ( ! $stock && class_exists( 'Zjob_Project_Visibility' ) ) ? Zjob_Project_Visibility::relationship( $uid, $project, false ) : 'none';
		return self::sides_for( $uid, $rel, $stock );
	}

	/** Is this order the person's own (their sale, they started it, or they confirmed it as sold)? */
	public static function is_own( array $order, int $uid, array $sides ): bool {
		$seller_snap = is_array( $order['seller_ok'] ?? null ) ? $order['seller_ok'] : null;
		return in_array( self::SIDE_SELLER, $sides, true ) || (int) ( $order['created_by'] ?? 0 ) === $uid
			|| ( $seller_snap && (int) ( $seller_snap['by'] ?? 0 ) === $uid );
	}

	/** May this person sign this order off as the operator? Never someone without the operator side. */
	public static function may_sign( array $order, int $uid, array $sides, bool $admin ): bool {
		if ( ! in_array( self::SIDE_OPERATOR, $sides, true ) ) {
			return false;
		}
		return $admin || in_array( $uid, self::self_ok(), true ) || ! self::is_own( $order, $uid, $sides );
	}

	/**
	 * May this person confirm this side of the order? They must hold the side; the operator side follows may_sign(); and
	 * nobody stands for both sides of the order as it is now, but for an administrator and an operator who may order their
	 * own sales without a second check.
	 */
	public static function may_confirm( array $order, string $side, int $uid, array $sides, bool $admin ): bool {
		if ( ! in_array( $side, $sides, true ) ) {
			return false;
		}
		if ( self::SIDE_OPERATOR === $side && ! self::may_sign( $order, $uid, $sides, $admin ) ) {
			return false;
		}
		if ( $admin || in_array( $uid, self::self_ok(), true ) ) {
			return true;
		}
		$other = self::SIDE_SELLER === $side ? 'operator_ok' : 'seller_ok';
		$snap  = is_array( $order[ $other ] ?? null ) ? $order[ $other ] : null;
		return ! ( $snap && (int) ( $snap['by'] ?? 0 ) === $uid && self::current( $order, $snap ) );
	}

	/** What the business has decided about orders: { operators_see_costs: bool }. */
	public static function rules(): array {
		$o = function_exists( 'get_option' ) ? get_option( self::OPT_RULES, array() ) : array();
		return array( 'operators_see_costs' => is_array( $o ) && ! empty( $o['operators_see_costs'] ) );
	}

	/** The same, from an Identity Pack (rules.yml jobs.orders): the parts it names; one that cannot be used is named in $bad. PURE. */
	public static function clean_rules( $raw, array &$bad = array() ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $k => $v ) {
			if ( 'operators_see_costs' === $k && is_bool( $v ) ) {
				$out[ $k ] = $v;
			} else {
				$bad[ (string) $k ] = __( 'it holds operators_see_costs (true or false)', 'zorderz' );
			}
		}
		return $out;
	}

	/**
	 * What a supplier charges: for whoever the price book lets see its costs and, where the business says so, for the people
	 * who check and order materials. Never the shared device, never an account in Privacy View.
	 */
	public static function sees_costs( int $uid ): bool {
		if ( $uid <= 0 || self::is_kiosk( $uid ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) ) {
			return false;
		}
		return ( class_exists( 'ZDZ_Price_Book' ) && ZDZ_Price_Book::may_see_costs( $uid ) )
			|| ( self::rules()['operators_see_costs'] && in_array( $uid, self::operators(), true ) );
	}

	/**
	 * May this person do something to a Project's orders at all: open the Project, and be a side of its orders? Being able to
	 * see it is enough to open it: the people who order materials are named by an administrator, not by a tie to each job.
	 */
	public static function may_act( int $uid, array $project ): bool {
		return class_exists( 'Zjob_Project_Visibility' ) && Zjob_Project_Visibility::may_view_project( $uid, $project ) && array() !== self::sides( $uid, $project );
	}

	/** May this person put an order on that job's PO: it exists, and they work on its orders too? */
	private static function may_name( int $uid, string $project_id ): bool {
		$p = class_exists( 'Zjob_Project' ) ? Zjob_Project::get( $project_id ) : null;
		return is_array( $p ) && self::may_act( $uid, $p );
	}

	/** Who may be named as having placed or picked up an order: the team, never the shared device. @return array<int,array{id:int,name:string}> */
	public static function placers(): array {
		if ( ! isset( self::$memo['placers'] ) ) {
			$out = array();
			foreach ( function_exists( 'get_users' ) ? (array) get_users( array( 'number' => 300, 'fields' => array( 'ID', 'display_name' ) ) ) : array() as $u ) {
				$id   = (int) ( is_object( $u ) ? $u->ID : 0 );
				$tier = $id > 0 && ! self::is_kiosk( $id ) && class_exists( 'ZDZ_Capabilities' ) && method_exists( 'ZDZ_Capabilities', 'tier_of' ) ? (string) ZDZ_Capabilities::tier_of( $id ) : '';
				if ( in_array( $tier, array( 'viewer', 'staff', 'admin' ), true ) ) {
					$out[] = array( 'id' => $id, 'name' => (string) $u->display_name );
				}
			}
			usort( $out, static function ( $a, $b ) {
				return strcasecmp( $a['name'], $b['name'] );
			} );
			self::$memo['placers'] = $out;
		}
		return self::$memo['placers'];
	}

	/** A person on an order as people read it: a first name, a pseudonym in Privacy View, '' for nobody. */
	public static function who( int $uid ): string {
		if ( $uid <= 0 ) {
			return '';
		}
		if ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() ) {
			return class_exists( 'ZJOB_Projects_Ajax' ) ? ZJOB_Projects_Ajax::person( $uid ) : '';
		}
		return class_exists( 'ZJOB_Accept_Notice' ) ? ZJOB_Accept_Notice::first_name_of( $uid ) : '';
	}

	/** How an order was placed, in words. */
	public static function via_labels(): array {
		return array(
			'counter' => __( 'at the counter', 'zorderz' ),
			'phone'   => __( 'by phone', 'zorderz' ),
			'email'   => __( 'by email', 'zorderz' ),
			'form'    => __( 'on the order form', 'zorderz' ),
		);
	}

	/** The site's day of a stored UTC time ('Y-m-d'), '' when there is none. */
	public static function day_of( string $utc ): string {
		if ( '' === $utc || 0 === strpos( $utc, '0000' ) ) {
			return '';
		}
		return function_exists( 'get_date_from_gmt' ) ? (string) get_date_from_gmt( $utc, 'Y-m-d' ) : substr( $utc, 0, 10 );
	}

	/** Today, by the site's clock. */
	public static function today(): string {
		return function_exists( 'current_time' ) ? (string) current_time( 'Y-m-d' ) : gmdate( 'Y-m-d' );
	}

	/** A day in words ("Thu Aug 18"), with its year when that is not this one. */
	public static function day_said( string $ymd ): string {
		if ( ! class_exists( 'ZJOB_Visits' ) ) {
			return $ymd;
		}
		$said = ZJOB_Visits::day_words( $ymd );
		return '' !== $said && substr( $ymd, 0, 4 ) !== substr( self::today(), 0, 4 ) ? $said . ', ' . substr( $ymd, 0, 4 ) : $said;
	}

	/** A day a person may record: a real one, not after today, not before 2000; '' for any other. PURE. */
	public static function valid_day( string $day, string $today ): string {
		return preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $day, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) && $day <= $today && $day >= '2000-01-01' ? $day : '';
	}

	/* =====================================================================================================================
	 * PURCHASE ORDER NUMBERS
	 * ===================================================================================================================== */

	public static function po_settings(): array {
		$o      = function_exists( 'get_option' ) ? get_option( self::OPT_PO, array() ) : array();
		$o      = is_array( $o ) ? $o : array();
		$prefix = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $o['prefix'] ?? '' ) ) );
		$sep    = (string) ( $o['sep'] ?? '-' );
		$stock  = strtoupper( (string) preg_replace( '/[^A-Za-z]/', '', (string) ( $o['stock_prefix'] ?? '' ) ) );
		$req    = is_array( $o['required'] ?? null ) ? $o['required'] : array();
		$out    = array(
			'prefix'       => '' !== $prefix ? substr( $prefix, 0, 12 ) : self::PO_PREFIX_DEFAULT,
			'sep'          => in_array( $sep, array( '', '-', '_' ), true ) ? $sep : '-',
			'stock_prefix' => '' !== $stock ? substr( $stock, 0, 16 ) : self::PO_STOCK_DEFAULT,
			'zeros'        => ! empty( $o['drop_zeros'] ) ? 'drop' : 'keep',
			'bills'        => 'everyone' === ( $o['bills'] ?? '' ) ? 'everyone' : 'desk',   // who sees a job's supplier invoices on its Project
			'required'     => array(),
		);
		foreach ( $req as $supplier => $on ) {
			$out['required'][ strtolower( (string) $supplier ) ] = (bool) $on;
		}
		return $out;
	}

	/**
	 * How purchase orders are written, from an Identity Pack (rules.yml jobs.purchase_orders): the parts it names, as
	 * the option keeps them. A part that cannot be used is left out and named in $bad. PURE.
	 */
	public static function clean_po( $raw, array &$bad = array() ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $k => $v ) {
			$k    = (string) $k;
			$text = is_scalar( $v ) ? trim( (string) $v ) : null;
			if ( 'prefix' === $k && null !== $text && preg_match( '/\A[A-Za-z0-9]{1,12}\z/', $text ) ) {
				$out['prefix'] = strtoupper( $text );
			} elseif ( 'separator' === $k && in_array( $text, array( '', '-', '_' ), true ) ) {
				$out['sep'] = $text;
			} elseif ( 'stock_word' === $k && null !== $text && preg_match( '/\A[A-Za-z]{1,16}\z/', $text ) ) {
				$out['stock_prefix'] = strtoupper( $text );
			} elseif ( 'drop_zeros' === $k && is_bool( $v ) ) {
				$out['drop_zeros'] = $v;
			} elseif ( 'supplier_invoices_shown_to' === $k && in_array( $text, array( 'desk', 'everyone' ), true ) ) {
				$out['bills'] = $text;
			} elseif ( 'required' === $k && is_array( $v ) && $v && count( $v ) === count( array_filter( $v, 'is_bool' ) ) ) {
				$out['required'] = array_change_key_case( $v, CASE_LOWER );
			} else {
				$bad[ $k ] = __( 'it holds prefix (letters and digits), separator ("", "-" or "_"), stock_word (letters), drop_zeros (true or false), supplier_invoices_shown_to (desk or everyone) and required (supplier: true or false)', 'zorderz' );
			}
		}
		return $out;
	}

	/** Does this form's supplier require a PO before the order leaves draft? Yes unless the business says no. */
	public static function po_required( string $form_key ): bool {
		$f = self::form( $form_key );
		$s = self::po_settings();
		$b = $f ? (string) $f['supplier'] : '';
		return (bool) ( $s['required'][ $b ] ?? true );
	}

	/** An invoice number, letters and digits only ('' when there is none; all zeros is no number). PURE. */
	public static function clean_invoice_number( $n ): string {
		$n = substr( (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) $n ), 0, 20 );
		return '' === trim( $n, '0' ) ? '' : $n;
	}

	/**
	 * The job's invoice number: { number, several }. It is the number of the Project's one invoice, the one its estimate's row
	 * names or the billing system made from it (ZJOB_Part_Billing::po_invoice(), which records it on the Project); without
	 * either, what the Project points at. Two different invoices are never chosen between here: `several` holds their numbers,
	 * and `number` is '' until somebody says which. A site that keeps the number elsewhere answers `zjob_order_job_invoice`.
	 */
	public static function job_invoice( array $project ): array {
		$pid = (string) ( $project['id'] ?? '' );
		$out = array( 'number' => '', 'several' => array() );
		if ( '' !== $pid && self::STOCK_PROJECT !== $pid ) {
			if ( class_exists( 'ZJOB_Part_Billing' ) ) {
				$out = ZJOB_Part_Billing::po_invoice( $pid );
			}
			if ( '' === $out['number'] && ! $out['several'] && class_exists( 'ZJOB_Project_Refs' ) ) {
				foreach ( ZJOB_Project_Refs::for_project( $pid )['invoice'] ?? array() as $r ) {
					// One recorded with its number was found above, or was deleted since.
					if ( '' === (string) ( $r['external_version'] ?? '' ) && 'suggested' !== (string) ( $r['sync_state'] ?? '' ) && 0 !== strpos( $r['ref_id'], 'own' ) ) {
						$out['number'] = $r['ref_id'];
						break;
					}
				}
			}
		}
		$said          = function_exists( 'apply_filters' ) ? (string) apply_filters( 'zjob_order_job_invoice', $out['number'], $project ) : $out['number'];
		$out['number'] = self::clean_invoice_number( $said );
		return '' !== $out['number'] ? array( 'number' => $out['number'], 'several' => array() ) : $out;
	}

	/** The job's invoice number, or '' when it has none or it cannot be told. Never a guess. */
	public static function job_invoice_number( array $project ): string {
		return self::job_invoice( $project )['number'];
	}

	/** PURE: the PO for an invoice number under these settings, or '' when there is no number. */
	public static function po_from( string $invoice_number, array $s ): string {
		$n = self::clean_invoice_number( $invoice_number );
		if ( '' === $n ) {
			return '';
		}
		if ( 'drop' === ( $s['zeros'] ?? 'keep' ) && preg_match( '/^\d+$/', $n ) ) {
			$n = ltrim( $n, '0' );
		}
		return (string) $s['prefix'] . (string) $s['sep'] . $n;
	}

	/** The job's PO, or '' when the job has no invoice yet. */
	public static function po_for( array $project ): string {
		return self::po_from( self::job_invoice_number( $project ), self::po_settings() );
	}

	/** PURE: a shop-stock order's PO — only once approved. */
	public static function stock_po( array $order ): string {
		if ( 'approved' !== self::stock_state( $order ) || (int) ( $order['id'] ?? 0 ) <= 0 ) {
			return '';
		}
		$s = self::po_settings();
		return $s['prefix'] . $s['sep'] . $s['stock_prefix'] . $s['sep'] . (int) $order['id'];
	}

	public static function is_stock( array $order ): bool {
		return self::STOCK_PROJECT === (string) ( $order['project_id'] ?? '' ) && isset( $order['id'] );
	}

	/** What an approval is OF: the units, parts and notes (not row keys or "from" marks). */
	public static function approval_basis( array $body ): array {
		$rows = static function ( $list ): array {
			return array_map( static function ( $r ) {
				$r = (array) $r;
				unset( $r['k'], $r['src'], $r['line'], $r['sig'] );
				ksort( $r );
				return $r;
			}, array_values( (array) $list ) );
		};
		return array( 'units' => $rows( $body['units'] ?? array() ), 'parts' => $rows( $body['parts'] ?? array() ), 'notes' => (string) ( $body['notes'] ?? '' ) );
	}

	/** 'asked', 'approved' or 'declined'. An approval is of the order as it stood: changed since, it is asked again. */
	public static function stock_state( array $order ): string {
		$a = is_array( $order['approval'] ?? null ) ? $order['approval'] : array();
		$s = (string) ( $a['state'] ?? 'asked' );
		$s = in_array( $s, array( 'asked', 'approved', 'declined' ), true ) ? $s : 'asked';
		if ( 'approved' === $s && isset( $a['body'] ) && md5( (string) wp_json_encode( self::approval_basis( (array) ( $order['body'] ?? array() ) ) ) ) !== (string) $a['body'] ) {
			return 'asked';
		}
		return $s;
	}

	/** Who answers shop-stock requests: the people an administrator named; until anyone is named, the administrators. */
	public static function approvers(): array {
		$o   = function_exists( 'get_option' ) ? get_option( self::OPT_PO, array() ) : array();
		$ids = is_array( $o ) ? array_map( 'intval', (array) ( $o['approvers'] ?? array() ) ) : array();
		return array_values( array_filter( array_unique( $ids ), static function ( $id ) {
			return $id > 0 && ! self::is_kiosk( $id );
		} ) );
	}

	public static function may_approve( int $uid ): bool {
		if ( $uid <= 0 || self::is_kiosk( $uid ) ) {
			return false;
		}
		$named = self::approvers();
		return $named ? in_array( $uid, $named, true ) : self::site_admin( $uid );
	}

	/** The materials desk (shop stock, supplier invoices): the operators, the administrators and the approvers. */
	public static function desk_ok( int $uid ): bool {
		if ( $uid <= 0 || self::is_kiosk( $uid ) ) {
			return false;
		}
		return self::site_admin( $uid ) || in_array( $uid, self::operators(), true ) || self::may_approve( $uid );
	}

	/** The earlier job this order names, while it is still an order for earlier work and that Project exists. */
	public static function orig_project( array $order ): ?array {
		$id = (string) ( $order['orig_project_id'] ?? '' );
		if ( '' === $id || 'warranty' !== (string) ( $order['body']['kind'] ?? '' ) || ! class_exists( 'Zjob_Project' ) ) {
			return null;
		}
		$p = Zjob_Project::get( $id );
		return $p ? $p : null;
	}

	/** The PO this open order goes out on: its own (stock), the earlier job's where it names one, else its job's. */
	public static function po_of( array $order, array $project ): string {
		if ( self::is_stock( $order ) ) {
			return self::stock_po( $order );
		}
		$orig = self::orig_project( $order );
		return self::po_for( $orig ? $orig : $project );
	}

	/** May this order leave draft (confirm, order, the form) with the PO its supplier requires? */
	public static function po_ok( array $order ): bool {
		if ( self::is_stock( $order ) ) {
			return 'approved' === self::stock_state( $order ) && '' !== (string) ( $order['po'] ?? '' );
		}
		return ! self::po_required( (string) ( $order['form'] ?? '' ) ) || '' !== (string) ( $order['po'] ?? '' );
	}

	/** Why this order may not leave draft, in the words the person will read; '' when it may. */
	public static function po_refusal( array $order ): string {
		if ( self::is_stock( $order ) ) {
			$st = self::stock_state( $order );
			if ( 'approved' === $st ) {
				return '';
			}
			return 'declined' === $st
				? __( 'This shop-stock order was not approved, so it has no PO and cannot be ordered. Discard it, or start a new request with the new reason.', 'zorderz' )
				: __( 'A shop-stock order needs an approver\'s yes first. Until it is approved it stays a draft, without a PO.', 'zorderz' );
		}
		if ( self::po_ok( $order ) ) {
			return '';
		}
		$orig    = self::orig_project( $order );
		$several = self::job_invoice( $orig ? $orig : array( 'id' => (string) ( $order['project_id'] ?? '' ) ) )['several'];
		if ( $several ) {
			$list = implode( ', ', $several );
			return $orig
				/* translators: %s: invoice numbers, such as "1001, 1005" */
				? sprintf( __( 'The original job has more than one invoice (%s), so this warranty order has no PO. Open that job and choose which one its orders go by; until then the order stays a draft.', 'zorderz' ), $list )
				/* translators: %s: invoice numbers, such as "1001, 1005" */
				: sprintf( __( 'This job has more than one invoice (%s), so this order has no PO. Choose above which one its orders go by; until then the order stays a draft.', 'zorderz' ), $list );
		}
		if ( $orig ) {
			return __( 'The original job has no invoice yet, so this warranty order has no PO. Create that invoice first; until then the order stays a draft.', 'zorderz' );
		}
		return __( 'This job has no invoice yet, so this order has no PO. Create the invoice first; until then the order stays a draft.', 'zorderz' );
	}

	/**
	 * '' when this order may be PLACED now; else why not (the customer's agreement, through ZJOB_Order_Gate). Shop stock
	 * has no agreement. A warranty or service order skips the gate when it names its original job, another Project; one
	 * that doesn't waits like the rest, in its own words (a cancellation's words win).
	 */
	public static function agreement_refusal( array $order, array $project, array $jobs = array() ): string {
		if ( self::ST_OPEN !== ( $order['status'] ?? '' ) || self::is_stock( $order ) || ! class_exists( 'ZJOB_Order_Gate' ) ) {
			return '';
		}
		$warranty = 'warranty' === (string) ( ( is_array( $order['body'] ?? null ) ? $order['body'] : array() )['kind'] ?? '' );
		if ( $warranty ) {
			$orig = (string) ( $order['orig_project_id'] ?? '' );
			if ( '' !== $orig && $orig !== (string) ( $project['id'] ?? '' ) && self::orig_project( $order ) ) {
				return '';
			}
		}
		$why = ZJOB_Order_Gate::refusal( $project, $jobs );
		return '' !== $why && $warranty ? ZJOB_Order_Gate::warranty_words( $why ) : $why;
	}

	/* =====================================================================================================================
	 * THE RECORD
	 * ===================================================================================================================== */

	/** One clean line of text: no control characters, at most $max characters. */
	public static function clean_text( $v, int $max ): string {
		$v = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', (string) $v ) );
		$v = (string) preg_replace( '/\s{2,}/', ' ', $v );
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max ) : substr( $v, 0, $max );
	}

	/**
	 * A body as the form allows it: known fields only, choices from their options, as many rows as the form holds. A row keeps which
	 * line of the estimate it was made from (line, sig) and, for each field that still has its value, where that is from (src).
	 */
	public static function clean_body( string $form_key, $raw ): array {
		$f   = self::form( $form_key );
		$raw = is_array( $raw ) ? $raw : array();
		$out = array( 'units' => array(), 'parts' => array(), 'notes' => '', 'kind' => 'new', 'date' => '' );
		if ( ! $f ) {
			return $out;
		}
		foreach ( array( 'units' => 'unit_fields', 'parts' => 'part_fields' ) as $list => $spec ) {
			$n = 0;
			foreach ( array_slice( (array) ( $raw[ $list ] ?? array() ), 0, ZJOB_Order_Fill::room( $f, $list ) ) as $r ) {
				if ( ! is_array( $r ) ) {
					continue;
				}
				$row = array( 'k' => self::clean_text( $r['k'] ?? '', 24 ) );
				if ( '' === $row['k'] ) {
					$row['k'] = $list[0] . ( ++$n ) . substr( md5( wp_json_encode( $r ) ), 0, 6 );
				}
				$any = false;
				foreach ( (array) $f[ $spec ] as $fd ) {
					$v = self::clean_text( is_scalar( $r[ $fd['k'] ] ?? '' ) ? ( $r[ $fd['k'] ] ?? '' ) : '', (int) ( $fd['max'] ?? 120 ) );
					if ( 'number' === $fd['type'] && '' !== $v ) {
						$v = is_numeric( $v ) ? (string) ( 0 + $v ) : '';
					}
					if ( 'choice' === $fd['type'] && '' !== $v && ! in_array( $v, array_column( $fd['options'], 0 ), true ) ) {
						$v = '';
					}
					$row[ $fd['k'] ] = $v;
					$any             = $any || '' !== $v;
				}
				$src = array();
				foreach ( (array) $f[ $spec ] as $fd ) {
					$s = is_array( $r['src'] ?? null ) ? ( $r['src'][ $fd['k'] ] ?? '' ) : ( $r['src'] ?? '' ); // an order made earlier says it once for the whole row
					if ( '' !== $row[ $fd['k'] ] && in_array( $s, ZJOB_Order_Fill::SRC, true ) ) {
						$src[ $fd['k'] ] = $s;
					}
				}
				if ( $src ) {
					$row['src'] = $src;
				}
				if ( is_string( $r['sig'] ?? null ) && preg_match( '/\A[a-f0-9]{10}\z/', $r['sig'] ) && is_numeric( $r['line'] ?? null ) && (int) $r['line'] >= 0 && (int) $r['line'] < 1000 ) {
					$row['line'] = (int) $r['line'];
					$row['sig']  = $r['sig'];
				}
				if ( $any ) {
					$out[ $list ][] = $row;
				}
			}
		}
		$out['notes'] = self::clean_text( str_replace( "\n", ' / ', (string) ( is_scalar( $raw['notes'] ?? '' ) ? ( $raw['notes'] ?? '' ) : '' ) ), $f['max_notes'] );
		$kind         = (string) ( $raw['kind'] ?? 'new' );
		$out['kind']  = in_array( $kind, self::KINDS, true ) ? $kind : 'new';
		$out['date']  = is_string( $raw['date'] ?? null ) && class_exists( 'ZJOB_Visits' ) && ZJOB_Visits::is_day( $raw['date'] ) ? $raw['date'] : '';
		return $out;
	}

	/** Why a record cannot be kept whole on this form (more rows than it holds); '' when it can. */
	public static function too_many( string $form_key, $raw ): string {
		$f = self::form( $form_key );
		foreach ( $f && is_array( $raw ) ? array( 'units', 'parts' ) : array() as $list ) {
			$room = ZJOB_Order_Fill::room( $f, $list );
			if ( count( (array) ( $raw[ $list ] ?? array() ) ) > $room ) {
				/* translators: 1: an order form's name, 2: how many lines it holds */
				return sprintf( __( 'The form "%1$s" has room for %2$d of these. Start a second order for the rest.', 'zorderz' ), ZJOB_Order_Fill::short( $f ), $room );
			}
		}
		return '';
	}

	private static function decode_row( array $r ): array {
		foreach ( array( 'body', 'seller_ok', 'operator_ok', 'approval', 'checks_done' ) as $c ) {
			$v      = isset( $r[ $c ] ) ? json_decode( (string) $r[ $c ], true ) : null;
			$r[ $c ] = is_array( $v ) ? $v : ( 'body' === $c || 'checks_done' === $c ? array() : null );
		}
		$r['id']  = (int) $r['id'];
		$r['rev'] = (int) $r['rev'];
		return $r;
	}

	public static function get( int $order_id ): ?array {
		global $wpdb;
		if ( $order_id <= 0 || ! self::ready() ) {
			return null;
		}
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $order_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; the id is a placeholder.
		return is_array( $r ) ? self::decode_row( $r ) : null;
	}

	/** A Project's orders (not discarded), oldest first. */
	public static function for_project( string $project_id ): array {
		global $wpdb;
		if ( '' === $project_id || ! self::ready() ) {
			return array();
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE project_id = %s AND status <> %s ORDER BY id ASC LIMIT 50', $project_id, self::ST_DISCARDED ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; values are placeholders.
		return array_map( array( __CLASS__, 'decode_row' ), $rows );
	}

	/** The shop's own orders: every open one, and those ordered lately; the open ones first, the newest of each first. */
	public static function stock_orders(): array {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		$since = gmdate( 'Y-m-d H:i:s', time() - self::STOCK_DAYS * 86400 );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE project_id = %s AND ( status = %s OR ( status = %s AND ordered_at >= %s ) ) ORDER BY ( status = %s ) DESC, id DESC LIMIT 80', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; values are placeholders.
			self::STOCK_PROJECT, self::ST_OPEN, self::ST_ORDERED, $since, self::ST_OPEN ), ARRAY_A );
		return array_map( array( __CLASS__, 'decode_row' ), $rows );
	}

	/** Why one more order cannot be started here; '' when it can. $now: the orders there are. */
	private static function full( bool $stock, array $now ): string {
		if ( $stock ) {
			$open = count( array_filter( $now, static function ( $o ) {
				return self::ST_OPEN === $o['status'];
			} ) );
			/* translators: %d: how many */
			return $open >= self::MAX_OPEN_STOCK ? sprintf( __( '%d shop-stock orders are open already. Finish or discard some first.', 'zorderz' ), $open ) : '';
		}
		return count( $now ) >= self::MAX_ORDERS_PER_PROJECT ? __( 'This project has as many orders as it can hold.', 'zorderz' ) : '';
	}

	public static function create( string $project_id, string $form_key, array $body, int $uid, string $orig_project_id = '', string $why = '' ): int {
		global $wpdb;
		if ( '' === $project_id || ! self::ready() || ! self::form( $form_key ) ) {
			return 0;
		}
		$now = current_time( 'mysql', true );
		$row = array(
			'project_id'      => $project_id,
			'form'            => $form_key,
			'status'          => self::ST_OPEN,
			'body'            => wp_json_encode( $body ),
			'rev'             => 1,
			'orig_project_id' => 'warranty' === ( $body['kind'] ?? '' ) ? substr( $orig_project_id, 0, 40 ) : '',
			'created_by'      => $uid,
			'created_at'      => $now,
			'updated_by'      => $uid,
			'updated_at'      => $now,
		);
		if ( self::STOCK_PROJECT === $project_id ) {
			$row['approval'] = wp_json_encode( array( 'state' => 'asked', 'by' => $uid, 'at' => $now, 'why' => self::clean_text( '' !== $why ? $why : ( $body['notes'] ?? '' ), 300 ) ) );
		}
		$ok = $wpdb->insert( self::table(), $row );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Write a new body when the caller's revision is still the stored one: two people editing at once, the second save
	 * is refused rather than overwriting the first. Nothing changed: no new revision (nobody's confirmation goes stale).
	 * Returns the new revision, 0 on a lost race or failure.
	 */
	public static function write_body( array $order, array $body, int $uid, int $expect_rev ): int {
		global $wpdb;
		if ( $expect_rev === (int) $order['rev'] && self::same( (string) $order['form'], (array) $order['body'], $body ) ) {
			return $expect_rev;
		}
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET body = %s, rev = rev + 1, updated_by = %d, updated_at = %s WHERE id = %d AND rev = %d AND status = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; values are placeholders.
			wp_json_encode( $body ), $uid, current_time( 'mysql', true ), (int) $order['id'], $expect_rev, self::ST_OPEN ) );
		return ( 1 === (int) $n ) ? $expect_rev + 1 : 0;
	}

	/** Record a side's confirmation: a snapshot of the body at this revision and PO, who, when. */
	public static function write_confirm( array $order, string $side, int $uid ): bool {
		global $wpdb;
		$col  = self::SIDE_SELLER === $side ? 'seller_ok' : 'operator_ok';
		$snap = array( 'by' => $uid, 'at' => current_time( 'mysql', true ), 'rev' => (int) $order['rev'], 'body' => $order['body'], 'po' => (string) ( $order['po'] ?? '' ) );
		$n    = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET {$col} = %s WHERE id = %d AND rev = %d AND status = %s", wp_json_encode( $snap ), (int) $order['id'], (int) $order['rev'], self::ST_OPEN ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; the column is one of two fixed names picked above; values are placeholders.
		return 1 === (int) $n;
	}

	/** Keep an open order's PO in step with its job (an invoice made after the order was started gives it one). */
	public static function sync_po( array $order, array $project ): array {
		global $wpdb;
		if ( self::ST_OPEN !== ( $order['status'] ?? '' ) ) {
			return $order;
		}
		$po = self::po_of( $order, $project );
		if ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on() ) {
			$order['po'] = $po; // shown as it would be, written for nobody
			return $order;
		}
		if ( $po !== (string) ( $order['po'] ?? '' ) ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET po = %s WHERE id = %d AND status = %s', $po, (int) $order['id'], self::ST_OPEN ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; values are placeholders.
			$order['po'] = $po;
		}
		return $order;
	}

	/* =====================================================================================================================
	 * COMPARE — what one confirmation says that the other does not. Rows are matched by key; src, line and sig are not facts.
	 * ===================================================================================================================== */

	public static function same( string $form_key, array $a, array $b ): bool {
		return array() === self::compare( $form_key, $a, $b );
	}

	/** Is this side's confirmation of the order as it stands now (same revision or same facts, and the same PO)? */
	public static function current( array $order, ?array $snap ): bool {
		if ( is_array( $snap ) && array_key_exists( 'po', $snap ) && (string) $snap['po'] !== (string) ( $order['po'] ?? '' ) ) {
			return false;
		}
		return is_array( $snap ) && ( (int) ( $snap['rev'] ?? 0 ) === (int) $order['rev']
			|| self::same( (string) $order['form'], (array) ( $snap['body'] ?? array() ), (array) $order['body'] ) );
	}

	/** @return array<int,array{where:string,what:string,a:string,b:string}> a = the first record, b = the second. */
	public static function compare( string $form_key, array $a, array $b ): array {
		$f   = self::form( $form_key );
		$out = array();
		if ( ! $f ) {
			return $out;
		}
		foreach ( array( 'units' => array( 'unit_fields', __( 'Item', 'zorderz' ) ), 'parts' => array( 'part_fields', __( 'Part', 'zorderz' ) ) ) as $list => $spec ) {
			$fields = (array) $f[ $spec[0] ];
			$ra     = array();
			$rb     = array();
			foreach ( (array) ( $a[ $list ] ?? array() ) as $r ) {
				$ra[ (string) ( $r['k'] ?? '' ) ] = $r;
			}
			foreach ( (array) ( $b[ $list ] ?? array() ) as $r ) {
				$rb[ (string) ( $r['k'] ?? '' ) ] = $r;
			}
			$n = 0;
			foreach ( $rb as $k => $r ) {
				$n++;
				$where = $spec[1] . ' ' . $n;
				if ( ! isset( $ra[ $k ] ) ) {
					$out[] = array( 'where' => $where, 'what' => 'added', 'a' => '', 'b' => self::row_words( $fields, $r ) );
					continue;
				}
				foreach ( $fields as $fd ) {
					$va = (string) ( $ra[ $k ][ $fd['k'] ] ?? '' );
					$vb = (string) ( $r[ $fd['k'] ] ?? '' );
					if ( $va !== $vb ) {
						$out[] = array( 'where' => $where, 'what' => (string) $fd['label'], 'a' => self::shown( $fd, $va ), 'b' => self::shown( $fd, $vb ) );
					}
				}
			}
			foreach ( $ra as $k => $r ) {
				if ( ! isset( $rb[ $k ] ) ) {
					$out[] = array( 'where' => $spec[1], 'what' => 'removed', 'a' => self::row_words( $fields, $r ), 'b' => '' );
				}
			}
		}
		if ( (string) ( $a['notes'] ?? '' ) !== (string) ( $b['notes'] ?? '' ) ) {
			$out[] = array( 'where' => __( 'Order', 'zorderz' ), 'what' => __( 'Notes', 'zorderz' ), 'a' => (string) ( $a['notes'] ?? '' ), 'b' => (string) ( $b['notes'] ?? '' ) );
		}
		if ( (string) ( $a['date'] ?? '' ) !== (string) ( $b['date'] ?? '' ) ) {
			$out[] = array( 'where' => __( 'Order', 'zorderz' ), 'what' => __( 'Date on the form', 'zorderz' ), 'a' => (string) ( $a['date'] ?? '' ), 'b' => (string) ( $b['date'] ?? '' ) );
		}
		$ka = in_array( (string) ( $a['kind'] ?? '' ), self::KINDS, true ) ? (string) $a['kind'] : 'new';
		$kb = in_array( (string) ( $b['kind'] ?? '' ), self::KINDS, true ) ? (string) $b['kind'] : 'new';
		if ( $ka !== $kb ) {
			$labels = self::kind_labels();
			$out[]  = array( 'where' => __( 'Order', 'zorderz' ), 'what' => __( 'For', 'zorderz' ), 'a' => $labels[ $ka ], 'b' => $labels[ $kb ] );
		}
		return $out;
	}

	public static function kind_labels(): array {
		return array(
			'new'      => __( 'New job', 'zorderz' ),
			'addon'    => __( 'Add-on', 'zorderz' ),
			'warranty' => __( 'Warranty / service', 'zorderz' ),
		);
	}

	/** A value as a person reads it: a choice's label, anything else as stored. */
	public static function shown( array $field, string $v ): string {
		if ( '' === $v ) {
			return '';
		}
		foreach ( (array) ( $field['options'] ?? array() ) as $o ) {
			if ( (string) $o[0] === $v ) {
				return (string) $o[1];
			}
		}
		return $v;
	}

	private static function row_words( array $fields, array $r ): string {
		$bits = array();
		foreach ( $fields as $fd ) {
			$v = self::shown( $fd, (string) ( $r[ $fd['k'] ] ?? '' ) );
			if ( '' !== $v ) {
				$bits[] = $v;
			}
		}
		return implode( ', ', $bits );
	}

	/** The differences as one short paragraph (at most $max named). */
	public static function diff_words( array $diff, int $max = 6 ): string {
		$bits = array();
		foreach ( array_slice( $diff, 0, $max ) as $d ) {
			$blank = static function ( string $v ): string {
				return '' === $v ? __( 'blank', 'zorderz' ) : $v;
			};
			if ( 'added' === $d['what'] ) {
				/* translators: 1: "Item 2", 2: what it holds */
				$bits[] = sprintf( __( '%1$s added (%2$s)', 'zorderz' ), $d['where'], $d['b'] );
			} elseif ( 'removed' === $d['what'] ) {
				/* translators: 1: "Item", 2: what it held */
				$bits[] = sprintf( __( '%1$s removed (%2$s)', 'zorderz' ), $d['where'], $d['a'] );
			} else {
				$bits[] = $d['where'] . ' ' . strtolower( $d['what'] ) . ': "' . $blank( $d['a'] ) . '" -> "' . $blank( $d['b'] ) . '"';
			}
		}
		$more = count( $diff ) - count( $bits );
		/* translators: %d: how many more differences there are */
		return implode( '; ', $bits ) . ( $more > 0 ? '; ' . sprintf( __( 'and %d more', 'zorderz' ), $more ) : '' ) . '.';
	}

	/* =====================================================================================================================
	 * THE STEPS — what may happen to an order now, for this person (PURE over what the caller worked out)
	 * ===================================================================================================================== */

	/**
	 * May this order be marked ordered by this person now? '' when yes, else why not.
	 *   - an open order, and the operator side: signed off by one of them, any of them places it;
	 *   - the operator's confirmation stands for the order as it is now (current revision and PO), by somebody who may sign
	 *     this order off (asked again: whose order it is, and who may order their own, can have changed since);
	 *   - a PO when one is required (po_refusal), and the go sign (the agreement refusal passed in).
	 *
	 * @param array|null $project whose order it is; without it who signed is not asked again
	 */
	public static function order_refusal( array $order, int $uid, array $sides, bool $admin, string $agreement_refusal, ?array $project = null ): string {
		if ( self::ST_OPEN !== ( $order['status'] ?? '' ) ) {
			return __( 'This order is not open.', 'zorderz' );
		}
		if ( ! in_array( self::SIDE_OPERATOR, $sides, true ) ) {
			return __( 'Only the people who check and order materials can mark this ordered.', 'zorderz' );
		}
		$snap = is_array( $order['operator_ok'] ?? null ) ? $order['operator_ok'] : null;
		if ( ! self::current( $order, $snap ) ) {
			return __( 'Confirm the order as it is now before marking it ordered.', 'zorderz' );
		}
		$by = (int) ( $snap['by'] ?? 0 );
		if ( null !== $project && ! ( $by === $uid ? self::may_sign( $order, $uid, $sides, $admin ) : self::may_sign( $order, $by, self::sides( $by, $project ), self::site_admin( $by ) ) ) ) {
			return __( 'This order needs a check by another person who orders materials, or an administrator, first.', 'zorderz' );
		}
		$po = self::po_refusal( $order );
		if ( '' !== $po ) {
			return $po;
		}
		return $agreement_refusal;
	}

	/** The three steps a person sees: sold / checked / ordered (shop stock: approved / checked / ordered). */
	public static function steps( array $order ): array {
		$first = self::is_stock( $order )
			? 'approved' === self::stock_state( $order )
			: self::current( $order, is_array( $order['seller_ok'] ?? null ) ? $order['seller_ok'] : null );
		return array(
			'first'   => $first,
			'checked' => self::current( $order, is_array( $order['operator_ok'] ?? null ) ? $order['operator_ok'] : null ),
			'ordered' => self::ST_ORDERED === ( $order['status'] ?? '' ),
		);
	}

	/**
	 * The steps with who did each and on which day, and why one no longer stands: { label, state: done | old | todo, said }.
	 *
	 * @return array<int,array{label:string,state:string,said:string}>
	 */
	public static function track( array $order ): array {
		$todo  = __( 'not yet', 'zorderz' );
		$when  = static function ( int $by, string $day ): string {
			return implode( ', ', array_filter( array( '' !== self::who( $by ) ? self::who( $by ) : __( 'Somebody', 'zorderz' ), self::day_said( $day ) ), 'strlen' ) );
		};
		$one   = static function ( string $label, $snap ) use ( $order, $todo, $when ): array {
			if ( ! is_array( $snap ) ) {
				return array( 'label' => $label, 'state' => 'todo', 'said' => $todo );
			}
			$said = $when( (int) ( $snap['by'] ?? 0 ), self::day_of( (string) ( $snap['at'] ?? '' ) ) );
			if ( self::current( $order, $snap ) ) {
				return array( 'label' => $label, 'state' => 'done', 'said' => $said );
			}
			$was = array_key_exists( 'po', $snap ) ? (string) $snap['po'] : (string) ( $order['po'] ?? '' );
			if ( $was !== (string) ( $order['po'] ?? '' ) ) {
				if ( '' === $was ) {
					$why = __( 'confirmed before it had a PO, check again', 'zorderz' );
				} else {
					$why = class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on()
						? __( 'the PO changed, check again', 'zorderz' )
						/* translators: %s: a purchase order number */
						: sprintf( __( 'the PO changed (it was %s), check again', 'zorderz' ), $was );
				}
			} else {
				$why = __( 'it changed since, check again', 'zorderz' );
			}
			return array( 'label' => $label, 'state' => 'old', 'said' => $said . ': ' . $why );
		};
		$first = $one( __( 'Sold', 'zorderz' ), $order['seller_ok'] ?? null );
		if ( self::is_stock( $order ) ) {
			$a     = is_array( $order['approval'] ?? null ) ? $order['approval'] : array();
			$state = self::stock_state( $order );
			$first = array( 'label' => __( 'Approved', 'zorderz' ), 'state' => 'todo', 'said' => $todo );
			if ( 'approved' === $state ) {
				$first = array( 'state' => 'done', 'said' => $when( (int) ( $a['by'] ?? 0 ), self::day_of( (string) ( $a['at'] ?? '' ) ) ) ) + $first;
			} elseif ( 'declined' === $state || self::approval_changed( $order ) ) {
				$first = array( 'state' => 'old', 'said' => 'declined' === $state ? __( 'declined', 'zorderz' ) : __( 'it changed since, asked again', 'zorderz' ) ) + $first;
			}
		}
		$last = array( 'label' => __( 'Ordered', 'zorderz' ), 'state' => 'todo', 'said' => $todo );
		if ( self::ST_ORDERED === ( $order['status'] ?? '' ) ) {
			$by   = self::who( (int) ( $order['placed_by'] ?? 0 ) );
			$last = array(
				'label' => $last['label'],
				'state' => 'done',
				'said'  => implode( ', ', array_filter( array(
					self::day_said( self::ordered_day( $order ) ),
					self::via_labels()[ (string) ( $order['placed_via'] ?? '' ) ] ?? '',
					/* translators: %s: a first name */
					'' !== $by ? sprintf( __( 'by %s', 'zorderz' ), $by ) : '',
				), 'strlen' ) ),
			);
		}
		return array( $first, $one( __( 'Checked', 'zorderz' ), $order['operator_ok'] ?? null ), $last );
	}

	/** The day an order was placed: the one somebody gave, else the one it was marked on. */
	public static function ordered_day( array $order ): string {
		$on = (string) ( $order['ordered_on'] ?? '' );
		return '' !== $on && 0 !== strpos( $on, '0000' ) ? $on : self::day_of( (string) ( $order['ordered_at'] ?? '' ) );
	}

	/** Was shop stock changed after it was approved, so that it is asked for again? */
	private static function approval_changed( array $order ): bool {
		$a = is_array( $order['approval'] ?? null ) ? $order['approval'] : array();
		return 'asked' === self::stock_state( $order ) && ( 'approved' === ( $a['state'] ?? '' ) || ! empty( $a['changed'] ) );
	}

	/** The one thing to do next on an open order, said to the person looking; '' when there is nothing to say. */
	public static function next_words( array $order, array $sides, int $uid, bool $admin, string $agreement ): string {
		if ( self::ST_OPEN !== ( $order['status'] ?? '' ) ) {
			return '';
		}
		$steps = self::steps( $order );
		$stock = self::is_stock( $order );
		$op    = in_array( self::SIDE_OPERATOR, $sides, true );
		$sell  = in_array( self::SIDE_SELLER, $sides, true );
		$them  = $stock || self::operators() ? __( 'Whoever orders the materials', 'zorderz' ) : __( 'An administrator (nobody is named to order materials yet)', 'zorderz' );
		if ( $stock && 'approved' !== self::stock_state( $order ) ) {
			if ( 'declined' === self::stock_state( $order ) ) {
				return __( 'It was not approved. Discard it, or start a new request with the new reason.', 'zorderz' );
			}
			return self::may_approve( $uid ) ? __( 'Approve or decline it.', 'zorderz' ) : __( 'Somebody who approves shop stock answers. Until then it is a draft without a PO.', 'zorderz' );
		}
		if ( '' !== self::po_refusal( $order ) ) {
			return self::po_refusal( $order );
		}
		if ( $sell && ! $op && ! $steps['first'] ) {
			return $steps['checked'] ? __( 'Look over the lines and confirm it as sold.', 'zorderz' ) : __( 'Look over the lines and confirm it as sold. Then it is checked and ordered.', 'zorderz' );
		}
		if ( ! $steps['checked'] ) {
			if ( $op && self::may_sign( $order, $uid, $sides, $admin ) ) {
				return $stock ? __( 'Look over the lines and confirm it.', 'zorderz' ) : __( 'Compare the lines with the estimate and confirm it.', 'zorderz' );
			}
			if ( $op ) {
				return __( 'It is your own order, so somebody else who orders materials, or an administrator, checks it.', 'zorderz' );
			}
			/* translators: %s: who orders, such as "Whoever orders the materials" */
			return sprintf( __( '%s checks it and orders it.', 'zorderz' ), $them );
		}
		if ( '' !== $agreement ) {
			return $agreement;
		}
		/* translators: %s: who orders, such as "Whoever orders the materials" */
		return $op ? __( 'Mark it ordered once it is placed.', 'zorderz' ) : sprintf( __( '%s marks it ordered once it is placed.', 'zorderz' ), $them );
	}

	/* =====================================================================================================================
	 * DOES WHAT WAS SOLD CALL FOR A SUPPLIER'S ORDER?
	 *
	 * This only decides what the order panel SHOWS FIRST: the forms, or one line ("Order something for this job") that
	 * opens them. It is not a permission. act() and every other handler check exactly what they check without it, and an
	 * order can still be started on any Project: hiding is not securing.
	 * ===================================================================================================================== */

	/**
	 * True when the forms should show without being asked for:
	 *   - shop stock (the desk is for ordering);
	 *   - the business has named no kind of work as ordered (My next's step rules, order.kinds; Core names none), so
	 *     nothing is hidden;
	 *   - one of the Project's kinds is ordered: the same list and the same test as My next's "order" step
	 *     (ZJOB_My_Next::kinds_need_order()), so the Jobs tab and the opened Project cannot disagree;
	 *   - the Project's kinds are not known: it has no job yet, or its jobs name no kind (an empty kind, or the
	 *     catch-all). A Project exists before its work is handed on, and a job filed under the catch-all says nothing
	 *     about what was sold. Not knowing is never a reason to hide.
	 * False only when the kinds ARE known and none of them is ordered.
	 *
	 * @param array         $project     a Project (Zjob_Project::get()) or stock_project()
	 * @param array         $jobs        the Project's job rows
	 * @param string[]|null $order_kinds the kinds that are ordered; null reads My next's step rules
	 */
	public static function sold_needs_order( array $project, array $jobs = array(), ?array $order_kinds = null ): bool {
		if ( ! empty( $project['is_stock'] ) || self::STOCK_PROJECT === (string) ( $project['id'] ?? '' ) ) {
			return true;
		}
		if ( ! class_exists( 'ZJOB_My_Next' ) ) {
			return true; // nobody to ask which kinds are ordered
		}
		if ( null === $order_kinds ) {
			$order_kinds = (array) ( ZJOB_My_Next::step_rules()['order'] ?? array() );
		}
		if ( ! $order_kinds ) {
			return true;
		}
		$kinds = ZJOB_My_Next::kinds_of( $jobs );
		if ( ZJOB_My_Next::kinds_need_order( $kinds, $order_kinds ) ) {
			return true;
		}
		return array() === array_diff( $kinds, array( self::KIND_CATCH_ALL ) );
	}

	/* =====================================================================================================================
	 * VIEW and ACTIONS
	 * ===================================================================================================================== */

	/**
	 * One order as this person may see it (what the supplier charges only for whoever may see it).
	 *
	 * @param array|null $project whose order it is
	 * @param array      $around  { lines, orders }: the estimate's lines and the Project's orders, for the checks
	 */
	public static function order_view( array $o, int $uid, array $sides, bool $admin, string $agreement, ?array $project = null, array $around = array() ): array {
		$f     = self::form( (string) $o['form'] );
		$open  = self::ST_OPEN === $o['status'];
		$stock = self::is_stock( $o );
		$pv    = class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on();
		$diff  = array();
		if ( is_array( $o['seller_ok'] ) && is_array( $o['operator_ok'] ) ) {
			$diff = self::compare( (string) $o['form'], (array) ( $o['seller_ok']['body'] ?? array() ), (array) ( $o['operator_ok']['body'] ?? array() ) );
		}
		$refuse = self::order_refusal( $o, $uid, $sides, $admin, $agreement, $project );
		$held   = $open ? self::po_refusal( $o ) : '';
		$conf   = static function ( string $side ) use ( $o, $uid, $sides, $admin, $open, $held ): bool {
			$snap = is_array( $o[ $side . '_ok' ] ?? null ) ? $o[ $side . '_ok' ] : null;
			// A side somebody else confirmed for the order as it is now is not offered again: one press never puts another name on it.
			return $open && '' === $held && self::may_confirm( $o, $side, $uid, $sides, $admin ) && ! ( self::current( $o, $snap ) && (int) ( $snap['by'] ?? 0 ) !== $uid );
		};
		$orig = self::orig_project( $o );
		$a    = is_array( $o['approval'] ?? null ) ? $o['approval'] : array();
		$out  = array(
			'id'             => (int) $o['id'],
			'form'           => (string) $o['form'],
			'form_label'     => $f ? (string) $f['label'] : (string) $o['form'],
			'fields'         => $f ? self::fields_view( $f['unit_fields'] ) : array(),
			'part_fields'    => $f ? self::fields_view( $f['part_fields'] ) : array(),
			'room'           => $f ? array( 'units' => ZJOB_Order_Fill::room( $f, 'units' ), 'parts' => ZJOB_Order_Fill::room( $f, 'parts' ), 'notes' => $f['max_notes'] ) : array(),
			'paper'          => array(
				'pdf'  => $f && ! empty( $f['paper']['pdf'] ),
				'xlsx' => $f && ! empty( $f['paper']['xlsx'] ),
				'email' => $f && '' !== (string) ( $o['po'] ?? '' ) && class_exists( 'ZJOB_Order_Paper' ) ? ZJOB_Order_Paper::email_file( $f ) : '',
			),
			'status'         => (string) $o['status'],
			'stock'          => $stock,
			'rev'            => (int) $o['rev'],
			'body'           => (array) $o['body'],
			'started_by'     => self::who( (int) ( $o['created_by'] ?? 0 ) ),
			'po'             => (string) ( $o['po'] ?? '' ),
			'po_refusal'     => $held,
			'agreement'      => $agreement,
			'steps'          => self::steps( $o ),
			'track'          => self::track( $o ),
			'next'           => $pv ? '' : self::next_words( $o, $sides, $uid, $admin, $agreement ),
			'diff'           => $diff,
			'diff_words'     => $diff ? self::diff_words( $diff ) : '',
			'agreed'         => ! $diff && self::steps( $o )['checked'] && ! $stock && self::steps( $o )['first'],
			'against'        => $pv ? null : self::against( $o, $sides ),
			'checks'         => array(),
			'can_confirm'    => array( 'seller' => $conf( self::SIDE_SELLER ), 'operator' => $conf( self::SIDE_OPERATOR ) ),
			'can_edit'       => $open && ! empty( $sides ),
			'can_tick'       => $open && ! empty( $sides ),
			'can_order'      => '' === $refuse,
			'can_undo'       => self::ST_ORDERED === $o['status'] && in_array( self::SIDE_OPERATOR, $sides, true ),
			'can_discard'    => $open && $sides && ( in_array( self::SIDE_OPERATOR, $sides, true ) || (int) ( $o['created_by'] ?? 0 ) === $uid ),
			'can_print'      => ! empty( $sides ),
			'order_why'      => $refuse,
			'ordered_at'     => (string) ( $o['ordered_at'] ?? '' ),
			'ordered_on'     => self::ST_ORDERED === $o['status'] ? self::ordered_day( $o ) : '',
			'orig'           => $orig ? array( 'code' => (string) ( $orig['human_code'] ?? '' ) ) : null,
			'approval'       => $stock ? array(
				'state'    => self::stock_state( $o ),
				'changed'  => self::approval_changed( $o ),
				'why'      => (string) ( $a['why'] ?? '' ),
				'asked_by' => self::who( (int) ( $o['created_by'] ?? 0 ) ),
				'answer'   => (string) ( $a['answer'] ?? '' ),
			) : null,
		);
		if ( $open && $f && ! $pv ) {
			try { // a list that cannot be made never turns an order into an error
				$out['checks'] = ZJOB_Order_Checks::with_ticks( self::checks_of( $o, $around ), $o, array( __CLASS__, 'who' ) );
				foreach ( $out['checks'] as $i => $c ) {
					if ( isset( $c['done']['at'] ) ) {
						$out['checks'][ $i ]['done']['at'] = self::day_said( self::day_of( $c['done']['at'] ) );
					}
				}
			} catch ( \Throwable $e ) {
				error_log( 'Zorderz Jobs: the checks of a material order could not be made (' . get_class( $e ) . ').' );
			}
		}
		if ( $f && self::sees_costs( $uid ) ) {
			$out['cost'] = ZJOB_Order_Costs::of( $f, (array) $o['body'] );
		}
		return $out;
	}

	/** A form's fields as the screen draws them; `same`: every line of an order says the same here (the customer's tag). */
	private static function fields_view( array $fields ): array {
		return array_map( static function ( $fd ) {
			$same = in_array( ZJOB_Order_Fill::from( $fd ), array( 'customer_last_name', 'project_code' ), true ) ? array( 'same' => true ) : array();
			return array_intersect_key( $fd, array_flip( array( 'k', 'label', 'type', 'options', 'required', 'max', 'hint' ) ) ) + $same;
		}, $fields );
	}

	/** What the other side confirmed, to mark what this person's fields say differently; the seller's for whoever is on both. */
	private static function against( array $o, array $sides ): ?array {
		$mine = $sides === array( self::SIDE_SELLER ) ? 'operator_ok' : 'seller_ok';
		$snap = is_array( $o[ $mine ] ?? null ) ? $o[ $mine ] : ( count( $sides ) > 1 && is_array( $o['operator_ok'] ?? null ) ? $o['operator_ok'] : null );
		if ( ! $snap || self::ST_OPEN !== $o['status'] ) {
			return null;
		}
		$b = (array) ( $snap['body'] ?? array() );
		return array( 'who' => self::who( (int) ( $snap['by'] ?? 0 ) ), 'units' => array_values( (array) ( $b['units'] ?? array() ) ), 'parts' => array_values( (array) ( $b['parts'] ?? array() ) ), 'notes' => (string) ( $b['notes'] ?? '' ), 'kind' => (string) ( $b['kind'] ?? 'new' ), 'date' => (string) ( $b['date'] ?? '' ) );
	}

	/** What an order has to be checked for now. */
	private static function checks_of( array $o, array $around ): array {
		return ZJOB_Order_Checks::of( $o, (array) ( $around['lines'] ?? array() ), self::forms(), (array) ( $around['orders'] ?? array() ) );
	}

	/** The estimate's lines and the Project's orders, for the checks. */
	private static function around( array $project, array $orders ): array {
		$open = array_filter( $orders, static function ( $o ) {
			return self::ST_OPEN === $o['status'];
		} );
		return array( 'orders' => $orders, 'lines' => $open && empty( $project['is_stock'] ) ? ZJOB_Order_Fill::lines_for( $project ) : array() );
	}

	/** The orders panel for a Project, for this person. */
	public static function view( array $project, array $jobs, int $uid ): array {
		$sides  = self::sides( $uid, $project );
		$admin  = self::site_admin( $uid );
		$stock  = self::STOCK_PROJECT === (string) ( $project['id'] ?? '' );
		$pv     = class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on();
		$agree  = ! $stock && class_exists( 'ZJOB_Order_Gate' ) ? ZJOB_Order_Gate::refusal( $project, $jobs ) : '';
		$orders = $stock ? self::stock_orders() : self::for_project( (string) ( $project['id'] ?? '' ) );
		$around = $pv ? array() : self::around( $project, $orders );
		$out    = array();
		foreach ( $orders as $o ) {
			$o     = self::sync_po( $o, $project );
			$a     = self::agreement_refusal( $o, $project, $jobs );
			$out[] = self::order_view( $o, $uid, $sides, $admin, $a, $project, $around );
		}
		$forms = array();
		foreach ( self::forms() as $k => $f ) {
			$forms[] = array( 'key' => $k, 'label' => $f['label'] );
		}
		$op = ! $pv && in_array( self::SIDE_OPERATOR, $sides, true );
		return array(
			'orders'     => $out,
			'forms'      => $forms,
			'kinds'      => self::kind_labels(),
			'can_start'  => ! empty( $sides ) && '' === self::full( $stock, $orders ),
			'gate'       => '' !== $agree ? $agree : '',
			'po'         => $stock ? '' : self::po_for( $project ),
			'stock'      => $stock,
			// Who shows a PO at a supplier's counter, and for whom.
			'us'         => ! $pv && is_callable( array( 'ZDZ_Business_Profile', 'name' ) ) ? (string) ZDZ_Business_Profile::name() : '',
			'customer'   => $stock || $pv ? '' : (string) ( $project['customer_name'] ?? '' ),
			'badge'      => $stock && class_exists( 'ZJOB_Materials_Desk' ) ? ZJOB_Materials_Desk::badge( $uid ) : null,
			'approver'   => $stock && self::may_approve( $uid ),
			'today'      => self::today(),
			'placers'    => $op && $out ? self::placers() : array(),
			'me'         => $op ? $uid : 0,
			// Whether the forms show first, or the one line that opens them. For the screen only: nothing checks it.
			'sold_needs' => self::sold_needs_order( $project, $jobs ),
		);
	}

	/** One endpoint for every order action (signed-in, nonce, never the shared device). */
	public static function ajax_act(): void {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 || self::is_kiosk( $uid ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Not available on this account.', 'zorderz' ) ), 403 );
		}
		if ( ! self::ready() ) {
			wp_send_json_error( array( 'message' => __( 'Material orders are not set up yet. Reload in a moment.', 'zorderz' ) ), 503 );
		}
		$op  = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$pid = isset( $_POST['project_id'] ) ? sanitize_text_field( wp_unslash( $_POST['project_id'] ) ) : '';
		$res = 'find' === $op
			? self::find_jobs( $uid, $pid, isset( $_POST['words'] ) ? sanitize_text_field( wp_unslash( $_POST['words'] ) ) : '' )
			: self::act( $uid, $op, $pid, $_POST ); // phpcs:ignore WordPress.Security.NonceVerification -- checked above.
		if ( is_wp_error( $res ) ) {
			// `raced`: the order is not as this person's page showed it, so the page reads it again.
			wp_send_json_error( array( 'message' => $res->get_error_message() ) + ( 'zjob_order_raced' === $res->get_error_code() ? array( 'raced' => true ) : array() ), 400 );
		}
		wp_send_json_success( $res );
	}

	/**
	 * The jobs a warranty order on this Project may name, by a code, a customer's name or an address: only those this person
	 * may open and whose orders they may work on.
	 *
	 * @return array|WP_Error { found: [ { id, code, customer, address } ] }
	 */
	public static function find_jobs( int $uid, string $project_id, string $words ) {
		$words   = self::clean_text( $words, 60 );
		$project = class_exists( 'Zjob_Project' ) ? Zjob_Project::get( $project_id ) : null;
		if ( ! $project || ! self::may_act( $uid, $project ) ) {
			return new WP_Error( 'zjob_order', __( 'That project is not available.', 'zorderz' ) );
		}
		$ids = array();
		if ( mb_strlen( $words ) >= 3 ) {
			if ( class_exists( 'ZJOB_Materials_Desk' ) ) {
				$ids[] = ZJOB_Materials_Desk::project_for_code( $words );
			}
			if ( class_exists( 'ZJOB_Part_Stage' ) && method_exists( 'ZJOB_Part_Stage', 'search' ) ) {
				$ids = array_merge( $ids, array_column( (array) ZJOB_Part_Stage::search( $words, $uid, 20 ), 'id' ) );
			} elseif ( class_exists( 'ZJOB_Project_Locate' ) ) {
				$ids = array_merge( $ids, (array) ZJOB_Project_Locate::search( $words, 60 ) );
			}
		}
		$out = array();
		foreach ( array_unique( array_filter( array_map( 'strval', $ids ), 'strlen' ) ) as $id ) {
			$p = $id !== $project_id ? Zjob_Project::get( $id ) : null;
			if ( $p && self::may_act( $uid, $p ) ) {
				$out[] = array( 'id' => $id, 'code' => (string) ( $p['human_code'] ?? '' ), 'customer' => (string) ( $p['customer_name'] ?? '' ), 'address' => (string) ( $p['customer_address'] ?? '' ) );
				if ( count( $out ) >= 6 ) {
					break;
				}
			}
		}
		return array( 'found' => $out );
	}

	/**
	 * Do one action as $uid. Every check is made here (the browser's buttons are only a hint).
	 *
	 *   view       {}                                                  the panel as it is now
	 *   start      { form, body, why (shop stock), orig_project_id }   a new order, filled in from the estimate
	 *   save       { order_id, rev, body }
	 *   confirm    { order_id, rev, side }
	 *   ordered    { order_id, rev, via, placed_by, on }               undo: { order_id }
	 *   approve    { order_id, rev, yes, answer }                      shop stock; a no says why
	 *   check      { order_id, key, do: done | answer | undo, note }   one item of "Check before you confirm"
	 *   orig       { order_id, orig }                                  the job a warranty order is for; '' for this one
	 *   discard    { order_id }
	 *
	 * @return array|WP_Error the Project's orders panel after the action, with `told` (how many people a notice went to) and,
	 *                        after a start, `started` (what was filled in, and what was left out and why)
	 */
	public static function act( int $uid, string $op, string $project_id, array $in ) {
		$raced = __( 'Someone else changed this order a moment ago. Look at it again.', 'zorderz' );
		$no    = static function ( string $why ) use ( $raced ) {
			return new WP_Error( $why === $raced ? 'zjob_order_raced' : 'zjob_order', $why );
		};
		$stock = self::STOCK_PROJECT === $project_id;
		if ( $stock ) {
			// Shop stock: the materials desk's people only; the same answer as a missing Project otherwise.
			if ( ! self::desk_ok( $uid ) ) {
				return $no( __( 'That project is not available.', 'zorderz' ) );
			}
			$project = self::stock_project();
			$jobs    = array();
		} else {
			$project = class_exists( 'Zjob_Project' ) ? Zjob_Project::get( $project_id ) : null;
			if ( ! $project || ! class_exists( 'Zjob_Project_Visibility' ) || ! Zjob_Project_Visibility::may_view_project( $uid, $project ) ) {
				return $no( __( 'That project is not available.', 'zorderz' ) );
			}
			$jobs = Zjob_Project::jobs_for( $project_id );
		}
		$sides = self::sides( $uid, $project );
		$admin = self::site_admin( $uid );
		if ( ! $sides && ! ( $stock && 'approve' === $op && self::may_approve( $uid ) ) ) {
			return $no( __( 'You can see this order but not change it.', 'zorderz' ) );
		}
		if ( 'view' === $op ) {
			return self::view( $project, $jobs, $uid );
		}
		$order = null;
		if ( 'start' !== $op ) {
			$order = self::get( (int) ( $in['order_id'] ?? 0 ) );
			if ( ! $order || (string) $order['project_id'] !== $project_id || self::ST_DISCARDED === $order['status'] ) {
				return $no( __( 'That order could not be found.', 'zorderz' ) );
			}
			$order = self::sync_po( $order, $project );
		}
		$raw_body = isset( $in['body'] ) ? json_decode( wp_unslash( (string) $in['body'] ), true ) : null;
		$text     = static function ( string $k, int $max ) use ( $in ): string {
			return self::clean_text( isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? wp_unslash( (string) $in[ $k ] ) : '', $max );
		};
		$told    = 0;
		$started = null;
		global $wpdb;
		switch ( $op ) {
			case 'start':
				$form = sanitize_key( (string) ( $in['form'] ?? 'materials' ) );
				if ( ! self::form( $form ) ) {
					return $no( __( 'Pick an order form.', 'zorderz' ) );
				}
				$now  = $stock ? self::stock_orders() : self::for_project( $project_id );
				$full = self::full( $stock, $now );
				if ( '' !== $full ) {
					return $no( $full );
				}
				$too = self::too_many( $form, $raw_body );
				if ( '' !== $too ) {
					return $no( $too );
				}
				$body = self::clean_body( $form, is_array( $raw_body ) ? $raw_body : array() );
				$why  = '';
				if ( $stock ) {
					$why = $text( 'why', 300 );
					$why = '' !== $why ? $why : $body['notes'];
					if ( mb_strlen( $why ) < 5 ) {
						return $no( __( 'Say why the shop needs this stock: the approver reads it.', 'zorderz' ) );
					}
				}
				foreach ( $now as $o ) {
					if ( $form === $o['form'] && self::ST_OPEN === $o['status'] && (int) $o['created_by'] === $uid && 1 === $o['rev'] && (string) $o['created_at'] >= gmdate( 'Y-m-d H:i:s', time() - 5 ) ) {
						return self::view( $project, $jobs, $uid ); // the same press arrived twice
					}
				}
				$filled = array( 'units' => array(), 'used' => array(), 'left_out' => array(), 'over' => 0, 'also_on' => array() );
				if ( ! $body['units'] && ! $stock ) {
					$filled        = ZJOB_Order_Fill::fill( $form, ZJOB_Order_Fill::lines_for( $project ), self::forms(), $project, $now );
					$body['units'] = self::clean_body( $form, array( 'units' => $filled['units'] ) )['units'];
				}
				$orig = sanitize_text_field( (string) ( $in['orig_project_id'] ?? '' ) );
				if ( 'warranty' === $body['kind'] && '' !== $orig && ! self::may_name( $uid, $orig ) ) {
					return $no( __( 'The original job could not be found.', 'zorderz' ) );
				}
				$id = self::create( $project_id, $form, $body, $uid, $orig === $project_id ? '' : $orig, $why );
				if ( ! $id ) {
					return $no( __( 'The order could not be saved. Try again.', 'zorderz' ) );
				}
				$started = array( 'id' => $id, 'used' => count( $filled['used'] ) ) + array_intersect_key( $filled, array( 'left_out' => 1, 'over' => 1, 'also_on' => 1 ) );
				$order   = self::get( $id );
				if ( $stock && $order ) {
					$told = ZJOB_Order_Notices::tell( 'asked', $order, $project, $uid, array( 'why' => $why ) );
				}
				break;
			case 'save':
				if ( self::ST_OPEN !== $order['status'] ) {
					return $no( __( 'This order is not open.', 'zorderz' ) );
				}
				if ( ! is_array( $raw_body ) ) {
					return $no( __( 'The order did not arrive. Try again.', 'zorderz' ) );
				}
				$too = self::too_many( (string) $order['form'], $raw_body );
				if ( '' !== $too ) {
					return $no( $too );
				}
				if ( 0 === self::write_body( $order, self::clean_body( (string) $order['form'], $raw_body ), $uid, (int) ( $in['rev'] ?? 0 ) ) ) {
					return $no( $raced );
				}
				$fresh = self::get( (int) $order['id'] );
				if ( $fresh && self::is_stock( $fresh ) && 'approved' === ( $fresh['approval']['state'] ?? '' ) && 'asked' === self::stock_state( $fresh ) ) {
					$told = self::ask_again( $fresh, $project, $uid );
				}
				break;
			case 'confirm':
				$side = sanitize_key( (string) ( $in['side'] ?? '' ) );
				if ( self::ST_OPEN !== $order['status'] ) {
					return $no( __( 'This order is not open.', 'zorderz' ) );
				}
				if ( ! in_array( $side, array( self::SIDE_SELLER, self::SIDE_OPERATOR ), true ) || ! self::may_confirm( $order, $side, $uid, $sides, $admin ) ) {
					return $no( __( 'You cannot confirm this side of the order.', 'zorderz' ) );
				}
				if ( '' !== self::po_refusal( $order ) ) {
					return $no( self::po_refusal( $order ) );
				}
				if ( (int) ( $in['rev'] ?? 0 ) !== (int) $order['rev'] ) {
					return $no( $raced );
				}
				$snap = $order[ $side . '_ok' ];
				if ( is_array( $snap ) && (int) ( $snap['by'] ?? 0 ) === $uid && self::current( $order, $snap ) ) {
					break; // it stands already
				}
				if ( ! self::write_confirm( $order, $side, $uid ) ) {
					return $no( $raced );
				}
				$fresh = self::get( (int) $order['id'] );
				if ( $fresh ) {
					$other = $fresh[ self::SIDE_SELLER === $side ? 'operator_ok' : 'seller_ok' ];
					$told  = ZJOB_Order_Notices::tell( self::SIDE_SELLER === $side ? 'sold' : 'checked', $fresh, $project, $uid, is_array( $other ) ? array(
						'other' => class_exists( 'ZJOB_Accept_Notice' ) ? ZJOB_Accept_Notice::first_name_of( (int) ( $other['by'] ?? 0 ) ) : '',
						'diff'  => self::compare( (string) $fresh['form'], (array) ( $other['body'] ?? array() ), (array) $fresh['body'] ),
					) : array() );
				}
				break;
			case 'ordered':
				$why = self::order_refusal( $order, $uid, $sides, $admin, self::agreement_refusal( $order, $project, $jobs ), $project );
				if ( '' !== $why ) {
					return $no( $why );
				}
				$via   = sanitize_key( (string) ( $in['via'] ?? '' ) );
				$names = array_column( self::placers(), 'name', 'id' );
				$who   = (int) ( $in['placed_by'] ?? $uid );
				$day   = isset( $in['on'] ) ? self::valid_day( $text( 'on', 10 ), self::today() ) : self::today();
				if ( $who !== $uid && ! isset( $names[ $who ] ) ) {
					return $no( __( 'Pick who placed or picked up the order.', 'zorderz' ) );
				}
				if ( ! in_array( $via, self::VIA, true ) ) {
					return $no( __( 'Pick how it was placed: at the counter, by phone, by email, or on the order form.', 'zorderz' ) );
				}
				if ( '' === $day ) {
					return $no( __( 'Pick the day it was ordered. It cannot be a day to come.', 'zorderz' ) );
				}
				if ( isset( $in['rev'] ) && (int) $in['rev'] !== (int) $order['rev'] ) {
					return $no( $raced );
				}
				$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET status = %s, placed_by = %d, placed_via = %s, ordered_by = %d, ordered_at = %s, ordered_on = %s WHERE id = %d AND rev = %d AND status = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; values are placeholders.
					self::ST_ORDERED, $who, $via, $uid, current_time( 'mysql', true ), $day, (int) $order['id'], (int) $order['rev'], self::ST_OPEN ) );
				if ( 1 !== (int) $n ) {
					return $no( $raced );
				}
				$told = ZJOB_Order_Notices::tell( 'ordered', (array) self::get( (int) $order['id'] ), $project, $uid, array(
					'via'       => $via,
					'placed_by' => class_exists( 'ZJOB_Accept_Notice' ) ? ZJOB_Accept_Notice::first_name_of( $who ) : '',
					'day'       => self::day_said( $day ),
				) );
				break;
			case 'undo':
				if ( self::ST_ORDERED !== $order['status'] || ! in_array( self::SIDE_OPERATOR, $sides, true ) ) {
					return $no( __( 'Only the people who order materials can undo "Ordered".', 'zorderz' ) );
				}
				$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = %s, placed_by = 0, placed_via = '', ordered_by = 0, ordered_at = NULL, ordered_on = NULL WHERE id = %d AND status = %s", self::ST_OPEN, (int) $order['id'], self::ST_ORDERED ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; values are placeholders.
				if ( 1 === (int) $n ) {
					$told = ZJOB_Order_Notices::tell( 'reopened', (array) self::get( (int) $order['id'] ), $project, $uid );
				}
				break;
			case 'approve':
				// A shop-stock request answered by an approver: yes or no, for the order exactly as it stands now.
				if ( ! self::is_stock( $order ) || self::ST_OPEN !== $order['status'] || ! self::may_approve( $uid ) ) {
					return $no( __( 'Only an approver can answer a shop-stock request.', 'zorderz' ) );
				}
				if ( (int) $order['created_by'] === $uid && ! self::answers_alone( $uid ) ) {
					return $no( __( 'You asked for this yourself, so somebody else who approves shop stock answers it.', 'zorderz' ) );
				}
				$yes    = ! empty( $in['yes'] );
				$answer = $text( 'answer', 300 );
				if ( ! $yes && mb_strlen( $answer ) < 3 ) {
					return $no( __( 'Say why it is declined: whoever asked for it reads that.', 'zorderz' ) );
				}
				if ( isset( $in['rev'] ) && (int) $in['rev'] !== (int) $order['rev'] ) {
					return $no( $raced );
				}
				$a = is_array( $order['approval'] ?? null ) ? $order['approval'] : array();
				if ( in_array( $a['state'] ?? '', array( 'approved', 'declined' ), true ) ) {
					$a['history'] = self::history( $a );
				}
				unset( $a['changed'] );
				$a = array_merge( $a, array(
					'state'  => $yes ? 'approved' : 'declined',
					'by'     => $uid,
					'at'     => current_time( 'mysql', true ),
					'body'   => md5( (string) wp_json_encode( self::approval_basis( (array) $order['body'] ) ) ),
					'answer' => $answer,
				) );
				if ( ! self::write_approval( $order, $a ) ) {
					return $no( $raced );
				}
				$fresh = self::get( (int) $order['id'] );
				if ( $fresh ) {
					$told = ZJOB_Order_Notices::tell( $a['state'], self::sync_po( $fresh, $project ), $project, $uid, array( 'answer' => $answer ) );
				}
				break;
			case 'check':
				if ( self::ST_OPEN !== $order['status'] ) {
					return $no( __( 'This order is not open.', 'zorderz' ) );
				}
				$items = self::checks_of( $order, self::around( $project, $stock ? array( $order ) : self::for_project( $project_id ) ) );
				$why   = ZJOB_Order_Checks::tick( $order, $items, $text( 'key', 12 ), sanitize_key( (string) ( $in['do'] ?? '' ) ), $text( 'note', 300 ), $uid );
				if ( '' !== $why ) {
					return $no( $why );
				}
				break;
			case 'orig':
				if ( self::ST_OPEN !== $order['status'] ) {
					return $no( __( 'This order is not open.', 'zorderz' ) );
				}
				if ( $stock || 'warranty' !== (string) ( $order['body']['kind'] ?? '' ) ) {
					return $no( __( 'Only a warranty or service order names an original job. Choose that under "For" and save first.', 'zorderz' ) );
				}
				$orig = $text( 'orig', 40 );
				if ( '' !== $orig && ! self::may_name( $uid, $orig ) ) {
					return $no( __( 'The original job could not be found.', 'zorderz' ) );
				}
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET orig_project_id = %s WHERE id = %d AND status = %s', $orig === $project_id ? '' : $orig, (int) $order['id'], self::ST_OPEN ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; values are placeholders.
				break;
			case 'discard':
				if ( self::ST_OPEN !== $order['status'] ) {
					return $no( __( 'Only an open order can be discarded.', 'zorderz' ) );
				}
				if ( ! in_array( self::SIDE_OPERATOR, $sides, true ) && (int) $order['created_by'] !== $uid ) {
					return $no( __( 'Only whoever started this order, or the people who order materials, can discard it.', 'zorderz' ) );
				}
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET status = %s, updated_by = %d, updated_at = %s WHERE id = %d AND status = %s', self::ST_DISCARDED, $uid, current_time( 'mysql', true ), (int) $order['id'], self::ST_OPEN ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; values are placeholders.
				break;
			default:
				return $no( __( 'That is not something an order can do.', 'zorderz' ) );
		}
		// Counted in the platform's Usage view (a number at most, never a name): an order started, an order placed.
		if ( class_exists( 'ZDZ_Usage' ) && method_exists( 'ZDZ_Usage', 'record' ) && in_array( $op, array( 'start', 'ordered' ), true ) && ! self::on_test( (string) ( $project['id'] ?? '' ) ) ) {
			ZDZ_Usage::record( 'jobs', 'start' === $op ? 'order_started' : 'order_placed', $order ? (int) $order['id'] : 0 );
		}
		return self::view( $project, $jobs, $uid ) + array( 'told' => $told ) + ( $started ? array( 'started' => $started ) : array() );
	}

	/** Is this person the only one who could answer a shop-stock request, so that they answer their own too? */
	private static function answers_alone( int $uid ): bool {
		$named = self::approvers();
		if ( $named ) {
			return $named === array( $uid );
		}
		if ( function_exists( 'get_option' ) && get_option( 'zjob_solo_operator', false ) ) {
			return true; // one person runs everything
		}
		foreach ( function_exists( 'get_users' ) ? (array) get_users( array( 'role__in' => array( 'administrator', 'zdz_owner', 'zdz_admin' ), 'fields' => 'ID', 'number' => 50 ) ) : array() as $u ) {
			$id = (int) ( is_object( $u ) ? ( $u->ID ?? 0 ) : $u );
			if ( $id !== $uid && self::site_admin( $id ) ) {
				return false;
			}
		}
		return true;
	}

	/** An approval's earlier answers, the one it holds now added. */
	private static function history( array $a, array $more = array() ): array {
		$h   = is_array( $a['history'] ?? null ) ? $a['history'] : array();
		$h[] = array( 'state' => (string) $a['state'], 'by' => (int) ( $a['by'] ?? 0 ), 'at' => (string) ( $a['at'] ?? '' ), 'answer' => (string) ( $a['answer'] ?? '' ) ) + $more;
		return array_slice( $h, -20 );
	}

	/** Write an approval onto an order that has not changed since it was read. */
	private static function write_approval( array $order, array $a ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET approval = %s WHERE id = %d AND rev = %d AND status = %s', wp_json_encode( $a ), (int) $order['id'], (int) $order['rev'], self::ST_OPEN ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; values are placeholders.
	}

	/**
	 * Shop stock was changed after its yes: it is asked for again, on the record (the desk's count sees it), the yes kept in
	 * its history. @return int how many were told
	 */
	private static function ask_again( array $order, array $project, int $uid ): int {
		$a = (array) $order['approval'];
		$a = array( 'state' => 'asked', 'changed' => true, 'history' => self::history( $a, array( 'changed_by' => $uid, 'changed_at' => current_time( 'mysql', true ) ) ) ) + $a;
		unset( $a['body'], $a['answer'] );
		if ( ! self::write_approval( $order, $a ) ) {
			return 0;
		}
		$order['approval'] = $a;
		self::sync_po( $order, $project );
		return ZJOB_Order_Notices::tell( 'asked', $order, $project, $uid, array( 'changed' => true ) );
	}

	/** Is this Project a Privacy View account's test? What is done on one is never counted. */
	public static function on_test( string $project_id ): bool {
		return class_exists( 'ZJOB_Project_PV_Test' ) && ZJOB_Project_PV_Test::may_be_test( $project_id );
	}

	/** The lines of this Project's own estimate as an order reads them (ZJOB_Order_Fill::lines_from()). Never amounts. */
	public static function estimate_lines( string $project_id ): array {
		global $wpdb;
		$eid = class_exists( 'ZJOB_Project_Refs' ) ? (int) ZJOB_Project_Refs::get( $project_id, 'estimate' ) : 0;
		if ( $eid <= 0 || ! isset( $wpdb ) || ! class_exists( 'ZEST_DB' ) || ! is_callable( array( 'ZEST_DB', 'estimates_table' ) ) ) {
			return array();
		}
		return ZJOB_Order_Fill::lines_from( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT items_json FROM ' . ZEST_DB::estimates_table() . ' WHERE id = %d', $eid ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; the id is a placeholder.
	}
}
