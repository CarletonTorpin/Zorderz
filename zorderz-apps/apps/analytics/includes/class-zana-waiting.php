<?php
/**
 * ZANA_Waiting: questions that go with what somebody just asked, offered while the answer to it is written.
 *
 * An answer can take half a minute. Under it the page then offers up to three questions ("While you wait"): of the person's own
 * starter questions (ZANA_Starters) and of the ones here, those about the same thing as the question. One that is pressed waits
 * in line like a message that was typed. The page picks them by the words in the question, so no Ai and no other request has a
 * part in it.
 *
 * A subject is a list of words and a list of questions. The words are texts to translate too: a translation gives the words
 * people use for the subject in its own language. A question about the whole business is offered to those only who may read its
 * figures, and one about a person's own sales to those who sell (ZANA_Ledger_Access). A business adds or takes out subjects on the filter `zana_waiting_questions`; its own starter
 * questions count without that.
 *
 * None for the shared device, in Privacy View, or while a customer looks on (ZANA_Surface::config()).
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Waiting {

	/** The page takes at most so many subjects, words, and questions of each. */
	const MAX = 30;

	/**
	 * Rows of { words: a text with commas; all: questions for everybody; own: for people who sell and see their own figures;
	 * company: for those who may read the company's }.
	 */
	private static function subjects(): array {
		return array(
			array(
				/* translators: words, with commas between them, that people use when they ask about money that came in */
				'words'   => __( 'revenue, sales, sold, sell, income, earn, earned, bill, billed, invoice, invoices, invoiced, turnover, money, paid, unpaid, owed, overdue', 'zorderz' ),
				'own'     => array( __( 'How many jobs have I sold this month?', 'zorderz' ) ),
				'company' => array( __( 'How do this month\'s sales compare with the same month last year?', 'zorderz' ), __( 'Which month was the best this year?', 'zorderz' ), __( 'What is our average invoice this quarter?', 'zorderz' ), __( 'Which invoices are unpaid and past due?', 'zorderz' ) ),
			),
			array(
				/* translators: words, with commas between them, that people use when they ask about customers */
				'words'   => __( 'customer, customers, client, clients, people', 'zorderz' ),
				'all'     => array( __( 'Who am I waiting to hear back from?', 'zorderz' ) ),
				'company' => array( __( 'Who are our biggest customers this year?', 'zorderz' ), __( 'Who are our new customers this month?', 'zorderz' ), __( 'Where did our new customers come from this month?', 'zorderz' ) ),
			),
			array(
				/* translators: words, with commas between them, that people use when they ask about estimates */
				'words'   => __( 'estimate, estimates, quote, quotes, bid, bids, accepted, pending', 'zorderz' ),
				'own'     => array( __( 'Which of my estimates should I follow up on today?', 'zorderz' ) ),
				'company' => array( __( 'Which estimates are still open, oldest first?', 'zorderz' ), __( 'How many estimates became invoices this quarter?', 'zorderz' ), __( 'Which accepted estimates have no invoice yet?', 'zorderz' ) ),
			),
			array(
				/* translators: words, with commas between them, that people use when they ask what was sold */
				'words'   => __( 'product, products, item, items, kind, kinds, category, categories, pieces, units', 'zorderz' ),
				'company' => array( __( 'Which kinds of work brought in the most this quarter?', 'zorderz' ), __( 'Which kinds of work grew the most since last year?', 'zorderz' ), __( 'How many of each item did we sell this month?', 'zorderz' ) ),
			),
			array(
				/* translators: words, with commas between them, that people use when they ask about the people who sell */
				'words'   => __( 'salesperson, salespeople, rep, reps, seller, commission, team', 'zorderz' ),
				'own'     => array( __( 'How many jobs have I sold this month?', 'zorderz' ), __( 'What is my commission this month?', 'zorderz' ) ),
				'company' => array( __( 'How many jobs has each salesperson sold this month?', 'zorderz' ) ),
			),
			array(
				/* translators: words, with commas between them, that people use when they ask where work comes from */
				'words'   => __( 'lead, leads, source, sources, marketing, advertising, ads, referral, referrals', 'zorderz' ),
				'company' => array( __( 'Which leads have not been contacted yet?', 'zorderz' ), __( 'Where did our new customers come from this month?', 'zorderz' ), __( 'Which lead sources bring the most work?', 'zorderz' ) ),
			),
			array(
				/* translators: words, with commas between them, that people use when they ask about the days ahead */
				'words'   => __( 'schedule, calendar, appointment, appointments, visit, visits, today, tomorrow, job, jobs, project, projects', 'zorderz' ),
				'all'     => array( __( 'What is on my schedule today?', 'zorderz' ), __( 'What is scheduled for tomorrow?', 'zorderz' ), __( 'Which jobs are due this week?', 'zorderz' ) ),
			),
			array(
				/* translators: words, with commas between them, that people use when they ask about their hours */
				'words'   => __( 'hours, clock, clocked, worked, timesheet', 'zorderz' ),
				'all'     => array( __( 'How many hours did I work this week?', 'zorderz' ), __( 'What is on my schedule today?', 'zorderz' ) ),
			),
			array(
				/* translators: words, with commas between them, that people use when they ask about their mail */
				'words'   => __( 'email, emails, mail, inbox, reply, message, messages', 'zorderz' ),
				'all'     => array( __( 'Who needs a reply from me?', 'zorderz' ), __( 'Who am I waiting to hear back from?', 'zorderz' ) ),
			),
		);
	}

	/** The subjects for one person, as the page picks from them: rows of { words: string[], ask: string[] }. */
	public static function for_user( int $uid ): array {
		if ( $uid <= 0 ) {
			return array();
		}
		$ctx  = ZANA_Ledger_Access::context( $uid );
		$may  = array( 'company' => ZANA_Ledger_Access::may( $ctx, 'company' ), 'own' => ZANA_Ledger_Access::may( $ctx, 'list_own' ), 'all' => true );
		$rows = array();
		foreach ( self::subjects() as $s ) {
			$rows[] = array( 'words' => explode( ',', $s['words'] ), 'ask' => array_merge( array(), ...array_values( array_intersect_key( $s, array_filter( $may ) ) ) ) );
		}
		$out = array();
		foreach ( array_slice( (array) apply_filters( 'zana_waiting_questions', $rows, $uid ), 0, self::MAX ) as $r ) {
			$list = static function ( $v, int $max ): array {
				return array_slice( array_values( array_unique( array_filter( array_map( static function ( $x ) use ( $max ) { return is_scalar( $x ) ? mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', (string) $x ) ), 0, $max ) : ''; }, is_array( $v ) ? $v : array() ), 'strlen' ) ) ), 0, self::MAX );
			};
			$row = is_array( $r ) ? array( 'words' => array_values( array_unique( array_map( 'mb_strtolower', $list( $r['words'] ?? array(), 40 ) ) ) ), 'ask' => $list( $r['ask'] ?? array(), 200 ) ) : array();
			if ( ! empty( $row['words'] ) && ! empty( $row['ask'] ) ) {
				$out[] = $row;
			}
		}
		return $out;
	}
}
