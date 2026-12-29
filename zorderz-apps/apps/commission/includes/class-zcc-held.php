<?php
/**
 * ZCC_Held: a sale with something in question is not paid by itself. It waits until a person has looked at it.
 *
 * WHAT IS IN QUESTION
 *   whose   a month is locked with the sale for somebody else, or for other shares, than the invoice names now; an
 *           administrator gave the sale to somebody else by hand; the code on the invoice is that of two people, or was
 *           somebody else's when it was made (ZCC_Shared_Code); it names this
 *           person beside a code that belongs to nobody with a pay plan; or a record of who sold it names somebody whom the
 *           invoice does not. Such a sale always waits, and so does a credit.
 *   amount  the calculation could not tell what a line sold, how many, or what it cost, or the shares of a shared sale do
 *           not add up. Such a sale waits unless the business chose to have it paid as it was worked out (Pay rules; the
 *           business's compensation file: payability.in_question).
 * A question about a cost is one only where costs count: not for a plan that earns on what was billed or by the job (unless
 * they share a sale with somebody who earns on what is left), and not on a site that keeps no costs. What is only worth
 * knowing (a locked month, a usual size) stays a remark and holds nothing. A sale that comes to nothing waits only when that
 * may be the mistake: a sale read as a fee or a tip, a refund, shares that come to nothing, a cost above the price. Locked at
 * nothing, it could never be paid.
 *
 * WHAT WAITING MEANS. The sale is in no figure, in no tier, and in no row of the ledger, so a month cannot be locked with
 * it. The statement lists it, and what is said there goes by who reads it (rows()): an administrator reads each question
 * with its line, a salesperson that their sale is being looked at.
 *
 * HOW IT ENDS. The question goes away by itself when the invoice, the catalog, or a cost is put right. Or an administrator
 * decides: it is paid as it was worked out, or this person is paid nothing on it. A decision belongs to the very questions
 * it was made on (asked()): when the invoice asks something else later, the sale waits again. "Nothing" stands until it is
 * taken back: when its question goes away, the sale waits and says so, and is not paid by itself (stands()). A decision can
 * be taken back until the sale is locked. A sale released after its month was locked is not locked yet in that month, and is
 * locked with another press, like any that was paid late; until then it stays on the Review tab.
 *
 * One option (`zcc_held_decisions`, not autoloaded): "role:person:invoice[:item]" => { say, asked, by, at, number, row: what
 * the Review list had of it, to put it back there }. No customer, line, or amount is kept.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Held {

	const OPTION = 'zcc_held_decisions';

	/** So many decisions are kept. One to pay that falls out makes its sale wait again, unless it is locked. */
	const MAX = 3000;

	/** The questions about whose sale it is. */
	const WHOSE = [ 'locked_for_other', 'locked_otherwise', 'given_to_other', 'code_of_two', 'unknown_beside', 'records_differ' ];

	/** The questions about a cost: none where no cost is taken off. */
	const COSTS = [ 'priced_place', 'price_of_several', 'unclear_number', 'goods', 'not_in_catalog', 'no_match', 'taken_back', 'free_item', 'price_book', 'no_size', 'no_cost', 'cost_above_price' ];

	/** The questions about the amount that count whatever the plan earns on. */
	const AMOUNT = [ 'read_as_money', 'refunded', 'shares' ];

	/** The questions that count when a sale comes to nothing: that may be the very mistake. */
	const AT_NOTHING = [ 'read_as_money', 'refunded', 'shares', 'cost_above_price' ];

	/** The question that is left when "nothing is paid" was decided on something else. */
	const REFUSED = 'refused_before';

	/** @var array|null */
	private static $all = null;

	public static function flush(): void {
		self::$all = null;
	}

	/** Does a sale whose amount is in question wait here? */
	public static function waits(): bool {
		return ! class_exists( 'ZDZ_Compensation' ) || 'pay' !== ( ZDZ_Compensation::payability()['in_question'] ?? 'wait' );
	}

	/* ================================================================== what is in question */

	/**
	 * The questions of one worked-out invoice, taken out of its flags.
	 *
	 * @param array   $result ZCC_Calc_Engine's result for the invoice; a flag that is a question has its word in `ask`.
	 * @param array   $plan   The plan it was worked out by.
	 * @param array[] $whose  Flags about whose sale it is, in the same form.
	 * @return array[] the flags that hold it; none when it is not to wait
	 */
	public static function questions( array $result, array $plan, array $whose = [] ): array {
		$moves   = self::moves( $result, $plan );
		$whose   = $moves ? $whose : [];
		$flags   = self::waits() ? array_filter( (array) ( $result['flags'] ?? [] ), static function ( $f ) { return ! empty( $f['ask'] ); } ) : [];
		$percent = ! empty( $plan['configured'] ) && in_array( (string) ( $plan['structure'] ?? '' ), [ 'flat_rate', 'formula', 'tiered' ], true );
		if ( ! $flags || (float) ( $result['gross_billed'] ?? 0 ) < -0.005 || ( ! $moves && ! $percent ) ) {   // a credit comes off, whatever it is for
			return $whose;
		}
		$ask = self::AMOUNT;
		if ( ( $percent && 'billed' !== ( $plan['base'] ?? 'net' ) ) || ( ! empty( $result['is_shared'] ) && ! empty( $result['split']['by_net'] ) ) ) {
			$ask = array_merge( $ask, [ 'price_book' ], ZCC_Cost_Book::in_use() ? self::COSTS : [] );
		}
		$ask = $moves ? $ask : array_intersect( $ask, self::AT_NOTHING );
		return array_merge( $whose, array_values( array_filter( $flags, static function ( $f ) use ( $ask ) { return in_array( $f['ask'], $ask, true ); } ) ) );
	}

	/** Does a sale change what the person earns? One in a first tier that pays nothing does: it lifts the others. */
	public static function moves( array $result, array $plan ): bool {
		return abs( (float) ( $result['commission_amount'] ?? 0 ) ) > 0.004
			|| ( 'tiered' === ( $plan['structure'] ?? '' ) && ! empty( $plan['configured'] ) && abs( (float) ( $result['net_attributed'] ?? 0 ) ) > 0.004 );
	}

	/**
	 * Is a sale locked for somebody who is not to have it by what the invoice says now, or for other shares?
	 *
	 * @param array $locked One invoice of ZCC_Ledger::locked_shares().
	 * @param int[] $people Whose sale it is now.
	 * @return array{ask:string,who:string,others:int[]}|null
	 */
	public static function locked_question( array $locked, int $party_id, array $people ): ?array {
		$people = array_values( array_unique( array_map( 'intval', $people ) ) );
		sort( $people );
		$who = [];
		foreach ( $locked as $uid => $l ) {
			$with = $l['with'];
			if ( (int) $uid !== $party_id && ( ! in_array( (int) $uid, $people, true ) || ( $with && $with !== $people ) ) ) {
				$who[ (int) $uid ] = $uid . ( $with ? ':' . implode( '+', $with ) : '' );
			}
		}
		return $who ? [ 'ask' => 'locked_for_other', 'who' => implode( ',', $who ), 'others' => array_keys( $who ) ] : null;
	}

	/**
	 * What a decision is made on: the questions, each with its line, the price of it, and where it is about how many there are,
	 * their number. The same whatever language it is read in.
	 */
	public static function asked( array $questions ): string {
		$rows = array_map( static function ( $q ) {
			if ( self::REFUSED === $q['ask'] ) {
				return $q['ask'];
			}
			if ( in_array( $q['ask'], self::WHOSE, true ) ) {
				return $q['ask'] . '|' . ( $q['who'] ?? '' );
			}
			$line = 'shares' === $q['ask'] ? '' : trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $q['description'] ?? '' ) ) );   // no line, but words of this app
			return implode( '|', [ $q['ask'], $line, sprintf( '%.2f', (float) ( $q['amount'] ?? 0 ) ), (string) ( $q['n'] ?? '' ), (string) ( $q['look'] ?? '' ) ] );
		}, $questions );
		sort( $rows, SORT_STRING );
		return substr( hash( 'sha256', implode( "\n", $rows ) ), 0, 32 );
	}

	/** The words of the questions, each once. @return string[] */
	public static function kinds( array $questions ): array {
		return array_values( array_unique( array_map( 'strval', array_column( $questions, 'ask' ) ) ) );
	}

	/* ================================================================== what was decided */

	public static function key( int $party_id, int $invoice_id, string $item_id = '' ): string {
		return ( '' !== $item_id ? 'install:' : 'sale:' ) . $party_id . ':' . $invoice_id . ( '' !== $item_id ? ':' . sanitize_key( $item_id ) : '' );
	}

	public static function all(): array {
		if ( null === self::$all ) {
			$v         = function_exists( 'get_option' ) ? get_option( self::OPTION, [] ) : [];
			self::$all = is_array( $v ) ? $v : [];
		}
		return self::$all;
	}

	/** What was decided for a key, whatever it was asked: { say: 'pay' | 'not', asked, by, at, number }, or null. */
	private static function decided( string $key ): ?array {
		$d = self::all()[ $key ] ?? null;
		return is_array( $d ) && in_array( $d['say'] ?? '', [ 'pay', 'not' ], true ) ? $d : null;
	}

	/** Did somebody decide that nothing is paid here, whatever was in question then? */
	public static function refused( string $key ): bool {
		return 'not' === ( self::decided( $key )['say'] ?? '' );
	}

	/**
	 * Where a sale stands: what is in question on it now, with what was decided before.
	 *
	 * A decision counts for the questions it was made on. "Nothing is paid" stands beyond them: when they are others now, or
	 * gone, that is a question of its own, and the sale waits instead of being paid by itself.
	 *
	 * @param array[] $questions questions(), none when nothing is in question.
	 * @return array{questions:array[],asked:string,said:?array} no questions: it is paid; `said` null: it waits
	 */
	public static function stands( string $key, array $questions, string $number = '' ): array {
		$d     = self::decided( $key );
		$asked = $questions ? self::asked( $questions ) : '';
		if ( ! $d ) {
			return [ 'questions' => $questions, 'asked' => $asked, 'said' => null ];
		}
		$not  = 'not' === $d['say'];
		$more = array_merge( $questions, [ [
			'ask'         => self::REFUSED,
			'invoice'     => $number,
			'description' => __( 'Refused before', 'zorderz' ),
			'amount'      => 0,
			/* translators: %s: a person and a date */
			'reason'      => sprintf( __( 'It was decided that this person is paid nothing on it: %s. What was in question then has changed since, or was put right. It is not paid until somebody decides again.', 'zorderz' ), self::by_whom( $d ) ),
			'severity'    => 'warning',
		] ] );
		$then = self::asked( $more );
		if ( in_array( (string) ( $d['asked'] ?? '' ), array_filter( [ $asked, $then ], 'strlen' ), true ) ) {
			return [ 'questions' => ! $questions && $not ? $more : $questions, 'asked' => $questions ? $asked : $then, 'said' => $d ];
		}
		return $not ? [ 'questions' => $more, 'asked' => $then, 'said' => null ] : [ 'questions' => $questions, 'asked' => $asked, 'said' => null ];
	}

	/**
	 * An administrator decides, or takes a decision back ('back').
	 *
	 * @param string $asked asked() of the questions they read.
	 * @param array  $row   What the Review list has of it; `gift`: it was decided by giving the sale away (give()).
	 */
	public static function decide( string $key, string $say, string $asked, int $by, string $number = '', array $row = [] ): bool {
		if ( ! preg_match( '/^(?:sale|install):[1-9]\d*:[1-9]\d*(?::[a-z0-9_-]+)?$/D', $key ) || ! in_array( $say, [ 'pay', 'not', 'back' ], true ) || $by <= 0
			|| ( 'back' !== $say && ! preg_match( '/^[0-9a-f]{32}$/D', $asked ) ) ) {
			return false;
		}
		self::flush();   // what somebody else decided meanwhile stays
		$all = self::all();
		if ( 'back' === $say ) {
			if ( ! isset( $all[ $key ] ) ) {
				return false;
			}
			unset( $all[ $key ] );
		} else {
			unset( $all[ $key ] );   // the newest stands last
			$all[ $key ] = [ 'say' => $say, 'asked' => $asked, 'by' => $by, 'at' => time(), 'number' => substr( $number, 0, 40 ) ] + ( $row ? [ 'row' => array_intersect_key( $row, array_flip( [ 'reason', 'asks', 'month', 'codes', 'units', 'shared', 'gift' ] ) ) ] : [] );
			foreach ( count( $all ) > self::MAX ? array_keys( $all ) : [] as $k ) {   // the oldest ones to pay go first: without one, a sale waits; without a refusal it could be paid
				if ( count( $all ) > self::MAX && 'pay' === ( $all[ $k ]['say'] ?? '' ) && $k !== $key ) {
					unset( $all[ $k ] );
				}
			}
			$all = array_slice( $all, -self::MAX, null, true );
		}
		update_option( self::OPTION, $all, false );
		self::$all = $all;
		if ( class_exists( 'ZCC_Audit' ) ) {
			ZCC_Audit::log( 'held_decided', [ 'what' => $key, 'say' => $say, 'by' => $by ] );
		}
		return true;
	}

	/* ================================================================== whose sale it is, said by hand */

	/**
	 * An administrator says whose sale an invoice is. That is a decision too: one from before, that nothing is paid to them on
	 * it, is over, and if they read that a month is locked with it for somebody else, that is not asked again.
	 *
	 * @param array  $item A row of the Review list, or what is known of the invoice: { invoice_id, invoice_number, codes, month }.
	 * @param string $who  A salesperson code, or "#" and a user id (ZCC_Rep_Overrides::assign()).
	 * @return array{ok:bool,message:string,error?:string}
	 */
	public static function give( array $item, string $who, int $by ): array {
		$id     = (int) ( $item['invoice_id'] ?? 0 );
		$number = (string) ( $item['invoice_number'] ?? '' );
		$asks   = (array) ( $item['asks'] ?? [] );
		$no     = static function ( string $why ): array { return [ 'ok' => false, 'message' => $why, 'error' => $why ]; };
		if ( ! empty( $item['shared'] ) ) {
			return $no( __( 'The invoice names several people, and this would take their shares away. Write the code of everybody who shared the sale on the invoice.', 'zorderz' ) );
		}
		$was  = ZCC_Attribution::given( $id )['user_id'];
		$done = ZCC_Rep_Overrides::assign( $id, $who, $by, $number, (array) ( $item['codes'] ?? [] ) );
		if ( ! $done['ok'] ) {
			return $no( (string) $done['error'] );
		}
		$uid = (int) $done['user_id'];
		if ( $was !== $uid ) {
			self::undo_gift( $was, $id, $by );
		}
		$key = self::key( $uid, $id );
		if ( self::refused( $key ) ) {
			self::decide( $key, 'back', '', $by );
		}
		$knew = 'locked_for_another' === ( $item['reason'] ?? '' ) || in_array( 'locked_for_other', $asks, true );
		$q    = $knew ? self::locked_question( ZCC_Ledger::locked_shares( [ $id ] )[ $id ] ?? [], $uid, [ $uid ] ) : null;
		if ( $q ) {
			self::decide( $key, 'pay', self::asked( [ $q ] ), $by, $number, [ 'gift' => true ] );
		}
		/* translators: 1: an invoice number, 2: a person */
		$text = sprintf( __( 'Invoice %1$s counts as a sale of %2$s from now on.', 'zorderz' ), $number, (string) ( ZDZ_Compensation::get_plan( $uid )['display_name'] ?? '' ) );
		$left = array_values( array_diff( $asks, self::WHOSE, [ self::REFUSED ] ) );
		ZCC_Review::given( $id );
		if ( $left ) {   // it is asked again on their statement, with a line and an amount
			ZCC_Review::note( [ [ 'role' => 'held', 'reason' => 'in_question', 'people' => [ $uid ], 'asks' => $left, 'asked' => '' ] + $item ] );
			return [ 'ok' => true, 'message' => $text . ' ' . __( 'Something else on it is in question, so it waits: open their month in Commission.', 'zorderz' ) ];
		}
		return [ 'ok' => true, 'message' => trim( $text . ' ' . self::to_lock( $uid, $item ) ) ];
	}

	/** What was decided by giving a sale to somebody goes with the gift. */
	private static function undo_gift( int $uid, int $invoice_id, int $by ): void {
		$key = self::key( $uid, $invoice_id );
		if ( $uid > 0 && ! empty( self::all()[ $key ]['row']['gift'] ) ) {
			self::decide( $key, 'back', '', $by );
		}
	}

	/** Whose sale it is goes by the invoice and its records again. @return array{ok:bool,message:string,error?:string} */
	public static function take_gift_back( int $invoice_id, int $by ): array {
		$g   = ZCC_Attribution::given( $invoice_id );
		$uid = $g['user_id'];
		$no  = static function ( string $why ): array { return [ 'ok' => false, 'message' => $why, 'error' => $why ]; };
		if ( $uid > 0 && self::is_shut( $uid, [ $invoice_id ] ) ) {
			return $no( __( 'That sale is locked for whom it was given to, so it stays as it was paid.', 'zorderz' ) );
		}
		$done = ZCC_Rep_Overrides::remove( $invoice_id );
		if ( ! $done['ok'] ) {
			return $no( (string) $done['error'] );
		}
		self::undo_gift( $uid, $invoice_id, $by );
		ZCC_Review::dismiss( 'held:' . $invoice_id . ':' . $uid );
		return [ 'ok' => true, 'message' => __( 'Taken back. Whose sale it is goes by the invoice and its records again.', 'zorderz' ) ];
	}

	/** Would a sale of this month be forgotten unless somebody locks the month (again)? Where nobody locks months, none is. */
	public static function needs_lock( int $uid, string $month ): bool {
		return ZCC_Month_Lock::has_ended( $month ) && ( null !== ZCC_Ledger::get_month_lock( $uid, $month ) || ZCC_Ledger::ever_locked( $uid ) );
	}

	/**
	 * A sale is settled for a person. When its month is over, and months of theirs are locked at all, nothing but the lock will
	 * bring it up again, so it stays on the Review list until it is locked too.
	 *
	 * @return string The month it is in, and what is to be done there; '' when the month is not known.
	 */
	private static function to_lock( int $uid, array $item ): string {
		$month  = (string) ( $item['month'] ?? '' );
		$name   = ZCC_Month_Lock::month_name( $month );
		$locked = '' !== $month && null !== ZCC_Ledger::get_month_lock( $uid, $month );
		if ( ! self::needs_lock( $uid, $month ) ) {
			/* translators: %s: a month */
			return $name !== $month ? sprintf( __( 'It counts in %s.', 'zorderz' ), $name ) : '';
		}
		ZCC_Review::to_lock( $uid, $item );
		/* translators: %s: a month */
		return sprintf( $locked ? __( '%s was locked without it: open that month in Commission and lock it again.', 'zorderz' ) : __( '%s is over: open that month in Commission and lock it.', 'zorderz' ), $name );
	}

	/**
	 * An administrator settles a row of the Review list, there or on the statement. What they decide on is what the page
	 * showed them: when the row asks something else by now, or is gone (somebody else settled it, or its month was locked),
	 * nothing is done, and they are told.
	 *
	 * @param string $row The key of the row (ZCC_Review::key()).
	 * @return array{ok:bool,message:string}
	 */
	public static function settle( string $row, string $say, string $asked, int $by ): array {
		$item = ZCC_Review::open()[ $row ] ?? [];
		if ( '' === (string) ( $item['asked'] ?? '' ) || (string) $item['asked'] !== $asked ) {
			return [ 'ok' => false, 'message' => __( 'That item has changed since this page was opened, or is gone. Look at it once more.', 'zorderz' ) ];
		}
		$pieces = 'install' === $item['role'];
		$uid    = (int) ( $item['people'][0] ?? 0 );
		$number = (string) $item['invoice_number'];
		if ( ! in_array( $say, [ 'pay', 'not' ], true ) || ! self::decide( self::key( $uid, (int) $item['invoice_id'], $pieces ? (string) $item['item_id'] : '' ), $say, $asked, $by, $number, $item ) ) {
			return [ 'ok' => false, 'message' => __( 'That did not work. Try again.', 'zorderz' ) ];
		}
		ZCC_Review::dismiss( $row );
		/* translators: %s: an invoice number */
		$text = sprintf( 'pay' === $say ? __( 'Invoice %s is paid as it was worked out.', 'zorderz' ) : __( 'Nothing is paid on invoice %s. That can be taken back under Settings, Commission, Review.', 'zorderz' ), $number );
		return [ 'ok' => true, 'message' => trim( $text . ' ' . ( 'pay' === $say && ! $pieces ? self::to_lock( $uid, $item ) : '' ) ) ];
	}

	/** Take a decision back; one on a sale that is locked stays. @return array{ok:bool,message:string} */
	public static function take_back( string $key, int $by ): array {
		list( $role, $uid, $invoice, $item ) = array_pad( explode( ':', $key, 4 ), 4, '' );
		$was = self::decided( $key );
		if ( 'sale' === $role && self::is_shut( (int) $uid, [ (int) $invoice ] ) ) {
			return [ 'ok' => false, 'message' => __( 'That sale is locked, so it stays as it was paid.', 'zorderz' ) ];
		}
		if ( ! self::decide( $key, 'back', '', $by ) ) {
			return [ 'ok' => false, 'message' => __( 'That is no longer on the list.', 'zorderz' ) ];
		}
		$row = [ 'role' => 'sale' === $role ? 'held' : 'install', 'invoice_id' => (int) $invoice, 'invoice_number' => (string) ( $was['number'] ?? '' ), 'people' => [ (int) $uid ], 'item_id' => $item ];
		ZCC_Review::dismiss( ZCC_Review::key( $row ) );
		if ( ! empty( $was['row']['asks'] ) ) {
			ZCC_Review::note( [ $row + [ 'asked' => (string) $was['asked'] ] + $was['row'] ] );
		}
		return [ 'ok' => true, 'message' => __( 'Taken back. It waits for a person again.', 'zorderz' ) ];
	}

	/** Which of these invoices are locked for a person to the last cent. One that is paid in parts can have more to come. @return int[] */
	public static function is_shut( int $party_id, array $invoice_ids ): array {
		$out = [];
		foreach ( ZCC_Ledger::parts_for_invoices( $party_id, $invoice_ids ) as $id => $parts ) {
			foreach ( $parts as $p ) {
				if ( 'finalized' === $p['status'] && $p['share_to'] >= 1 ) {
					$out[] = (int) $id;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** Who decided, and when, in words. */
	public static function by_whom( array $d ): string {
		$u    = function_exists( 'get_userdata' ) ? get_userdata( (int) ( $d['by'] ?? 0 ) ) : null;
		$name = $u && ! empty( $u->display_name ) ? (string) $u->display_name : __( 'An administrator', 'zorderz' );
		$day  = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_text' ) && function_exists( 'wp_date' ) ? (string) wp_date( ZDZ_Business_Profile::date_text( 'M j, Y' ), (int) ( $d['at'] ?? 0 ) ) : gmdate( 'Y-m-d', (int) ( $d['at'] ?? 0 ) );
		/* translators: 1: a person, 2: a date */
		return sprintf( __( '%1$s, %2$s', 'zorderz' ), $name, $day );
	}

	/** The flags of a sale that is paid because somebody decided so: they are settled, and say by whom. */
	public static function settled( array $flags, array $questions, array $d ): array {
		foreach ( $flags as $i => $f ) {
			if ( in_array( $f, $questions, true ) ) {
				/* translators: %s: a person and a date */
				$flags[ $i ] = [ 'severity' => 'info', 'reason' => $f['reason'] . ' ' . sprintf( __( 'Looked at, and paid as it was worked out: %s.', 'zorderz' ), self::by_whom( $d ) ) ] + $f;
			}
		}
		return $flags;
	}

	/** What the statement says of a sale that somebody decided to pay nothing on. */
	public static function left_out( string $number, array $d ): array {
		/* translators: %s: a person and a date */
		return [ 'invoice' => $number, 'description' => __( 'Not paid here', 'zorderz' ), 'amount' => 0, 'reason' => sprintf( __( 'It was looked at, and this person is paid nothing on it: %s. An administrator can take that back under Settings, Commission, Review.', 'zorderz' ), self::by_whom( $d ) ), 'severity' => 'info' ];
	}

	/* ================================================================== in words */

	/** What a question is about, without a line, a cost, or another person: for lists that keep nothing else. */
	public static function kind_text( string $ask ): string {
		$t = [
			'locked_for_other' => __( 'A month is locked with this sale for somebody else, or for other shares than today’s.', 'zorderz' ),
			'locked_otherwise' => __( 'A part of it is locked for this person, when the invoice named other people.', 'zorderz' ),
			'given_to_other'   => __( 'An administrator gave this sale to somebody else by hand, and the invoice names another salesperson now.', 'zorderz' ),
			'code_of_two'      => __( 'The code on the invoice is not only theirs, or was not when the sale was made.', 'zorderz' ),
			'unknown_beside'   => __( 'The invoice names another code beside theirs, and nobody with a pay plan has it.', 'zorderz' ),
			'records_differ'   => __( 'A record of who sold it names somebody whom the invoice does not.', 'zorderz' ),
			self::REFUSED      => __( 'It was decided before that nothing is paid on it, and what was in question has changed since.', 'zorderz' ),
			'refunded'         => __( 'A refund names an item: whether the sale stands is not known.', 'zorderz' ),
			'priced_place'     => __( 'A line that says where the work was carries a price.', 'zorderz' ),
			'price_of_several' => __( 'A line sells several items for one price.', 'zorderz' ),
			'unclear_number'   => __( 'How many a line sells can be read two ways.', 'zorderz' ),
			'goods'            => __( 'What a line sold, or how many, is not sure.', 'zorderz' ),
			'not_in_catalog'   => __( 'A line belongs to an item that is not in the catalog any more.', 'zorderz' ),
			'no_match'         => __( 'A line matches nothing in the catalog, so it has no cost.', 'zorderz' ),
			'taken_back'       => __( 'A line takes money off for an item: whether a piece came back is not known.', 'zorderz' ),
			'free_item'        => __( 'An item was billed at nothing, and it has a cost.', 'zorderz' ),
			'price_book'       => __( 'The price book has no cost for a line, or it is not sure which.', 'zorderz' ),
			'no_size'          => __( 'The cost of a line goes by its size, and it says none.', 'zorderz' ),
			'no_cost'          => __( 'No cost is known for something that was sold.', 'zorderz' ),
			'cost_above_price' => __( 'A line costs more than it was billed for.', 'zorderz' ),
			'read_as_money'    => __( 'A line names an item and was read as a fee, a tip, or a refund.', 'zorderz' ),
			'shares'           => __( 'The shares of the people on it do not add up.', 'zorderz' ),
		];
		return $t[ $ask ] ?? __( 'Needs a person to look.', 'zorderz' );
	}

	/**
	 * The sales that wait, as the person who asks may read them. An administrator: each question with its line, and what the
	 * sale earns if it is paid as it was worked out. Whoever pays without seeing costs: the same amount, and what kind of
	 * question it is. A salesperson: that their sale is being looked at, and by whom, with no figure that may still change.
	 *
	 * @param array[] $held ZCC_Calc_Engine::calculate()'s `held`
	 * @param array   $see  { costs, pay_admin, decide: may this person settle it here }
	 */
	public static function rows( array $held, array $see ): array {
		$costs = ! empty( $see['costs'] );
		$payer = ! empty( $see['pay_admin'] );
		return array_values( array_map( static function ( $h ) use ( $costs, $payer, $see ) {
			$whose = (bool) array_intersect( self::kinds( $h['questions'] ), self::WHOSE );
			$row   = [
				'number'   => (string) $h['invoice_number'],
				'customer' => (string) $h['customer_name'],
				'date'     => (string) $h['date'],
				'billed'   => round( (float) $h['billed'], 2 ),
			];
			if ( ! $payer ) {
				$whose_text = __( 'An administrator looks at whose sale this is before it is paid.', 'zorderz' );
				return $row + [ 'why' => $whose ? $whose_text : __( 'An administrator looks at how its commission was worked out before it is paid.', 'zorderz' ) ];
			}
			$row['commission'] = round( (float) $h['commission'], 2 );
			$decide            = ! empty( $see['decide'] );
			$row['asks']       = array_map( static function ( $q ) use ( $costs, $decide ) {
				return $costs ? [ 'line' => (string) ( $q['description'] ?? '' ), 'amount' => abs( (float) ( $q['amount'] ?? 0 ) ) > 0.005 ? round( (float) $q['amount'], 2 ) : null, 'text' => (string) $q['reason'] ] + ( $decide && '' !== ( $q['name'] ?? '' ) ? [ 'name' => (string) $q['name'] ] : [] )
					: [ 'line' => '', 'amount' => null, 'text' => self::kind_text( (string) $q['ask'] ) ];
			}, $costs ? $h['questions'] : array_values( array_column( $h['questions'], null, 'ask' ) ) );
			if ( $decide ) {
				$row['settle'] = [ 'invoice_id' => (int) $h['invoice_id'], 'asked' => (string) $h['asked'] ];
			}
			return $row;
		}, $held ) );
	}

	/** The sales that somebody decided to pay nothing on, for a reader who has no list of remarks: one that is on no list at all looks forgotten. */
	public static function refused_rows( array $refused ): array {
		return array_values( array_map( static function ( $r ) {
			return [
				'number'   => (string) $r['invoice_number'],
				'customer' => (string) $r['customer_name'],
				'date'     => (string) $r['date'],
				'billed'   => round( (float) $r['billed'], 2 ),
				'why'      => __( 'An administrator looked at this sale. Nothing is paid on it here.', 'zorderz' ),
			];
		}, $refused ) );
	}

	/**
	 * The sentences beside a figure: how many sales are not in it; '' for none.
	 *
	 * @param array $calc ZCC_Statement::work_out()'s answer: held, refused, and held_outside, the sales in question on other
	 *                    days of the same months of somebody who is paid by tiers.
	 */
	public static function beside( array $calc ): string {
		$say = [];
		$n   = count( $calc['held'] ?? [] );
		if ( $n ) {
			/* translators: %d: a number of sales */
			$say[] = sprintf( _n( '%d sale is in question and not in this figure. It waits until an administrator has looked at it.', '%d sales are in question and not in this figure. They wait until an administrator has looked at them.', $n, 'zorderz' ), $n );
		}
		$say[] = self::outside_text( (int) ( $calc['held_outside'] ?? 0 ) );
		$n     = count( $calc['refused'] ?? [] );
		if ( $n ) {
			/* translators: %d: a number of sales */
			$say[] = sprintf( _n( '%d sale was looked at by an administrator, and nothing is paid on it.', '%d sales were looked at by an administrator, and nothing is paid on them.', $n, 'zorderz' ), $n );
		}
		return implode( ' ', array_filter( $say, 'strlen' ) );
	}

	/** Tiers run through the whole month, so what waits on another day of it can change what these days earn. */
	public static function outside_text( int $n ): string {
		/* translators: %d: a number of sales */
		return $n ? sprintf( _n( '%d sale on other days of the month is in question too. Once it is settled, the tiers can change this figure.', '%d sales on other days of the month are in question too. Once they are settled, the tiers can change this figure.', $n, 'zorderz' ), $n ) : '';
	}
}
