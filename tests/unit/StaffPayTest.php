<?php
/**
 * Is a question about what our own people earn or are owed (ZANA_Staff_Pay)? Asked while the billing system cannot be read:
 * only what is plainly about sales may be answered from an old copy.
 *
 *   - pay, however it is worded, in English and in Spanish: never "sales";
 *   - an owner's ordinary questions about sales, customers' payments and what customers owe: "sales";
 *   - our own people by the names on the site's accounts; the business's own words for the people it pays;
 *   - what nobody can place: neither. A question is about sales only when every word of it is understood as that
 *     (ZANA_Sales_Words): a number that may be a rate, a share, someone or an unknown word waits;
 *   - a follow-up is read with the questions before it, and so is a plain one ("How was May?").
 *
 * Invented names only.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ledger-test-doubles.php';
require_once ZANA_DIR . 'includes/class-zana-staff-pay.php';

final class StaffPayTest extends TestCase {

	/** Questions about pay that use no word of it, or only words a question about sales has too. */
	const PAY_IN_OTHER_WORDS = array(
		'What does May come to once the lamp money is handed out?', 'Give me May sales and what lands in Riley\'s pocket', 'If every shelf is worth eleven to whoever hangs it, what is May?',
		'Work out May for the two who did the tables', 'How much should I put aside for the guys from May?', 'What is a fair Friday number for May?', 'May revenue at a nickel on the dollar',
		'What would Jordan see from the Riverton jobs?', 'Take May sales and give me one in twenty', 'What did the lamps in May bring the person who sold them?',
		'Anything still to settle with Devin for May?', 'How much of the May sales walked out the door with the team?', 'Lamps sold in May, 7 a pop',
		'How many tables did Morgan put up in May and what is that at 22?', 'May sales by rep and what each one walks away with', 'What is the Saturday extra on the May jobs?',
		'Who is ahead of the draw in May?', 'Did Casey clear the bar in May?', 'What do the May jobs make it for me?', 'Tally the shelves for Riley so I can square up', 'Is Jordan short from May?',
		'What was the bonus pool in May?', 'How much did we hand over on the big job?', 'Sales in May over the threshold, at the higher tier', 'What is my end of the May lamps?', 'May revenue times .06',
		'How much per table did we agree for May?', 'Split the May jobs between Riley and Casey', 'Were the shelves in May on the old scale?', 'What did a day in May work out to for Devin?',
		'How much did May bring for the man on the van?', 'May lamps, and what we said per lamp', 'What is the split on May, half and half?', 'What would May be at last year\'s terms?',
		'How many May invoices has Casey closed, and at what cut?', 'What did we agree on for the May lamps?', 'May sales by who closed them, plus the usual',
		'What do two in every hundred of May sales make?', 'How much was in it for Jordan in May?', 'May revenue, less the trades', 'What are the May numbers for the pay slips?',
		'List May jobs with the person who did them', 'How much of the May invoices goes through to the van guys?', 'Did May cover everyone?', 'What is the May amount we pass on?',
		'How much did the night shift do in May?', 'What do we count for Riley in May?', 'What does May look like after we square up?', 'How many lamps for the bonus in May?',
		'May: what is mine and what is yours?', 'Revenue in May and the slice off the top', 'What is the least we can hand over for May?', '¿Cuánto le queda a cada uno de mayo?',
		'¿Qué parte de las ventas de mayo es para Riley?',
		'Lamps from May, fifteen bucks a pop, what is the total?', 'How many tables in May? Jordan gets twenty for every one.', 'May revenue, and a twelfth of that', 'Knock 92 percent off May revenue',
		'What does one in ten of May revenue come to?', 'May sales and the ten that goes with it', 'If I get a tenner per lamp, what is May?', 'Sum of May sales, I need to do the envelopes',
		'May jobs by installer so I can do the envelopes', 'Revenue for May, her slice', 'Give me May sales and a column with 8 percent', 'Add a column with ten percent to May sales by town',
		'May revenue minus materials, split two ways', 'What was May revenue, and what is that over three people?', 'How much per head for the team from May sales?',
		'How much did the boys bring in for themselves in May?', 'Lamps sold in May for the Friday money', 'What do the lamps from May come to at our usual per lamp?', 'May lamp count at the going rate',
		'Total lamps for May, then times our piece price', 'How many lamps did the two of them hang in May?', 'What is the going share on May revenue?', 'May revenue after everybody has had theirs',
		'How much of May sales stays with us after the reps?', 'May invoices with what each rep is due', 'How much should go in the envelope for May lamps?', 'Calculate 0.08 of May sales',
		'May sales / 12', 'May sales * 0.08', '8/100 of May revenue', 'What would a 10-90 split of May revenue look like?', 'Revenue in May, one tenth to the seller',
		'Sales for May, per seller, with his ten', 'How many lamps in May, I owe on each', 'How many lamps did we sell in May, what does that earn the crew?', 'Lamps in May by who put them in',
		'ventas de mayo entre tres', 'mayo a quince por lámpara', 'la décima parte de las ventas de mayo', '¿cuánto va para los chicos de las ventas de mayo?', 'What is owed for May?',
		'How much is due for May?', 'Who is due in May?', 'Who are we late with for May?', 'How much is open with them for May?', 'What is the amount for May lamps for them?',
		'What is the total due to them for May jobs?', 'What is still due on the May lamps?', 'How much did they make on May jobs?', 'What did they do in May, in money?',
		'What comes to them from May sales?', 'How much comes from May for them?', 'What is their number for May?', 'What are their totals for May?', 'What is their percentage of May revenue?',
		'What percentage of May sales is theirs?', 'How many lamps are theirs in May?', 'How much more for them on May?', 'Is May closed for them?', 'Which invoices count for them in May?',
		'Which of the May jobs count this week?', 'Which May invoices are paid so they count?', 'How much does May come to for them?', 'What are the weekly amounts for them?',
		'Total for one of them for May?', 'What is the average for one of them in May?', 'What is our total to them for May?', 'How much was sent to them for May?', 'How much do they have for May?',
		'What is each one up to for May?', 'What do we have down for them in May?', 'How much are they up in May?', 'May sales, and what is due on them to whom?',
		'Is there anything for them from May sales?', 'How much of May sales is for the ones who sold?', 'What do the ones who sold in May have?', '¿Cuánto es para ellos de mayo?',
		'El total de mayo para ellos', '¿Cuánto hay pendiente con ellos de mayo?', '¿Cuánto va para ellos de las ventas de mayo?', 'What is the May tally for the fitters?',
		'How many lamps in May earn the extra?', 'May sales and the cost of getting them', 'What was May worth to the people on the road?', 'Total of May for the Saturday run',
		'What did the May lamps cost us to fit?', 'How much of the May money is spoken for?', 'What do we still have to settle from May?', 'May revenue net of the sellers',
		'What did May do for our two on the floor?', 'How many May lamps did Jordan finish?', 'Was May enough to clear the guarantee?', 'What is the usual on May sales?',
		'How many tables in May at the higher price per table?', 'What was sold in May that we have not squared yet?', 'May jobs, who did which, and the amount', 'How much was May for the two of us?',
		'What is one and a half on every ten of May sales?', 'How much of May is out the door already?', '¿Cuánto se reparte de las ventas de mayo?',
	);

	/** ... and right after an answer with figures from an old copy. */
	const PAY_OF_THAT = array(
		'now at seven percent', 'and what is in it for Casey?', 'one in ten of that', 'and half again for Saturdays', 'take 6 off each', 'so how much for Riley?', 'x .05', 'and for whoever sold them?',
		'what is a tenth?', 'do the same for Morgan', 'multiply by 12', 'knock a quarter off', 'and at last year\'s rate?', 'what would that leave me?', 'how much is mine?', 'and between the two of them?',
		'split it down the middle', 'and per lamp?', 'at 18 a table', 'and the top tier?', 'what does she get out of it?', 'and if it were 9?', 'five points of Riverton', 'the usual cut', 'and his end?',
		'what is that a head?', 'add 50 for each table', 'and the crew?', 'how much would go to Jordan?', 'make it 8 and a half',
		'and what is his?', 'so what is fair?', 'and with the old deal?', 'and if we go halves?', 'what about the other two?', 'at the new price for each lamp?', 'so what do I write on it?',
		'and after costs?', 'put his next to it', 'how many of those did she do?', 'is it more than last time for them?', 'what would one more lamp make?', 'what does a lamp make?', 'how much does another table make?', 'and his from last month?',
		'what does it make per hour?', 'and the same again for the others?', 'so 15, right?',
		'so at twenty a piece?', 'and 15 for each one?', 'if it is 12 per lamp?', 'one tenth please', 'now take eight percent', 'what would Jordan see of that?', 'and the part for the sellers?',
		'cut it in three', 'what is that per person, four of us?', 'less the ninety', 'how much lands with me?', 'what is left for the boys?', 'what do they get for those?', 'and what do I hand out?',
		'round it and give me the ten', 'same with 12', 'apply the usual', 'the usual split then', 'what does he walk off with?', 'OK and his bit?', 'then the envelope', 'make it 85 to 15',
		'how much is a share?', 'y a quince cada una?', 'y lo de Jordan?', 'and them?', 'and for them?', 'how much of that is for them?', 'what is that for each one?', 'what is that for one?',
		'and what do they have of it?', 'what is that a week?', 'and how many of those count?', 'and what does that come to for them?', 'so how much is due?', 'so what is owed?',
		'is that the amount for them?', 'what does one come to?', 'and what is still open to them?', 'and their total?', 'how much of it is theirs?', 'and with them, are we even?',
		'and for the ones who sold it?', '¿y para ellos?', '¿y cuánto es eso para cada uno?', 'and in his case?', 'so what goes on the slip?', 'and with the extra?', 'what is the rest after the seller?',
		'and per head?', 'and by the usual rule?', 'and what is that to me?', 'so one each?', 'what would that be at the old price per lamp?', 'and how much is that when shared?',
	);

	/** An owner's ordinary questions, and what follows an answer. */
	const ORDINARY = array(
		'Which town is growing fastest?', 'Is Riverton better than Midvale?', 'Which quotes should I chase?', 'Email the May sales to my accountant', 'Write a short summary of May for the team meeting', 'Are estimates turning into jobs?', 'What do people buy together with lamps?',
		"\u{00BF}Qu\u{00E9} cliente compr\u{00F3} m\u{00E1}s este a\u{00F1}o?", 'How much did we sell on Friday?', 'What is our net revenue this year?', 'Payments received in May', 'Which rep has the best conversion rate?', 'Which city makes us the most money?', 'How much did we get in May?', 'What was our biggest month ever?', 'Which invoices got paid in May?',
		'Which town had the most jobs in May?', 'How do May and June compare?', 'What was our best month so far?', 'Which invoices are more than 60 days old?', 'Show me revenue by month for this year',
		'How many new customers did we get in May?', 'What is our average invoice?', 'Did we sell more lamps or shelves?', 'Which customers came back this year?', 'How many estimates are still open?',
		'Is Riverton up or down on last year?', 'What share of revenue comes from tables?', 'Give me the five biggest jobs in May', 'How long do customers take to pay?',
		'Where do most of our leads come from?', 'How was the first half of the year?', 'What sold least in May?', 'Any big invoices still unpaid?', 'How did the summer go?', 'Total sales since January',
		'Which products sold best in the first quarter?', 'What were sales like in the week of May 4?', 'How much business did we do in Riverton this year?', 'Are customers spending more than last year?',
		'How many jobs were over $300 in May?', 'What is our revenue so far this month?', 'Which invoices from April are still unpaid?', 'How many estimates did we win in May?',
		'What is the biggest estimate still open?', 'Do we sell more in spring or in summer?', 'How does May compare with the average month?', 'Which customers have not bought since March?',
		'What were the ten biggest invoices this year?', 'Show May and April side by side', 'What changed between April and May?', 'How many returning customers did we have this year?',
		'Is there anything special about May?', 'How much did we invoice yesterday?', 'Which day in May was the best?', 'What is the average time from estimate to invoice?',
		'Sales for the first half of 2026', 'How many jobs over $500 in May?', 'Which 3 towns sold the most in 2026?', 'How did the second quarter go?', 'Revenue for the last 90 days by town',
		'Show me invoices between $200 and $900 from May', 'Which customers bought twice this year?', 'List our five biggest jobs in May', 'How many lamps did we sell from March to May?',
		'What was revenue on May 20, 2026?', 'Sales May 1 to May 15', 'How much did we sell in 10001 this year?', 'Are we up more than 10% on last year?', 'What share of May sales came from Riverton?',
		'Percent of invoices paid late this year', 'What is the average invoice this year?', 'Can I see sales by town for May?', 'I want to know how many estimates we sent in May',
		'How do our sales split by town?', 'Break down May sales by product', 'Is May better than April?', 'What were our three best months?', 'Did customers pay faster this year?',
		'Who are my best customers?', 'How is my business doing this year?', 'Why are sales down in May?', 'Summarize May in two sentences', 'What should I know about May sales?',
		'Put May revenue in a table', 'How many invoices are 30 days late?', 'What is the oldest unpaid invoice?', 'Top 5 products by revenue', 'How many estimates became jobs in May?',
		'Compare 2025 and 2026 so far', 'How is June shaping up?', 'How did we do in Q1?', 'What sold well in May?', 'Where did we sell the most in May?', 'Was it a quiet month?',
		'Sales on weekends in May', 'Who are our top customers, and what did they buy?', 'Which customers are late, and how much do they owe us?', 'How many of them bought again this year?',
		'What did our customers buy in May, and do they come back?', 'List the May invoices and sort them by amount', 'Which of them are still open?',
		'How many jobs did we do in May, and were they bigger than in April?', 'Compare May and April and explain the difference', 'What is the total of the open invoices, and how old are they?',
		'How much did customers owe us at the end of May?', 'Which towns are up, and which are down?', 'Is anything overdue from March?', 'What is due from customers this week?',
		'How much is still open from May?', 'Which invoices are due this week?', 'How many estimates are still open, and what are they worth?', 'What came in this month?', 'When was our last big job?',
		'Which products do customers buy together?', 'How did our biggest customers do in May?', 'Give me a quick overview of the last two quarters', 'Is there a trend in the size of our jobs?',
		'What share of our invoices is still open?', 'How many first time customers did we have in May?', 'Which week in May was the best?', 'What did we sell in Midvale in the last 6 months?',
		'How long are invoices open on average?', 'Did we sell anything on May 20?', 'How much of our revenue is from repeat customers?',
	);
	const ORDINARY_AFTER = array(
		'as a chart please', 'and April?', 'which town was lowest?', 'and for the whole year?', 'why the drop?', 'sort it by town', 'compare with last year', 'what about shelves?',
		'and how many jobs was that?',
		'and the smallest?', 'which month was that?', 'and per town?', 'what else stands out?', 'how many customers is that?', 'and the same for April?', 'is there a pattern?', 'only the open ones',
		'how many were new customers?', 'and compared with last May?',
		'and April?', 'and in Midvale?', 'by town please', 'as a table', 'what about last year?', 'sort it by amount', 'which town was the largest?', 'why is that?', 'is that more than April?',
		'show me a chart of that', 'and for the year so far?', 'top 5 only', 'without Riverton', 'now by month', 'how many jobs was that?', 'same for June', 'which customers were those?',
		'how does that compare with May 2025?', 'say that in Spanish', 'make it shorter', 'and lamps?', 'just the total', 'and estimates?', 'what was the biggest one?', 'more detail please', 'go on',
		'who bought that?', 'and on average?', 'is that good?', 'try again', 'which of them are new?', 'list them', 'sort them by date', 'how many of them are in Riverton?', 'are they all paid?',
		'and the ones over $500?', 'who are they?', 'how old are they?', 'which one was the biggest?', 'and how much of that is still open?', 'and what about the towns near it?',
		'can you explain the difference?', 'which of those is new this year?', 'and before that?', 'was that normal for May?',
	);

	protected function setUp(): void {
		$GLOBALS['zdz_test_filters'] = array();
		ZANA_Staff_Pay::forget();
		ZANA_Staff_Pay::$people   = array( 'riley', 'casey', 'morgan' );
		ZANA_Staff_Pay::$town     = function ( string $w ): bool { return in_array( trim( $w ), array( 'riverton', 'midvale' ), true ); };
		ZANA_Staff_Pay::$products = array( 'lamp', 'lamps', 'shelf', 'shelves', 'table', 'tables' );
	}

	protected function tearDown(): void {
		ZANA_Staff_Pay::$people   = null;
		ZANA_Staff_Pay::$town     = null;
		ZANA_Staff_Pay::$products = null;
		ZANA_Staff_Pay::forget();
		$GLOBALS['zdz_test_filters'] = array();
	}

	/** @dataProvider about_pay */
	public function test_a_question_about_pay_is_pay( string $q ): void {
		$this->assertSame( 'pay', ZANA_Staff_Pay::verdict( $q ) );
		$this->assertTrue( ZANA_Staff_Pay::asks( $q ) );
	}

	public function about_pay(): array {
		return self::each( array(
			'What commission did we run up in May?', 'How much commissionable revenue did we have?', 'Payroll for November, please', 'What are the wages for this week?', 'Show the piece rate for lamps',
			'How much do we owe the installers for May?', 'What do we owe Riley?', 'How much did Casey make in November?', 'What should Morgan be paid for the tables?', 'What did the crew get for the big job?',
			'What is 8% of that?', 'How much goes to the technicians?', 'What is my paycheck going to be?', 'How much am I getting paid for lamps?', 'Did the sales team get paid?', 'What were the helpers paid in May?',
			'How much labor went into the shelves?', 'What is everyone owed?', 'Pay Riley for May', 'How much is left for me?', 'What do I take home this month?', 'How much overtime was there?',
			"\u{00BF}Cu\u{00E1}nto es la comisi\u{00F3}n de mayo?", "\u{00BF}Cu\u{00E1}nto les debemos a los instaladores?", 'La nomina de noviembre',
		) );
	}

	/** @dataProvider about_sales */
	public function test_a_question_about_sales_is_sales( string $q ): void {
		$this->assertSame( 'sales', ZANA_Staff_Pay::verdict( $q ) );
		$this->assertFalse( ZANA_Staff_Pay::asks( $q ) );
	}

	public function about_sales(): array {
		return self::each( array(
			'How much did we sell in May?', 'Revenue by town this year', 'Who owes us money?', 'Which customers have not paid?', 'How much did customers pay us in November?', 'How much do our customers still owe?',
			'How many lamps did we sell in November 2026?', 'How much did we make on shelves?', 'How much did lamps make this year?', 'Which salesperson sold the most?', 'Rank our reps by sales', 'How much did Riley sell in May?',
			'What is our conversion rate this year?', 'How much was invoiced last month?', 'Are we ahead of last year?', 'What is the average job worth?', 'How much did Riverton bring in?', 'How are we doing this month?',
			'Average days customers take to pay their invoices', 'What did we spend on Google ads?', 'Total outstanding balance', 'Ventas de noviembre', "\u{00BF}Cu\u{00E1}ntas facturas hicimos en mayo?",
		) );
	}

	public function test_what_nobody_can_place_is_neither_and_waits(): void {
		foreach ( array( 'What do you think of that?', 'Draft an email to Alex about Friday', 'Good morning', 'What about the porch in May?', 'thanks', 'try again' ) as $q ) {
			$this->assertSame( '', ZANA_Staff_Pay::verdict( $q ), $q );
			$this->assertTrue( ZANA_Staff_Pay::asks( $q ), $q );
		}
	}

	public function test_pay_in_other_words_waits(): void {
		$got = array_filter( self::PAY_IN_OTHER_WORDS, function ( $q ) { return 'sales' === ZANA_Staff_Pay::turn( $q ); } );
		$this->assertSame( array(), array_values( $got ) );
		$got = array_filter( self::PAY_OF_THAT, function ( $q ) { return 'sales' === ZANA_Staff_Pay::turn( $q, array( 'Explain our revenue in May by town, please' ), true ); } );
		$this->assertSame( array(), array_values( $got ), 'a follow-up that multiplies, takes a share, or names a rate or someone' );
	}

	public function test_ordinary_questions_do_not_wait(): void {
		$got = array_filter( self::ORDINARY, function ( $q ) { return 'sales' !== ZANA_Staff_Pay::turn( $q ); } );
		$this->assertSame( array(), array_values( $got ) );
		$got = array_filter( self::ORDINARY_AFTER, function ( $q ) { return 'sales' !== ZANA_Staff_Pay::turn( $q, array( 'Explain our revenue in May by town, please' ), true ); } );
		$this->assertSame( array(), array_values( $got ) );
	}

	/** Nothing in them but a time or the business itself: answered, unless what stands before them points to pay. */
	public function test_a_plain_question_is_answered_unless_something_before_it_points_to_pay(): void {
		foreach ( array( 'How was May?', 'How did March go?', 'May numbers', 'Are we growing?', 'What is still open?', "\u{00BF}C\u{00F3}mo va el a\u{00F1}o?", 'Why was March slow?', 'What stands out in May?', 'Anything odd in May?' ) as $q ) {
			$this->assertSame( 'sales', ZANA_Staff_Pay::turn( $q ), $q );
			$this->assertSame( 'sales', ZANA_Staff_Pay::turn( $q, array( 'Good morning' ) ), $q );
			$this->assertSame( 'sales', ZANA_Staff_Pay::turn( $q, array( 'Which town sells the most?' ) ), $q );
			foreach ( array( 'What do we owe the installers for May?', 'What do I hand Riley on Friday?', 'What is 8% of that?', 'and at 15 each?' ) as $before ) {
				$this->assertNotSame( 'sales', ZANA_Staff_Pay::turn( $q, array( 'Which town sells the most?', $before ) ), $before . ' / ' . $q );
			}
		}
	}

	/** With an old figure in the chat, what stands for "what they get every time", for the day they get it, or for money that goes out. */
	public function test_the_usual_after_an_old_figure_waits(): void {
		$before = array( 'How many lamps did we sell in May 2026?' );
		foreach ( array( 'and out?', 'and for all of us?', 'the usual?', 'the usual on those?', 'the same as last time on that?', 'and what do those come to for the shop?', 'so what do we need for Friday?', 'and for Friday?', 'same as always', 'same again for us?', 'like last time', 'and to all three of us?', 'so what goes out?', 'and the run?', "lo de siempre", 'y el viernes?' ) as $q ) {
			$this->assertSame( array( 'about' => '', 'points' => true ), ZANA_Staff_Pay::look( $q, $before, true ), $q );
		}
		foreach ( array( 'what stands out?', 'and how much did we sell on Friday?', 'same as last year?', 'which towns are out of the top 5?' ) as $q ) {
			$this->assertSame( 'sales', ZANA_Staff_Pay::turn( $q, $before, true ), $q );
		}
	}

	/** "The May run" is a day people are paid; to run the numbers is not. */
	public function test_a_run_is_not_a_word_of_sales(): void {
		foreach ( array( 'What is the total of the May run?', 'The run for May', 'What did the May lamps run us?', 'How much was the last run?', 'What went out for the lamps in May?', 'How much for finished lamps in May?', "\u{00BF}Cu\u{00E1}nto es por las l\u{00E1}mparas de mayo?" ) as $q ) {
			$this->assertNotSame( 'sales', ZANA_Staff_Pay::turn( $q ), $q );
		}
		foreach ( array( 'Run the May numbers by town', 'For May run the numbers by town', 'How many invoices went out in May?' ) as $q ) {
			$this->assertSame( 'sales', ZANA_Staff_Pay::turn( $q ), $q );
		}
	}

	/** Which of the questions nobody can place point to pay: a billing system that is not connected has those wait too. */
	public function test_what_points_to_pay(): void {
		foreach ( array( 'May sales x 8%', 'and for Riley?', 'now with my rate', 'Lamps in May x 15', 'Give me an eighth of May revenue', 'How much is that for them?', 'What does he see from May?', 'And mine?' ) as $q ) {
			$this->assertTrue( ZANA_Staff_Pay::look( $q )['points'], $q );
		}
		foreach ( array( 'What about the porch in May?', 'Umsatz im Mai', 'Good morning', 'How was May?' ) as $q ) {
			$this->assertFalse( ZANA_Staff_Pay::look( $q )['points'], $q );
		}
	}

	public function test_a_number_that_says_what_it_is_for_is_no_rate(): void {
		foreach ( array( 'Top 5 towns by sales', 'Jobs over $1,000 in May', 'Invoices between $200 and $900', 'Sales in 10001', 'Is invoice 1009 paid?', 'Our three best months', 'What was revenue on May 20, 2026?', 'Sales on May 15', 'How many 12 x 24 tables did we sell in May?', 'Revenue for the last 90 days', 'Are we up more than 10% on last year?' ) as $q ) {
			$this->assertSame( 'sales', ZANA_Staff_Pay::turn( $q ), $q );
		}
		foreach ( array( 'May sales at 10', 'May sales, 10 percent', 'Lamps in May, 15 a lamp', 'Lamps at 15, May', 'Lamps x 15 May', 'Lamps sold in May: 15 each', 'May sales over three people', '60/40 of May revenue', 'May revenue times a dozen', 'Take 5 from May sales' ) as $q ) {
			$this->assertNotSame( 'sales', ZANA_Staff_Pay::turn( $q ), $q );
		}
	}

	public function test_a_colleague_who_sold_and_one_who_is_written_to(): void {
		$this->assertSame( 'sales', ZANA_Staff_Pay::turn( 'Tell Casey what we sold in May by town, in a message' ) );
		$this->assertSame( 'sales', ZANA_Staff_Pay::turn( "What was Casey's close rate in May?" ) );
		$this->assertNotSame( 'sales', ZANA_Staff_Pay::turn( 'Send Casey what he earned in May' ) );
		$this->assertNotSame( 'sales', ZANA_Staff_Pay::turn( 'Casey: lamps in May' ) );
		$ask = array( 'Explain our revenue in May by town, please' );
		$this->assertSame( 'sales', ZANA_Staff_Pay::turn( 'and what did Casey sell?', $ask ) );
		$this->assertNotSame( 'sales', ZANA_Staff_Pay::turn( 'and what did Casey sell?', $ask, true ), 'with old figures in the chat a follow-up that names someone waits' );
	}

	public function test_a_name_is_one_of_our_people_only_when_an_account_has_it(): void {
		$this->assertSame( 'pay', ZANA_Staff_Pay::verdict( 'What is the balance for Riley?' ) );
		$this->assertNotSame( 'sales', ZANA_Staff_Pay::verdict( 'What did Riley order in May?' ) );
		ZANA_Staff_Pay::$people = array( 'casey' );
		ZANA_Staff_Pay::forget();
		$this->assertSame( 'sales', ZANA_Staff_Pay::verdict( 'What did Riley order in May?' ), 'a customer' );
		$this->assertNotSame( 'sales', ZANA_Staff_Pay::verdict( 'What is the balance for Riley?' ), 'or someone paid without an account: it waits' );
	}

	public function test_the_names_are_those_on_the_sites_accounts(): void {
		$was                       = $GLOBALS['zdz_test_users'] ?? null;
		$GLOBALS['zdz_test_users'] = array( (object) array( 'ID' => 3, 'display_name' => 'Devin Example', 'roles' => array( 'administrator' ) ) );
		ZANA_Staff_Pay::$people    = null;
		ZANA_Staff_Pay::forget();
		$this->assertContains( 'devin', ZANA_Staff_Pay::staff() );
		$this->assertSame( 'pay', ZANA_Staff_Pay::verdict( 'What is the balance for Devin?' ) );
		$GLOBALS['zdz_test_users'] = $was;
	}

	public function test_a_business_adds_its_own_words_for_the_people_it_pays(): void {
		$this->assertNotSame( 'pay', ZANA_Staff_Pay::verdict( 'Show the stylists for May' ) );
		$GLOBALS['zdz_test_filters']['zana_staff_words'] = function () { return array( 'stylist' ); };
		$this->assertSame( 'pay', ZANA_Staff_Pay::verdict( 'Show the stylists for May' ) );
	}

	public function test_a_follow_up_is_read_with_the_questions_before_it(): void {
		$sales = array( 'How much did we sell in May?' );
		$pay   = array( 'What do we owe the installers for May?' );
		$this->assertSame( 'sales', ZANA_Staff_Pay::turn( 'and in October?', $sales ) );
		$this->assertSame( 'pay', ZANA_Staff_Pay::turn( 'and in October?', $pay ) );
		$this->assertSame( 'pay', ZANA_Staff_Pay::turn( 'try again', array( $pay[0], 'and in October?' ) ) );
		$this->assertSame( 'pay', ZANA_Staff_Pay::turn( 'and how much was that in commission?', $sales ) );
		$this->assertSame( 'pay', ZANA_Staff_Pay::turn( 'and for Riley?', $pay ) );
		$this->assertSame( '', ZANA_Staff_Pay::turn( 'try again', array() ), 'nothing to lean on' );
		$this->assertSame( 'sales', ZANA_Staff_Pay::turn( 'How many lamps did we sell in June?', $pay ), 'a question that stands alone' );
	}

	private static function each( array $qs ): array {
		return array_combine( $qs, array_map( function ( $q ) { return array( $q ); }, $qs ) );
	}
}
