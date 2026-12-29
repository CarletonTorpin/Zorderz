<?php
/**
 * ZDZ_LLM_Meter -- the model gateway's calls in the Ai ledger and in the monthly budget.
 *
 * The router prices each try before it is sent and writes a row for it. A call that goes to the model gateway by itself
 * (ZDZ_Core_Poe::request(): a site that has only the gateway's key, a second reader) passes through here instead, so
 * the Ai usage page and the budget see both roads. The router's own calls through the gateway are marked `_counted` and
 * are not counted twice.
 *
 *   before   open(): with a monthly budget set, the most the call is likely to cost is booked as a hold, as the router
 *            does; when the month's money is used up, or the ledger cannot be read, the call is not made. With no budget
 *            set nothing is held and nothing is refused: the calls are only listed.
 *   after    close(): one row (numbers and code words only), the hold released, the 50% and 80% alerts.
 *
 * WHAT A CALL COSTS. The gateway answers with the tokens it used; when it does not, they are counted from the words (a
 * token per three bytes, a picture at a fixed size). The price is the model's own, from the same table as the router's
 * (Zorderz -> Ai usage -> Setup). A gateway model with no prices of its own is counted at the site's primary model's
 * prices, on the safe side, until somebody types them; the page says so. With no prices at all the calls are listed at
 * $0.00. seen() holds the names of the gateway's models that were asked, so the page can offer a row for each.
 *
 * A call cannot be cut to a smaller size here (the gateway takes no output limit), so the last call of a month may pass
 * the line by what it cost.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_LLM_Meter {

	/** The ledger's code word for the gateway (ZDZ_LLM_Poe::name()). */
	const PROVIDER = 'poe';
	/** The gateway's models that were asked: [ name => unix time of the last call ]. Names only. */
	const SEEN_OPTION = 'zdz_llm_gateway_models';
	const SEEN_MAX    = 20;
	/** Output tokens a call is booked at before it is sent. */
	const OUT_GUESS = 4000;
	/** What a picture counts as, in tokens, when the gateway does not say. */
	const PICTURE_TOKENS = 5000;

	/* ================================================================== prices */

	/** A gateway model's prices: its own, else the primary model's; null when neither has any. */
	public static function rates( string $model ): ?array {
		$own = ZDZ_Core_LLM::prices_for( $model );
		if ( null !== $own ) {
			return $own;
		}
		$main = (string) ( ZDZ_Core_LLM::models()['primary'] ?? '' );
		return '' === $main ? null : ZDZ_Core_LLM::prices_for( $main );
	}

	/** Whose prices those are: 'own', 'main' or '' (none). */
	public static function priced_by( string $model ): string {
		return null !== ZDZ_Core_LLM::prices_for( $model ) ? 'own' : ( null !== self::rates( $model ) ? 'main' : '' );
	}

	/** USD of a finished call, 0.0 when there are no prices to count it with. */
	public static function usd( string $model, array $usage ): float {
		$rates = self::rates( $model );
		return null === $rates ? 0.0 : (float) ZDZ_Core_LLM::cost( $rates, $usage + ZDZ_LLM_Wire::zero_usage(), false );
	}

	/** The gateway's models that were asked, newest first. */
	public static function seen(): array {
		$s = function_exists( 'get_option' ) ? get_option( self::SEEN_OPTION, array() ) : array();
		$s = array_filter( is_array( $s ) ? $s : array(), 'is_numeric' );
		arsort( $s );
		return array_slice( array_map( 'strval', array_keys( $s ) ), 0, self::SEEN_MAX );
	}

	private static function remember( string $model ): void {
		if ( '' === $model || strlen( $model ) > 100 ) {
			return;
		}
		$s = get_option( self::SEEN_OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		if ( isset( $s[ $model ] ) && time() - (int) $s[ $model ] < 86400 ) {
			return;   // written once a day at most
		}
		$s[ $model ] = time();
		arsort( $s );
		update_option( self::SEEN_OPTION, array_slice( $s, 0, self::SEEN_MAX, true ), false );
	}

	/* ================================================================== tokens */

	/** The size of the gateway's messages: [ tokens, pictures ]. */
	public static function size( array $messages ): array {
		$bytes    = 0;
		$pictures = 0;
		foreach ( $messages as $m ) {
			$c      = is_array( $m ) ? ( $m['content'] ?? '' ) : '';
			$bytes += 12;
			foreach ( is_array( $c ) ? $c : array( array( 'type' => 'text', 'text' => (string) $c ) ) as $p ) {
				if ( is_array( $p ) && 'text' === ( $p['type'] ?? '' ) ) {
					$bytes += strlen( (string) ( $p['text'] ?? '' ) );
				} else {
					$pictures++;   // a picture or a file, by address or by its bytes
				}
			}
		}
		return array( (int) ceil( $bytes / 3 ) + $pictures * self::PICTURE_TOKENS, $pictures );
	}

	/**
	 * The tokens of a finished call, in the ledger's own shape: what the gateway said, else the counted size.
	 *
	 * @param array  $data the gateway's whole answer (its `usage`, when it gives one).
	 * @param int    $in   size() of what was sent.
	 * @param string $text the answer.
	 */
	public static function usage( array $data, int $in, string $text ): array {
		$u = is_array( $data['usage'] ?? null ) ? $data['usage'] : array();
		$n = static function ( $v ) {
			return is_numeric( $v ) && $v > 0 ? (int) $v : 0;
		};
		$said_in = $n( $u['prompt_tokens'] ?? 0 );
		$cached  = min( $said_in, $n( is_array( $u['prompt_tokens_details'] ?? null ) ? ( $u['prompt_tokens_details']['cached_tokens'] ?? 0 ) : 0 ) );
		$out     = $n( $u['completion_tokens'] ?? 0 );
		return array(
			'in'         => $said_in > 0 ? $said_in - $cached : $in,
			'cache_read' => $cached,
			'out'        => $out > 0 ? $out : (int) ceil( strlen( $text ) / 3 ),
		) + ZDZ_LLM_Wire::zero_usage();
	}

	/* ================================================================== one call */

	/**
	 * Before a call: the ticket close() needs, or a WP_Error when it may not be made (zdz_budget: the month's money is
	 * used up; zdz_budget_unread: the spend cannot be read). null: nothing can be counted here and no budget asks for it.
	 *
	 * @param array  $who      caller (an app id from the router's table), role (one of its kinds of call), coded (how
	 *                         many details went as codes).
	 * @param string $model    the model asked.
	 * @param array  $messages what is sent.
	 * @param int    $wait_s   the most the call may take.
	 * @return array|WP_Error|null
	 */
	public static function open( array $who, string $model, array $messages, int $wait_s ) {
		$budgets = array( 'set' => true );
		try {
			$budgets               = ZDZ_Core_LLM::budgets();
			list( $in, $pictures ) = self::size( $messages );
			$caller                = (string) ( $who['caller'] ?? '' );
			$role                  = (string) ( $who['role'] ?? '' );
			$rates                 = self::rates( $model );
			$ticket                = array(
				'row'   => array(
					'caller'       => isset( ZDZ_Core_LLM::CALLERS[ $caller ] ) ? $caller : 'other',
					'role'         => isset( ZDZ_Core_LLM::ROLES[ $role ] ) ? $role : 'other',
					'provider'     => self::PROVIDER,
					'model'        => ZDZ_Core_LLM::model_code( $model ),
					'picture_sent' => $pictures ? 1 : 0,
					'coded_count'  => (int) ( $who['coded'] ?? 0 ),
				),
				'model' => $model,
				'in'    => $in,
				'worst' => null === $rates ? 0.0 : (float) ZDZ_Core_LLM::cost( $rates, array( 'in' => $in, 'out' => self::OUT_GUESS ) + ZDZ_LLM_Wire::zero_usage(), false ),
				'hold'  => 0,
				't0'    => microtime( true ),
			);
			if ( ! self::can_write() ) {
				return $budgets['set'] ? self::refusal( 'unread' ) : null;
			}
			if ( ! $budgets['set'] ) {
				return $ticket;
			}
			$cap   = isset( ZDZ_Core_LLM::ROLES[ $role ] ) ? (float) ZDZ_Core_LLM::role( $role )['cap_usd'] : 1.0;
			$lines = array( 'app' => (int) round( $budgets['app'] * 1000 ), 'all' => (int) round( $budgets['all'] * 1000 ) );
			// a call nobody can price is booked at the smallest amount: it is refused only once the month is used up
			$hold = ZDZ_LLM_Ledger::reserve( max( 0.001, min( $cap, $ticket['worst'] ) ), $lines, true, $wait_s + ZDZ_Core_LLM::HOLD_GRACE_S );
			if ( null === $hold ) {
				return self::refusal( 'unread', $ticket );
			}
			if ( $hold['usd'] <= 0 ) {
				return self::refusal( 'month', $ticket );
			}
			$ticket['hold'] = (int) $hold['id'];
			return $ticket;
		} catch ( Throwable $e ) {
			self::log( $e );
			return empty( $budgets['set'] ) ? null : self::refusal( 'unread' );
		}
	}

	/** After a call: its row, its hold released, the month's alerts. $result is the gateway's answer or its WP_Error. */
	public static function close( $ticket, $result ): void {
		if ( ! is_array( $ticket ) ) {
			return;
		}
		try {
			$row = $ticket['row'];
			$usd = 0.0;
			if ( is_wp_error( $result ) ) {
				$d              = $result->get_error_data();
				$d              = is_array( $d ) ? $d : array();
				$status         = (int) ( $d['status'] ?? 0 );
				$row['outcome'] = 'error_' . ( 'zdz_empty' === $result->get_error_code() ? 'empty' : ZDZ_LLM_Wire::classify( $status ) );
				if ( 0 === $status && preg_match( '/timed? ?out|error 28\b/i', (string) $result->get_error_message() ) ) {
					$usd = (float) $ticket['worst'];   // nobody waited for it, but it probably ran
				}
			} else {
				$model          = is_array( $result ) && '' !== (string) ( $result['model'] ?? '' ) ? (string) $result['model'] : (string) $ticket['model'];
				$data           = is_array( $result ) && is_array( $result['data'] ?? null ) ? $result['data'] : array();
				$usage          = self::usage( $data, (int) $ticket['in'], is_array( $result ) ? (string) ( $result['text'] ?? '' ) : (string) $result );
				$usd            = self::usd( $model, $usage );
				$row['outcome'] = 'ok';
				$row['model']   = ZDZ_Core_LLM::model_code( $model );
				$row           += array( 'in_tokens' => $usage['in'], 'cache_read' => $usage['cache_read'], 'out_tokens' => $usage['out'], 'fallback' => $model !== (string) $ticket['model'] ? 1 : 0 );
				self::remember( $model );
			}
			$row['usd_milli'] = (int) ceil( $usd * 1000 );
			$row['ms']        = (int) round( ( microtime( true ) - (float) $ticket['t0'] ) * 1000 );
			$written          = ZDZ_LLM_Ledger::write( $row );
			if ( $written && $ticket['hold'] ) {
				ZDZ_LLM_Ledger::release( $ticket['hold'] );   // only now: its cost is in the ledger
			}
			if ( $written && $row['usd_milli'] > 0 ) {
				ZDZ_Core_LLM::maybe_alert();
			}
		} catch ( Throwable $e ) {
			self::log( $e );
		}
	}

	/** Can a row be kept here at all? */
	private static function can_write(): bool {
		global $wpdb;
		return is_object( $wpdb ) && method_exists( $wpdb, 'insert' ) && ZDZ_LLM_Ledger::maybe_install();
	}

	/** A call that is not made, said plainly; listed when it can be. */
	private static function refusal( string $why, ?array $ticket = null ): WP_Error {
		if ( $ticket ) {
			ZDZ_LLM_Ledger::write( array( 'outcome' => 'month' === $why ? 'refused_month' : 'refused_ledger' ) + $ticket['row'] );
		}
		return 'month' === $why
			? new WP_Error( 'zdz_budget', __( 'The Ai\'s budget for this month is used up.', 'zorderz' ), array( 'status' => 0, 'model' => '' ) )
			: new WP_Error( 'zdz_budget_unread', __( 'The Ai\'s spend can\'t be read right now, so nothing was sent.', 'zorderz' ), array( 'status' => 0, 'model' => '' ) );
	}

	private static function log( Throwable $e ): void {
		if ( function_exists( 'error_log' ) ) {
			error_log( 'ZDZ_LLM_Meter: a gateway call could not be counted (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a class name only
		}
	}
}
