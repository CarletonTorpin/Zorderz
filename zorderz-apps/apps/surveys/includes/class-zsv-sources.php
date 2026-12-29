<?php
/**
 * Zorderz Surveys — where a batch's invoices and customers come from: the site's own copies first (ZSV_Copies), the
 * billing system (ZSV_Billing) for what they lack, and an old copy when the billing system cannot be asked.
 *
 * THE INVOICE LIST (invoices()), in this order:
 *   1. the site's invoice copy, when its owner says it is current. The billing system is not asked at all;
 *   2. the billing system, when the copy is stale, not there or not allowed for this person. Skipped when the copy is
 *      only stale and the billing system is already known to be down;
 *   3. the copy as of its last catch-up, up to the age limit, when the billing system did not give the list. $list then
 *      says how old it is and why the billing system did not answer, and the pages say both;
 *   4. otherwise a plain sentence (ZSV_Billing_Trouble), which also says when the copy was too old or paused.
 * A list request that a site changed itself (`zdz_survey_billing_fetch_params`), or one that looks back further than the
 * copy goes, is a question for the billing system: the copy is only 3. for it.
 *
 * ONE CUSTOMER (customer()): the customer copy answers on its own while it is fresh, or while the billing system cannot
 * be relied on in this request; otherwise the billing system is asked and an older copy stands in when it does not
 * answer. "This customer has no e-mail" is only ever the billing system's word: a customer the copy lacks, and about
 * whom the billing system could not be asked, is FAILED: left out of this batch and asked about again by the next.
 *
 * A batch waits as little as it can on a billing system that does not answer. While the customer copy answers, one failed
 * lookup ends the asking for the request, and a batch whose list came from an old copy asks about one customer per
 * request at most, which is enough to notice the billing system coming back.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_Sources {

	/** customer(): the billing system could not be asked, so nothing is known about them. */
	const FAILED = 'failed';

	/** @var ZSV_Billing */
	private $billing;

	/** @var ZSV_Copies */
	private $copies;

	/** @var bool This batch's list came from a copy because the billing system did not give it. */
	private $on_copy;

	/** @var bool The one lookup such a batch makes in a request was made. */
	private $probed = false;

	/** @var bool A lookup failed in this request while the customer copy answers: nobody else is asked about. */
	private $gave_up = false;

	/** @var bool Did the billing system answer a customer lookup in this request? */
	private $answered = false;

	/**
	 * Where the last invoices() came from: source 'copy' (current), 'copy_stale' (it stood in for the billing system) or
	 * 'billing'; as_of, when the copy last caught up (unix) or null; why the billing system did not give the list
	 * ('down', 'refused', 'not_connected', 'slow', 'error', or '' when it did or was not asked); days, how far back the
	 * list goes when that is less than what was asked for, else 0.
	 */
	public $list = array( 'source' => '', 'as_of' => null, 'why' => '', 'days' => 0 );

	public function __construct( ZSV_Billing $billing, ZSV_Copies $copies, bool $on_copy = false ) {
		$this->billing = $billing;
		$this->copies  = $copies;
		$this->on_copy = $on_copy;
	}

	/* ── the invoice list ───────────────────────────────────────── */

	/**
	 * The invoices of the last $days days.
	 *
	 * @param array $params The billing system's list request.
	 * @param bool  $own    The site changed that request itself, so only the billing system can answer it as asked.
	 * @return array[] In the billing system's shape.
	 * @throws ZSV_Billing_Trouble When neither the billing system nor a usable copy gives it.
	 */
	public function invoices( int $days, array $params, bool $own = false ): array {
		$this->list = array( 'source' => '', 'as_of' => null, 'why' => '', 'days' => 0 );
		$first      = ZSV_Settings::copies_first();
		$rows       = null;
		if ( $first && ! $own ) {
			$rows = $this->copies->paid( $days );
			if ( null !== $rows && $this->copies->paid_days >= $days ) {
				return $this->from_copy( $rows, 'copy', '', $days );
			}
		}
		// Off, paused or not there: the billing system, and no second question to the copy. What the billing system not
		// answering can get over is a copy that is behind, that does not go back far enough, or that was not asked yet.
		$stand_in = $first && ( $own || null !== $rows || 'stale' === $this->copies->paid_why );
		$tried    = false;
		if ( $stand_in && $this->billing->is_down() ) {
			$tried = true;
			$rows  = $this->copies->paid( $days, true );
			if ( null !== $rows ) {
				// The mark an earlier request left is not renewed here: nothing was asked. It runs out by itself, so the
				// billing system coming back is noticed.
				return $this->from_copy( $rows, 'copy_stale', 'down', $days );
			}
		}
		try {
			$rows                 = $this->billing->invoices( $params );
			$this->list['source'] = 'billing';
			return $rows;
		} catch ( ZSV_Billing_Trouble $e ) {
			if ( $stand_in && ! $tried ) {
				$rows = $this->copies->paid( $days, true );
				if ( null !== $rows ) {
					if ( 'hiccup' === $this->billing->failure ) {
						$this->billing->mark_down();   // the next requests read the copies at once
					}
					return $this->from_copy( $rows, 'copy_stale', self::why( $this->billing->failure ), $days );
				}
			}
			throw new ZSV_Billing_Trouble( $e->getMessage() . $this->copy_note() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: a sentence the request answers with as JSON, and the page shows as text.
		}
	}

	private function from_copy( array $rows, string $source, string $why, int $days ): array {
		$this->on_copy = 'copy_stale' === $source;
		$this->list    = array(
			'source' => $source,
			'as_of'  => $this->copies->paid_at,
			'why'    => $why,
			'days'   => $this->copies->paid_days < $days ? $this->copies->paid_days : 0,
		);
		error_log( sprintf(
			'Zorderz Surveys: %d invoices from the invoice copy%s%s.',
			count( $rows ),
			$this->copies->paid_at ? ' as of ' . gmdate( 'Y-m-d H:i', $this->copies->paid_at ) . ' UTC' : '',
			'' !== $why ? ' (the billing system did not give the list: ' . $why . ')' : ''
		) );
		return $rows;
	}

	/** A failure of the list, as the pages say it. */
	private static function why( string $failure ): string {
		$words = array( 'hiccup' => 'down', 'refused' => 'refused', 'not_connected' => 'not_connected', 'time' => 'slow' );
		return $words[ $failure ] ?? 'error';
	}

	/** Why the site's copy was not used, when it could have been: a sentence to add, or ''. */
	private function copy_note(): string {
		if ( ! ZSV_Settings::copies_first() ) {
			return '';
		}
		if ( 'paused' === $this->copies->paid_why ) {
			return ' ' . __( 'The site\'s own invoice copy is paused in Commission\'s settings, so it was not used.', 'zorderz' );
		}
		if ( 'too old' === $this->copies->paid_why ) {
			return ' ' . ( $this->copies->paid_at
				/* translators: %s: a day and a time of day */
				? sprintf( __( 'The site\'s own invoice copy was last brought up to date %s, too long ago to use.', 'zorderz' ), ZSV_Settings::short_stamp( $this->copies->paid_at ) )
				: __( 'The site\'s own invoice copy does not say how old it is, so it was not used.', 'zorderz' ) );
		}
		return '';
	}

	/* ── one customer ───────────────────────────────────────────── */

	/** Ask the customer copy about all of these at once (an empty list: is it there at all?). */
	public function prefetch( array $ids ): void {
		if ( ZSV_Settings::copies_first() ) {
			$this->copies->fetch( $ids );
		}
	}

	/**
	 * One customer.
	 *
	 * @param int $id The billing system's customer id.
	 * @return array{0:?array,1:string,2:string} The customer in the billing system's shape or null; the status ('' found,
	 *   or there is no id to ask about; 'not_found', the billing system's own word; FAILED); 'copy', 'billing' or ''.
	 */
	public function customer( int $id ): array {
		if ( $id < 1 ) {
			return array( null, '', '' );
		}
		$this->prefetch( array( $id ) );
		$in_copy = $this->copies->has_email( $id );
		if ( $in_copy && ( $this->copies->fresh() || $this->unavailable() ) ) {
			return array( $this->copies->customer( $id ), '', 'copy' );
		}
		$copy = $this->copies->answering();
		if ( $copy ) {
			// While the copy answers, a batch does not wait on a billing system that refused, is not connected or did not
			// answer in this request. Without the copy every customer is asked about, and the batch stops if that fails.
			if ( $this->billing->refused > 0 || ! $this->billing->connected() || $this->gave_up || ( $this->on_copy && $this->probed ) ) {
				return array( null, self::FAILED, '' );
			}
			$this->probed = $this->probed || $this->on_copy;
		}
		$client = $this->billing->customer( $id, $copy );
		$status = $this->billing->status;
		if ( self::FAILED !== $status ) {
			$this->answered = true;
			$this->on_copy  = false;   // it is back: the rest of this request asks it as usual
			return array( $client, $status, 'billing' );
		}
		$this->gave_up = $copy;
		return $in_copy ? array( $this->copies->customer( $id ), '', 'copy' ) : array( null, self::FAILED, '' );
	}

	/** May the billing system NOT be relied on for the rest of this request? */
	private function unavailable(): bool {
		$b = $this->billing;
		return ( $this->copies->answering() && ( $this->on_copy || $this->gave_up ) )
			|| ! $b->connected() || $b->is_down() || $b->refused > 0 || $b->ran_out_of_time();
	}

	/* ── what the batch says about it ───────────────────────────── */

	/** Where the customers of this batch come from: 'copy' while the customer copy answers, else 'billing'. */
	public function contacts(): string {
		return $this->copies->answering() ? 'copy' : 'billing';
	}

	/** Why customers could not be looked up, when that will not mend by itself: 'not_connected', 'refused', or ''. */
	public function lookup_why(): string {
		if ( ! $this->billing->connected() ) {
			return 'not_connected';
		}
		return $this->billing->refused > 0 ? 'refused' : '';
	}

	/** Did the billing system answer a customer lookup in this request? */
	public function billing_answered(): bool {
		return $this->answered;
	}

	/**
	 * A customer could not be looked up: does the batch stop here? Not while the customer copy answers (the few it lacks
	 * are left out of this batch), nor for one failure on a billing system that otherwise answers. Otherwise the sentence
	 * for the person: going on would only leave everybody out.
	 */
	public function stop_sentence(): string {
		$why = $this->lookup_why();
		if ( $this->copies->answering() || ( '' === $why && ! $this->billing->is_down() ) ) {
			return '';
		}
		if ( $this->copies->refused_person() ) {
			if ( 'not_connected' === $why ) {
				return __( 'Your account cannot read the site\'s own customer copy, so this batch needs the billing system, which is not connected. Nobody was left out: the batch waits here. Somebody in the office can run it.', 'zorderz' );
			}
			return 'refused' === $why
				? __( 'Your account cannot read the site\'s own customer copy, so this batch needs the billing system, which refused the customer lookups. Nobody was left out: the batch waits here. Somebody in the office can run it.', 'zorderz' )
				: __( 'Your account cannot read the site\'s own customer copy, so this batch needs the billing system, which is not answering customer lookups right now. Nobody was left out: the batch waits here. Somebody in the office can run it.', 'zorderz' );
		}
		if ( 'not_connected' === $why ) {
			return ZSV_Billing::not_connected_sentence() . ' ' . __( 'Without it, or the site\'s own customer copy, customers cannot be looked up, so the batch stopped here.', 'zorderz' );
		}
		return 'refused' === $why
			? __( 'The billing system refused the customer lookups, so the batch stopped here. Its connection may need to be renewed under Zorderz → Credentials.', 'zorderz' )
			: __( 'The billing system is not answering customer lookups right now, so the batch stopped here. Try again in a few minutes; its status page may say more.', 'zorderz' );
	}
}
