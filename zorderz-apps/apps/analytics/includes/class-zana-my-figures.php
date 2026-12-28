<?php
/**
 * ZANA_My_Figures — a salesperson's own work, answered from the stored-data ledger for someone who does not see the
 * company's figures: "How many jobs have I sold this month?", "Which of my estimates are still open?".
 *
 *   - own documents only: the ones that carry one of the person's salesperson codes. The codes come from their account,
 *     never from the question; a question about a colleague or about the company is not answered here.
 *   - counts, never money: no sum, no average, no share of money is worked out or written, whatever was asked. The answer
 *     says so when the question was about money.
 *   - customers' names only for someone who may list their own customers (ZANA_Ledger_Access: `list_own`), so never in
 *     Privacy View.
 *
 * ZANA_Ledger_Answers::resolve() reads the question and sends it here (`counts` in its filters); lists() reads the two
 * lists it does not; data_context() hands the same counts to the model for a question no rule answers.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_My_Figures extends ZANA_Ledger_Answers {

	/** An estimate older than this many days is counted in a list, not listed. */
	const OPEN_DAYS = 90;

	/** Lines of a list. */
	const LINES = 20;

	/** Words that make a question about the person asking. */
	const OWN = '/\b(?:my|mine|i|i\'m|i\'ve|i\'d|me|myself)\b/';

	public static function init(): void {
		add_filter( 'zdz_analytics_data_context', array( __CLASS__, 'data_context' ), 16, 4 );
	}

	/** Is this person answered here: their own counts, and not the company's figures? */
	public static function serves( array $ctx ): bool {
		return ZANA_Ledger_Access::may( $ctx, 'mine' ) && ! ZANA_Ledger_Access::may( $ctx, 'company' );
	}

	/** Does a question (norm()) ask about the asker's own work? */
	public static function asks_own( string $m ): bool {
		return (bool) preg_match( self::OWN, $m );
	}

	/** What someone whose account carries no salesperson code is told. */
	public static function no_code(): string {
		return __( 'There is no salesperson code on your account, so I can\'t tell which jobs and estimates are yours. An administrator can add your code to your account.', 'zorderz' );
	}

	private static function no_money(): string {
		return '_' . __( 'Your account shows counts here, not amounts.', 'zorderz' ) . '_';
	}

	/* ─────────────────────────── a question answered by rule ─────────────────────────── */

	/** The filters of a question about the person's own work, from what the reader found; null when it is about anybody else. */
	public static function own_filters( array $f, array $ctx ): ?array {
		$codes = (array) $ctx['codes'];
		$self  = $f['reps'] && ! array_diff( $f['reps'], $codes );
		if ( ! $codes || ! self::serves( $ctx ) || ! ( $f['mine'] || $self ) || 'rep' === $f['group'] || ! empty( $f['list'] ) ) {
			return null;
		}
		if ( 'customer' === $f['group'] && ! ZANA_Ledger_Access::may( $ctx, 'list_own' ) ) {
			return null;
		}
		$f['reps']   = $codes;
		$f['mine']   = true;
		$f['counts'] = true;
		return $f;
	}

	/** A resolved question of theirs (own_filters()), answered with counts. no_percent: how many only, no share and no change (ZANA_Shop_Counts). */
	public static function counts( array $f, bool $quick ): string {
		$pc  = static function ( string $said ) use ( $f ): string { return empty( $f['no_percent'] ) ? ' (' . $said . ')' : ''; };
		$ps  = self::periods( $f );
		$two = count( $ps ) > 1;
		$fam = (string) $f['family'];
		$out = array();
		$vs  = function ( $a, $b ) { return '**' . self::n( $a ) . '** vs **' . self::n( $b ) . '**'; };
		if ( 'estimates' === $fam ) {
			$a     = ZANA_Ledger_Figures::estimates( $f, $ps[0] );
			$out[] = self::head( $f, 'estimates', $ps );
			$out[] = '';
			if ( $two ) {
				$b     = ZANA_Ledger_Figures::estimates( $f, $ps[1] );
				$out[] = $vs( $a['n'], $b['n'] ) . ' estimates' . $pc( self::change( $a['n'], $b['n'] ) );
				$out[] = '- Accepted: ' . self::n( $a['accepted'] ) . ' vs ' . self::n( $b['accepted'] );
				$out[] = '- Turned into invoices: ' . self::n( $a['invoiced'] ) . ' vs ' . self::n( $b['invoiced'] ) . $pc( self::pct( $a['invoiced'], $a['n'] ) . ' vs ' . self::pct( $b['invoiced'], $b['n'] ) );
			} else {
				$out[] = '**' . self::plural( $a['n'], 'estimate', 'estimates' ) . '**: ' . self::n( $a['accepted'] ) . ' accepted, ' . self::n( $a['invoiced'] ) . ' turned into invoices' . $pc( self::pct( $a['invoiced'], $a['n'] ) ) . ', '
					. self::n( $a['declined'] ) . ' declined, ' . self::n( $a['open'] ) . ' still open.';
				if ( $a['drafts'] && ! $quick ) {
					$out[] = '- ' . self::plural( $a['drafts'], 'draft', 'drafts' ) . ' not counted.';
				}
			}
			$groups = $a['groups'];
			$other  = $two ? $b['groups'] : array();
			$noun   = 'Estimates';
		} elseif ( 'owed' === $fam ) {
			$due   = ! empty( $f['due_ask'] ) && null !== $f['period'];
			$a     = ZANA_Ledger_Figures::owed( $f, $f['period'], $due );
			$out[] = '**' . self::subject( $f, $due ? 'invoices due' : 'unpaid invoices' ) . ' · ' . ( null === $f['period'] ? 'any year' : ( $due ? '' : 'issued ' ) . self::when( $f['period'] ) ) . '**';
			$out[] = '';
			$out[] = '**' . self::plural( $a['n'], 'invoice', 'invoices' ) . ' still unpaid**, ' . self::n( $a['over_n'] ) . ' of them past due.';
			$groups = $a['groups'];
			$other  = array();
			$noun   = 'Invoices';
		} elseif ( 'paid' === $fam ) {
			$a     = ZANA_Ledger_Figures::paid( $f, $ps[0] );
			$out[] = self::head( $f, 'invoices paid in full', $ps );
			$out[] = '';
			$days  = function ( array $x ) { return null === $x['avg'] ? 'none' : self::plural( (int) round( $x['avg'] ), 'day', 'days' ); };
			if ( $two ) {
				$b     = ZANA_Ledger_Figures::paid( $f, $ps[1] );
				$out[] = $vs( $a['n'], $b['n'] ) . ' invoices paid in full' . $pc( self::change( $a['n'], $b['n'] ) );
				$out[] = '- On average, paid after ' . $days( $a ) . ' vs ' . $days( $b ) . '.';
			} else {
				$out[] = '**' . self::plural( $a['n'], 'invoice', 'invoices' ) . ' paid in full**' . ( null === $a['avg'] ? '.' : ', on average after ' . $days( $a ) . '.' );
			}
			$groups = $a['groups'];
			$other  = $two ? $b['groups'] : array();
			$noun   = 'Invoices';
		} elseif ( 'customers' === $fam ) {
			$c     = ZANA_Ledger_Figures::customers( $f, $ps[0] );
			$out[] = self::head( $f, 'customers', $ps );
			$out[] = '';
			$out[] = '**' . self::plural( $c['customers'], 'customer', 'customers' ) . '**' . ( null === $ps[0] ? '' : ': ' . self::n( $c['new'] ) . ' new, ' . self::n( $c['returning'] ) . ' returning' ) . '; ' . self::n( $c['repeat'] ) . ' with two or more jobs.';
			$groups = array();
			$other  = array();
			$noun   = 'Jobs';
		} else {
			$a     = ZANA_Ledger_Figures::sales( $f, $ps[0] );
			$out[] = self::head( $f, 'jobs', $ps );
			$out[] = '';
			if ( $two ) {
				$b     = ZANA_Ledger_Figures::sales( $f, $ps[1] );
				$out[] = $vs( $a['jobs'], $b['jobs'] ) . ' jobs' . $pc( self::change( $a['jobs'], $b['jobs'] ) );
			} else {
				$out[] = '**' . self::plural( $a['jobs'], 'job', 'jobs' ) . '**' . ( $a['jobs'] ? ' for ' . self::plural( $a['customers'], 'customer', 'customers' ) : '' ) . '.';
			}
			$groups = $a['groups'];
			$other  = $two ? $b['groups'] : array();
			$noun   = 'Jobs';
		}
		// "how many of my estimates were accepted by month": those, beside how many there were
		$part = 'estimates' === $fam ? (string) current( array_intersect( array( 'accepted', 'open' ), (array) $f['ask'] ) ) : '';
		$n    = function ( $g ) use ( $part ) { return (float) ( '' !== $part ? $g[ $part ] : $g['jobs'] ); };
		if ( $two && 'month' === $f['group'] ) {
			$out = array_merge( $out, self::month_compare( $groups, $other, $ps, function ( $g ) use ( $n ) { return self::n( $n( $g ) ); } ) );
		} elseif ( ! $two ) {
			// ordered and cut by how many, so that a table says nothing about which was worth the most
			$out = array_merge( $out, self::table( $f, array_map( function ( $g ) use ( $n ) { return array_merge( $g, array( 'value' => $n( $g ) ) ); }, $groups ), array(
				$noun => function ( $g ) { return self::n( $g['jobs'] ); },
			) + ( '' !== $part ? array( ( 'accepted' === $part ? 'Accepted' : 'Still open' ) => function ( $g ) use ( $n ) { return self::n( $n( $g ) ); } ) : array() ), $quick ? 8 : self::TABLE_ROWS ) );
		}
		if ( ! $quick ) {
			$out[] = '';
			$out[] = self::footer( $f );
		}
		if ( self::about_money( $f ) ) {
			$out[] = '';
			$out[] = self::no_money();
		}
		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $out ) ) );
	}

	/** Was the question about money (a sum, an average, a share), and not about how many? */
	private static function about_money( array $f ): bool {
		$ask = (array) $f['ask'];
		if ( array_intersect( array( 'amount', 'average', 'per_customer', 'share', 'value' ), $ask ) ) {
			return true;
		}
		return ! $ask && in_array( $f['family'], array( 'sales', 'owed', 'paid' ), true ) && empty( $f['jobs_ask'] );
	}

	private static function head( array $f, string $noun, array $ps ): string {
		return '**' . self::subject( $f, $noun ) . ' · ' . self::when_of( $f, $ps[0] ) . ( count( $ps ) > 1 ? ' vs ' . self::when( $ps[1] ) : '' ) . '**';
	}

	/* ─────────────────────────── the two lists ─────────────────────────── */

	/**
	 * "which of my estimates are still open", "which of my estimates should I follow up on today": 'estimates';
	 * "my unpaid invoices", "which of my customers are overdue": 'invoices' or 'overdue'. '' for a question with a word this
	 * does not know (a name, a date, a product).
	 */
	public static function list_asked( string $question ): string {
		$m = self::norm( $question );
		if ( '' === $m || strlen( $m ) > 160 || preg_match( '/\d/', $m ) || ! preg_match( '/\b(?:my|mine)\b/', $m ) || preg_match( '/\b(?:how many|how much|number of|count|average|total)\b/', $m ) ) {
			return '';
		}
		$est = (bool) preg_match( '/\b(?:estimates?|quotes?|bids?|proposals?)\b/', $m );
		$inv = (bool) preg_match( '/\b(?:invoices?|customers?|clients?|bills?|jobs?)\b/', $m );
		if ( $est && preg_match( '/\b(?:open|pending|unsold|unanswered|outstanding|waiting|follow(?:ing)?[- ]?up|follow|chase)\b/', $m ) ) {
			$kind = 'estimates';
		} elseif ( ! $est && $inv && preg_match( '/\b(?:overdue|past[- ]due|late)\b/', $m ) ) {
			$kind = 'overdue';
		} elseif ( ! $est && $inv && preg_match( '/\b(?:unpaid|outstanding|owes?|owing|owed|not paid|haven\'t paid|have not paid|still to pay)\b/', $m ) ) {
			$kind = 'invoices';
		} else {
			return '';
		}
		$rest = (string) preg_replace( '/\b(?:please|can|could|you|give|get|which|what|who|list|show|me|all|the|of|my|mine|are|is|still|now|right|currently|today|this|week|do|does|should|i|need|to|a|on|with|for|up|follow(?:ing)?(?:[- ]?up)?|chase|first|oldest|old|open|pending|unsold|unanswered|waiting|out|an|answer|reply|estimates?|quotes?|bids?|proposals?|invoices?|customers?|clients?|bills?|jobs?|overdue|past[- ]due|late|unpaid|outstanding|owes?|owing|owed|us|money|not|haven\'t|have|paid|pay|yet|from|that|there|any|and|next)\b/', ' ', $m );
		return '' === trim( (string) preg_replace( '/[\s,.\'-]+/', '', $rest ) ) ? $kind : '';
	}

	/** That list for this person, or null when it is not one, or they may not list their own customers. */
	public static function lists( string $question, int $uid ): ?string {
		$kind = self::list_asked( $question );
		if ( '' === $kind ) {
			return null;
		}
		$ctx = ZANA_Ledger_Access::context( $uid );
		if ( ! ZANA_Ledger_Access::may( $ctx, 'mine' ) || $ctx['privacy_view'] ) {
			return null;
		}
		if ( ! $ctx['codes'] ) {
			return self::serves( $ctx ) ? self::no_code() : null;
		}
		if ( ! ZANA_Ledger_Access::may( $ctx, 'list_own' ) || ! self::ready() || ( 'estimates' !== $kind && self::relabelling() ) ) {
			return null;   // due dates may be missing until the labels are worked out again
		}
		list( $lines, $n, $older ) = 'estimates' === $kind ? self::open_estimates( $ctx['codes'] ) : self::unpaid( $ctx['codes'], 'overdue' === $kind );
		$what = array( 'estimates' => 'estimates still open', 'invoices' => 'unpaid invoices', 'overdue' => 'invoices past due' );
		$out  = array( '**' . ucfirst( 'your ' . $what[ $kind ] ) . '**' . ( 'estimates' === $kind ? ' · the last ' . self::OPEN_DAYS . ' days, oldest first' : '' ), '' );
		if ( ! $n ) {
			$out[] = 'estimates' === $kind ? __( 'None: every estimate of yours was answered or turned into an invoice.', 'zorderz' ) : __( 'None.', 'zorderz' );
		} else {
			$out[] = 'estimates' === $kind ? '| Estimate | Customer | Made | Days ago |' : '| Invoice | Customer | Due | Days late |';
			$out[] = '|---|---|---|---:|';
			foreach ( array_slice( $lines, 0, self::LINES ) as $l ) {
				$out[] = '| ' . implode( ' | ', $l ) . ' |';
			}
			if ( $n > self::LINES ) {
				$out[] = '';
				$out[] = '- And ' . self::n( $n - self::LINES ) . ' more.';
			}
		}
		if ( $older ) {
			$out[] = '';
			$out[] = '- ' . self::plural( $older, 'older estimate is', 'older estimates are' ) . ' also still open.';
		}
		$s     = self::synced_text();
		$out[] = '';
		$out[] = '_' . self::MARK . ( '' !== $s ? ' (' . $s . ')' : '' ) . '._';
		return trim( implode( "\n", $out ) );
	}

	private static function day_cell( string $ymd ): string {
		return '' === $ymd ? '-' : gmdate( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j' ) : 'M j', strtotime( $ymd . ' 12:00:00 UTC' ) );
	}

	private static function number_cell( string $n ): string {
		return ZDZ_Doc_Number::ok( $n ) ? '#' . $n : '-';
	}

	private static function days_since( string $ymd ): int {
		return (int) round( ( strtotime( ZANA_Ledger_Periods::today() . ' 12:00:00 UTC' ) - strtotime( $ymd . ' 12:00:00 UTC' ) ) / 86400 );
	}

	/** Their estimates nobody answered yet, oldest first: [ rows, how many, how many older ones ]. */
	private static function open_estimates( array $codes ): array {
		$from  = gmdate( 'Y-m-d', strtotime( ZANA_Ledger_Periods::today() . ' 12:00:00 UTC' ) - self::OPEN_DAYS * 86400 );
		$rows  = array();
		$older = 0;
		foreach ( ZANA_Ledger_Figures::rows( 'estimates', null ) as $r ) {
			$label = strtolower( (string) ( $r['status_label'] ?? '' ) );
			$d     = substr( (string) ( $r['d'] ?? '' ), 0, 10 );
			if ( '' === $d || ! empty( $r['accepted'] ) || ! empty( $r['invoiced'] ) || 'draft' === $label || false !== strpos( $label, 'declin' ) || ! ZANA_Ledger_Access::rep_matches( (string) ( $r['rep_code'] ?? '' ), $codes ) ) {
				continue;
			}
			if ( $d < $from ) {
				$older++;
				continue;
			}
			$c      = self::cell( $r['customer_name'] ?? '' );
			$rows[] = array( $d, array( self::number_cell( (string) ( $r['estimate_number'] ?? '' ) ), '' !== $c ? $c : '-', self::day_cell( $d ), self::n( self::days_since( $d ) ) ) );
		}
		usort( $rows, function ( $a, $b ) { return strcmp( $a[0], $b[0] ); } );
		return array( array_column( $rows, 1 ), count( $rows ), $older );
	}

	/** Their unpaid invoices (or only those past due), the latest-paying first: [ rows, how many, 0 ]. */
	private static function unpaid( array $codes, bool $overdue ): array {
		$rows = array();
		foreach ( ZANA_Ledger_Figures::rows( 'invoices', null ) as $r ) {
			if ( (float) ( $r['outstanding'] ?? 0 ) <= 0.004 || 2 === (int) ( $r['vis_state'] ?? 0 ) || ! ZANA_Ledger_Access::rep_matches( (string) ( $r['rep_code'] ?? '' ), $codes ) ) {
				continue;
			}
			$due  = substr( (string) ( $r['due_date'] ?? '' ), 0, 10 );
			$due  = '' !== $due ? $due : substr( (string) ( $r['d'] ?? '' ), 0, 10 );
			$late = '' !== $due ? self::days_since( $due ) : 0;
			if ( $overdue && $late <= 0 ) {
				continue;
			}
			$c      = self::cell( $r['customer_name'] ?? '' );
			$rows[] = array( $late, array( self::number_cell( (string) ( $r['invoice_number'] ?? '' ) ), '' !== $c ? $c : '-', self::day_cell( $due ), $late > 0 ? self::n( $late ) : 'not yet due' ) );
		}
		usort( $rows, function ( $a, $b ) { return $b[0] <=> $a[0]; } );
		return array( array_column( $rows, 1 ), count( $rows ), 0 );
	}

	/* ─────────────────────────── the same counts, for the model ─────────────────────────── */

	/** The chat's data seam: the person's own counts, when the question is about their own work and no rule answered it. */
	public static function data_context( $data, $message = '', $user_id = 0, $context = array() ) {
		$data    = is_array( $data ) ? $data : array();
		$context = is_array( $context ) ? $context : array();
		if ( ! empty( $context['signals']['web'] ) || ! ZANA_Copy_First::enabled() ) {
			return $data;
		}
		try {
			$ctx = ZANA_Ledger_Access::context( (int) $user_id );
			if ( ! self::serves( $ctx ) || ! $ctx['codes'] || ! self::asks_own( self::norm( (string) $message ) ) || ! self::ready() ) {
				return $data;
			}
			$kinds = ZANA_Copy_First::kinds( (string) $message );
			if ( ! $kinds ) {
				return $data;
			}
			$ranges = array_column( ZANA_Copy_First::ranges( (string) $message, (array) ( $context['history'] ?? array() ) ), 'p' );
			if ( ! $ranges && ( null === self::periods_named( (string) $message ) || self::says_when( (string) $message ) ) ) {
				$data['text'] = trim( (string) ( $data['text'] ?? '' ) . "\n\n" . ZANA_Copy_First::DATES_UNREAD );
				return $data;
			}
			$text = self::block( $kinds, $ranges, $ctx );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics: a salesperson\'s own figures failed (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only.
			return $data;
		}
		$data['text']    = trim( (string) ( $data['text'] ?? '' ) . "\n\n" . $text );
		$data['records'] = true;   // an amount that is not in it is not on file (ZANA_Answer_Check)
		return $data;
	}

	/** Their counts for each range (this month and this year when none is named), and their open estimates when those are asked about. */
	private static function block( array $kinds, array $ranges, array $ctx ): string {
		$today = ZANA_Ledger_Periods::today();
		$seen  = array();
		foreach ( $ranges as $p ) {
			$seen[ $p[0] . '|' . $p[1] ] = $p;
		}
		$ranges = $seen ? array_values( $seen ) : array(
			array( substr( $today, 0, 8 ) . '01', $today, 'this month so far' ),
			array( substr( $today, 0, 4 ) . '-01-01', $today, 'this year so far' ),
		);
		$names = ZANA_Ledger_Access::may( $ctx, 'list_own' );
		$out   = array(
			'=== THE ASKER\'S OWN WORK (documents under their salesperson code only) ===',
			'Counts only: this person\'s account shows no amounts. When they ask for one, say that their account shows counts and not amounts; never estimate one. Say nothing about other salespeople\'s figures or the company\'s: they are not in this data.',
		);
		foreach ( array_slice( $ranges, 0, 4 ) as $p ) {
			$out[] = '';
			$out[] = $p[0] . ' to ' . $p[1] . ( '' !== (string) ( $p[2] ?? '' ) ? ' (' . $p[2] . ')' : '' ) . ':';
			$f     = ZANA_Ledger_Figures::filters( array( 'reps' => $ctx['codes'] ) );
			if ( in_array( 'invoices', $kinds, true ) ) {
				$s     = ZANA_Ledger_Figures::sales( $f, $p );
				$c     = ZANA_Ledger_Figures::customers( $f, $p );
				$out[] = '- Jobs sold (invoices): ' . (int) $s['jobs'] . ', for ' . (int) $s['customers'] . ' customers (' . (int) $c['new'] . ' new, ' . (int) $c['returning'] . ' returning).';
				foreach ( array( 'month' => 'by month', 'city' => 'by town', 'category' => 'by product line' ) + ( $names ? array( 'customer' => 'by customer' ) : array() ) as $g => $said ) {
					$out[] = self::groups_line( $said, ZANA_Ledger_Figures::sales( array_merge( $f, array( 'group' => $g ) ), $p )['groups'], 'customer' === $g );
				}
			}
			if ( in_array( 'estimates', $kinds, true ) ) {
				$e     = ZANA_Ledger_Figures::estimates( $f, $p );
				$out[] = '- Estimates: ' . (int) $e['n'] . ' (' . (int) $e['accepted'] . ' accepted, ' . (int) $e['invoiced'] . ' turned into invoices, ' . (int) $e['declined'] . ' declined, ' . (int) $e['open'] . ' still open); drafts, not counted: ' . (int) $e['drafts'] . '.';
				$out[] = self::groups_line( 'by month', ZANA_Ledger_Figures::estimates( array_merge( $f, array( 'group' => 'month' ) ), $p )['groups'], false );
			}
		}
		if ( $names && in_array( 'estimates', $kinds, true ) ) {
			list( $lines, $n, $older ) = self::open_estimates( $ctx['codes'] );
			$out[] = '';
			$out[] = 'Their estimates still open, made in the last ' . self::OPEN_DAYS . ' days, oldest first (' . $n . '; ' . $older . ' older ones not listed): number | customer | made | days ago';
			foreach ( array_slice( $lines, 0, self::LINES ) as $l ) {
				$out[] = '- ' . implode( ' | ', $l );
			}
		}
		$out[] = '=== END OF THE ASKER\'S OWN WORK ===';
		return implode( "\n", array_filter( $out, function ( $l ) { return null !== $l; } ) );
	}

	/** "- by town: Springfield 4, Northtown 2", the most first; null when there is nothing to say. */
	private static function groups_line( string $said, array $groups, bool $customer ): ?string {
		if ( ! $groups ) {
			return null;
		}
		if ( 'by month' === $said ) {
			ksort( $groups );
		} else {
			uasort( $groups, function ( $a, $b ) { return $b['jobs'] <=> $a['jobs']; } );
		}
		$bits = array();
		foreach ( array_slice( $groups, 0, 'by month' === $said ? 24 : 12, true ) as $k => $g ) {
			$k      = $customer ? substr( (string) $k, strpos( (string) $k, '|' ) + 1 ) : (string) $k;
			$bits[] = self::cell( $k ) . ' ' . (int) $g['jobs'];
		}
		return '- ' . $said . ': ' . implode( ', ', $bits );
	}
}
