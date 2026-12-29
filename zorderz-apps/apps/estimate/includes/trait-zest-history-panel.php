<?php
/**
 * ZEST_History_Panel - the history on the desk's Admin screen: the switch, what is copied and what is not and why, the look-up
 * of one number, and the documents the Earlier tab opens from it.
 *
 * It says "copied" only when that is so: a full comparison and the walk are through, nothing has stopped, nothing waits past its
 * time, nothing was set aside, the store is the one the copy went to, and the last full comparison is under a day and a half old.
 * Anything in doubt is "not up to date", with the reason beside it (facts()). A number that could not be read is a dash, never 0.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_History_Panel {

	/* ─────────────────────────── the words ─────────────────────────── */

	/** A sentence by its key. %s: the billing system's name, a time, a number. */
	private static function words( string $key ): string {
		$there = ZEST_Desk::billing_name();
		switch ( $key ) {
			/* what holds it up, or is not kept up; each ends with what to do about it */
			case 'stopped':
				/* translators: %s: a time */
				return __( 'Nothing has been copied since %s: the job on this site has not had a turn since then. WordPress runs it when somebody visits the site. If this is still here in an hour, its scheduled jobs need a look.', 'zorderz' );
			case 'failing':
				return __( 'Waiting: this site\'s own copies cannot be read just now. If this is still here tomorrow, the site\'s database needs a look.', 'zorderz' );
			case 'broken':
				return __( 'Waiting: the job on this site stopped with an error. If this is still here tomorrow, the site\'s error log says more.', 'zorderz' );
			case 'store':
				return __( 'Waiting: the store did not answer. It tries again by itself.', 'zorderz' );
			case 'refused':
				return __( 'Waiting: the documents gateway did not accept this site. Its signing secret and the one on Zorderz → Credentials must be the same.', 'zorderz' );
			case 'gateway':
				return __( 'Waiting: the documents gateway needs its update first. It is older than 1.1.0, which is the first that keeps a history. The gateway\'s guide says how to update it; the desk itself works on.', 'zorderz' );
			case 'nodb':
				return __( 'Waiting: the history\'s own database is not connected to the documents gateway yet (the binding HISTORY; the gateway\'s guide says how). The desk itself works on.', 'zorderz' );
			case 'replaced':
				return __( 'The store was replaced or put back to an earlier time. What is missing there is sent again within a day.', 'zorderz' );
			case 'reader':
				return __( 'Waiting: gate and lockbox codes cannot be found and taken out just now, so nothing is copied.', 'zorderz' );
			case 'inv_loading':
				return __( 'Invoices wait: Commission is still building its copy of them.', 'zorderz' );
			case 'inv_absent':
				return __( 'Invoices are not copied: this site keeps no copy of them. Switch on the invoice copy in Commission\'s settings ("Keep it, compare only" is enough), and they follow.', 'zorderz' );
			case 'inv_stopped':
				return __( 'Invoices are no longer copied: Commission\'s copy of them is gone or switched off. What was copied stays.', 'zorderz' );
			case 'inv_stale':
				/* translators: %s: a time */
				return __( 'Commission\'s copy of the invoices has not been brought up to date since %s, so changed invoices wait.', 'zorderz' );
			case 'led_stale':
				/* translators: 1: the billing system's name, 2: a time */
				return sprintf( __( 'The assistant\'s ledger has not read %1$s since %2$s, so what is changed there is not noticed.', 'zorderz' ), $there, '%s' );
			case 'led_never':
				/* translators: %s: the billing system's name */
				return sprintf( __( 'The assistant\'s ledger has not read %s for more than a day, so what is changed there is not noticed.', 'zorderz' ), $there );
			case 'led_absent':
				/* translators: %s: the billing system's name */
				return sprintf( __( 'The assistant\'s ledger is not on this site, so what is changed in %s itself is not noticed.', 'zorderz' ), $there );
			case 'walk':
				/* translators: %s: the billing system's name */
				return sprintf( __( 'The lines of estimates made outside this app wait: %s cannot be read just now.', 'zorderz' ), $there );
			case 'walk_stopped':
				return __( 'The lines of older estimates made outside this app could not be read: the billing system does not list them by their date.', 'zorderz' );
			case 'no_source':
				return __( 'Waiting: no billing system is connected that can be read, so nothing new is copied. What was copied stays.', 'zorderz' );
			case 'brake':
				return __( 'Today\'s limit was reached. The rest go within a day.', 'zorderz' );
			/* why it paused itself */
			case 'why_key':
				return __( 'Paused by itself: this site\'s sealing key is not the one that was checked. Nothing is copied. Put the old key back, or turn it on with the code of the new one: then everything is copied again.', 'zorderz' );
			case 'why_host':
				return __( 'Paused by itself: this is not the site it was turned on for. Nothing is copied from here.', 'zorderz' );
			case 'why_setup':
				return __( 'Paused by itself: this site no longer has the gateway\'s address or keys. Nothing is copied.', 'zorderz' );
			case 'why_store':
				return __( 'Paused by itself: the store was replaced or put back twice in one day. Nothing is copied. Find out why before you turn it on again.', 'zorderz' );
			/* the notes for the administrators */
			case 'note_key':
				return __( 'The history of your billing system paused itself: the site\'s sealing key is not the one that was checked. Nothing is lost.', 'zorderz' );
			case 'note_host':
				return __( 'The history of your billing system paused itself: this is not the site it was turned on for. Nothing is lost.', 'zorderz' );
			case 'note_setup':
				return __( 'The history of your billing system paused itself: the documents gateway is not set up here any more. Nothing is lost.', 'zorderz' );
			case 'note_store':
				return __( 'The history of your billing system paused itself: its store was replaced or put back twice in one day. Nothing is lost.', 'zorderz' );
			case 'note_late':
				/* translators: %s: a time */
				return __( 'The history of your billing system has not been up to date since %s. The reason stands under it on the desk\'s Admin page.', 'zorderz' );
			/* the switch */
			case 'need_code':
				return __( 'First check your own copies of the sealing key (ZDZ_DOCS_KEY): what is in the store can be read with that key alone. For each copy run "make_keys.py check-code" from the gateway\'s folder, then type the code it shows. If the key is lost and no copy is good, nobody can ever read this history again.', 'zorderz' );
			case 'not_code':
				return __( 'The code is 12 letters and digits, like 3F9A-01BC-77D2.', 'zorderz' );
			case 'wrong':
				return __( 'That is not the code of this site\'s key, so nothing was turned on. Check your copy again. If it is still another code, that copy could not open the history: change nothing until you know why.', 'zorderz' );
			case 'site_copy':
				return __( 'This is a copy of the site, so its history is not turned on from here.', 'zorderz' );
			case 'no_table':
				return __( 'The history\'s own table could not be made on this site, so nothing was turned on.', 'zorderz' );
			case 'cannot':
				return __( 'No billing system is connected here that can be read, so there is nothing to keep a history of.', 'zorderz' );
			/* the look-up */
			case 'none_estimate':
				/* translators: %s: a number */
				return __( 'There is no estimate #%s in the copy that you can open.', 'zorderz' );
			case 'none_invoice':
				/* translators: %s: a number */
				return __( 'There is no invoice #%s in the copy that you can open.', 'zorderz' );
			case 'number':
				return __( 'Type the number as it is in the billing system.', 'zorderz' );
			case 'unread':
				return __( 'Whose document this is could not be read just now. Try again in a moment.', 'zorderz' );
			case 'locked':
				return __( 'This one could not be opened with this site\'s sealing key.', 'zorderz' );
		}
		return '';
	}

	/** A time as the panel says it, in the business's own form and time zone; '' for none. */
	private static function when( int $t ): string {
		$form = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, g:i a' ) : 'M j, g:i a';
		return $t > 0 ? ( function_exists( 'wp_date' ) ? (string) wp_date( $form, $t ) : gmdate( $form, $t ) ) : '';
	}

	/** A number, or a dash for one that could not be read. */
	private static function count_words( ?int $n ): string {
		return null === $n ? '-' : ( function_exists( 'number_format_i18n' ) ? number_format_i18n( $n ) : number_format( $n ) );
	}

	/* ─────────────────────────── is it up to date? ─────────────────────────── */

	/** When the job last ran, or was turned on when it has not since. */
	private static function last_run( array $st, array $k ): int {
		return max( (int) $k['on'], (int) $st['last']['at'] );
	}

	/**
	 * Is the copy up to date, and if not, why? Asked by the panel, and by the job itself for the administrators' note; while it is on
	 * only. $here: counts(). $other: what the store said just now is not what this copy went to.
	 *
	 * @return array {
	 *     line:  first | stuck (the first copy, going on or held up) | again (everything is compared again, since `since`) | done |
	 *            done_estimates (this site has no copy of the invoices) | part (but the lines of some older estimates) | late
	 *     since: unix
	 *     notes: [ [ code, a number or null, a time or 0 ] ]
	 * }
	 */
	private static function facts( array $st, array $k, array $here, bool $other = false ): array {
		$now   = self::now();
		$notes = array();
		// what holds everything up
		$from = self::last_run( $st, $k );
		if ( $now - $from > self::STOPPED_S ) {
			$notes[] = array( 'stopped', null, $from );
		} elseif ( (int) $st['last']['at'] >= (int) $k['on'] && in_array( $st['last']['why'], array( 'read', 'table', 'error' ), true ) ) {
			$notes[] = array( 'read' === $st['last']['why'] ? 'failing' : 'broken', null, 0 );
		}
		if ( '' !== $st['wait']['why'] ) {
			$notes[] = array( $st['wait']['why'], null, 0 );   // store | gateway | nodb | refused
		}
		if ( ! $st['reader'] || ! class_exists( 'ZEST_Sealed' ) || ! ZEST_Sealed::on() ) {
			$notes[] = array( 'reader', null, 0 );
		}
		if ( null === self::source() ) {
			$notes[] = array( 'no_source', null, 0 );
		}
		$held = (bool) $notes;
		if ( $other ) {
			$notes[] = array( 'replaced', null, 0 );   // the job finds it at its next round and acts on it; here it is only said
		}
		// what the copy is made from
		$walked = $st['walk']['done'] > 0;
		$done   = $st['checked'] > 0 && ( $walked || $st['walk']['stopped'] > 0 );
		$copy   = self::copy_state();
		if ( 'loading' === $copy ) {
			$notes[] = array( 'inv_loading', null, 0 );
		} elseif ( 'absent' === $copy ) {
			$notes[] = array( (int) $here['sent_inv'] > 0 ? 'inv_stopped' : 'inv_absent', null, 0 );
		} elseif ( 'yes' === $copy ) {
			$at = (int) ( self::copied( static function ( $c ) {
				return array( $c::kept_until() );
			} )[0] ?? 0 );
			if ( $at > 0 && $now - $at > DAY_IN_SECONDS ) {
				$notes[] = array( 'inv_stale', null, $at );
			}
		}
		$ledger = self::ledger_state();
		if ( 'absent' === $ledger ) {
			$notes[] = array( 'led_absent', null, 0 );
		} elseif ( 'yes' === $ledger ) {
			$at = self::ledger_read();
			if ( $at > 0 ? $now - $at > DAY_IN_SECONDS : ! class_exists( 'ZANA_Ledger' ) ) {
				$notes[] = array( $at > 0 ? 'led_stale' : 'led_never', null, $at );
			}
		}
		if ( ! $walked && $st['walk']['stopped'] > 0 ) {
			$notes[] = array( 'walk_stopped', null, 0 );
		} elseif ( ! $walked && '' !== $st['walk']['why'] ) {
			$notes[] = array( 'walk', null, 0 );
		} elseif ( $walked && '' !== $st['walk']['why'] && (int) $here['marks'] > 0 ) {
			$notes[] = array( 'marks', (int) $here['marks'], 0 );
		} elseif ( $walked && (int) $here['ids'] > 0 ) {
			$notes[] = array( 'ids', (int) $here['ids'], 0 );
		}
		if ( ! $st['full'] && (int) $here['waiting'] > 0 && gmdate( 'Y-m-d', $now ) === $st['out']['day'] && $st['out']['n'] >= self::DAY_MAX ) {
			$notes[] = array( 'brake', null, 0 );
		}
		// the sentence
		$since = 0;
		if ( (int) $k['again'] > $st['again'] ) {
			$since = (int) $k['again'];
		} elseif ( $st['redo'] > 0 ) {
			$since = $st['redo'];
		} elseif ( $done && $st['full_at'] < (int) $k['on'] ) {
			$since = (int) $k['on'];   // turned on again: what changed meanwhile is found by the comparison that begins now
		}
		$bad = $held || array_diff( array_column( $notes, 0 ), array( 'inv_absent', 'walk_stopped' ) ) || null === $here['late'] || (int) $here['aside'] > 0 || (int) $here['late'] > 0 || $now - $st['full_at'] > self::CHECK_OLD_S;
		if ( $since > 0 ) {
			$line = $held ? ( $st['full_at'] > 0 ? 'late' : 'stuck' ) : 'again';
		} elseif ( ! $done ) {
			$line = $held ? 'stuck' : 'first';
		} elseif ( $bad ) {
			$line = 'late';
		} else {
			$line = ! $walked ? 'part' : ( 'absent' === $copy ? 'done_estimates' : 'done' );
		}
		return array( 'line' => $line, 'since' => $since, 'notes' => $notes );
	}

	/** When the ledger last read the billing system's estimates to the end (unix), or 0 when it does not say. */
	private static function ledger_read(): int {
		try {
			$v = class_exists( 'ZANA_Ledger' ) && is_callable( array( 'ZANA_Ledger', 'coverage' ) ) ? ZEST_History_Body::stamp( ZANA_Ledger::coverage()['estimates']['last_ok'] ?? '' ) : '';
		} catch ( \Throwable $e ) {
			$v = '';
		}
		return '' === $v ? 0 : max( 0, (int) strtotime( $v . ' UTC' ) );
	}

	/** This site's own counts; null for what could not be read, never 0 for it. */
	private static function counts(): array {
		$own = array( 'sent_inv', 'sent_est', 'sent_lines', 'waiting', 'aside', 'gone', 'marks', 'late', 'held', 'ids' );
		$out = array( 'inv' => null, 'est' => null ) + array_fill_keys( $own, null );
		if ( in_array( self::copy_state(), array( 'yes', 'loading' ), true ) ) {
			$out['inv'] = self::copied( static function ( $c ) {
				return array( $c::count_live() );
			} )[0] ?? null;
		}
		$ledger = self::ledger_state();
		if ( 'yes' === $ledger ) {
			$out['est'] = self::number( 'SELECT COUNT(*) AS n FROM ' . self::ledger_table() . ' WHERE vis_state <> 1' );
		} elseif ( 'absent' === $ledger ) {
			$out['est'] = self::number( 'SELECT COUNT( DISTINCT billing_doc_id ) AS n FROM ' . ZEST_DB::estimates_table() . ' WHERE ' . ZEST_Desk_Old::real_rows() );
		}
		if ( ! self::columns( self::table() ) ) {
			return $out;
		}
		/*
		 * late: waiting two hours past its time. An invoice: also when Commission's copy has not brought it in three looks. An
		 * estimate to be read by its id: when the store has only a summary of it, when a try has failed, or two hours after it was
		 * marked. One changed here that nothing shows as it is now: when a try has failed, or after two hours.
		 */
		$old  = self::now() - self::PROMISED_S;
		$late = "want IN ( 1, 2 ) AND ( due_at < {$old} OR ( want = 1 AND kind = 'i' AND own_at <= true_at AND tries >= 3 ) OR ( want = 1 AND own_at > true_at AND ( tries > 0 OR own_at < {$old} ) )
			OR ( want = 1 AND kind = 'e' AND ( tries > 0 OR ( has_lines = 0 AND sent_at > 0 ) OR ( own_at <= true_at AND due_at < " . ( $old + self::ID_WAIT_S ) . ' ) ) ) )';
		$r    = self::rows( "SELECT kind, has_lines, want, CASE WHEN want = 3 AND why = 'not_found' THEN 1 ELSE 0 END AS is_gone, CASE WHEN want = 1 AND " . self::due() . " THEN 1 ELSE 0 END AS is_due, CASE WHEN {$late} THEN 1 ELSE 0 END AS is_late,
			COUNT(*) AS n, SUM( CASE WHEN sent_at > 0 THEN 1 ELSE 0 END ) AS sent, SUM( CASE WHEN sent_at > 0 AND grade >= 0 THEN 1 ELSE 0 END ) AS sure FROM " . self::table() . ' GROUP BY kind, has_lines, want, is_gone, is_due, is_late' );
		if ( null === $r ) {
			return $out;
		}
		$out = array_merge( $out, array_fill_keys( $own, 0 ) );
		foreach ( $r as $x ) {
			$n    = (int) $x['n'];
			$sent = (int) $x['sent'];
			$est  = 'e' === $x['kind'];
			$out[ $est ? 'sent_est' : 'sent_inv' ] += $sent;
			$out['sent_lines'] += $est && 1 === (int) $x['has_lines'] ? $sent : 0;
			$out['marks']      += $est && 1 === (int) $x['is_due'] ? $n : 0;
			$out['held']       += (int) $x['sure'];
			$out['waiting']    += in_array( (int) $x['want'], array( 1, 2 ), true ) ? $n : 0;
			$out['late']       += 1 === (int) $x['is_late'] ? $n : 0;
			$out['ids']        += 1 === (int) $x['is_late'] && $est && 1 === (int) $x['want'] ? $n : 0;
			$out['gone']       += 1 === (int) $x['is_gone'] ? $n : 0;
			$out['aside']      += 3 === (int) $x['want'] && 1 !== (int) $x['is_gone'] ? $n : 0;
		}
		return $out;
	}

	/** What the store says it has: { inv, est, est_lines }. */
	private static function there( array $by ): array {
		$out = array( 'inv' => 0, 'est' => 0, 'est_lines' => 0 );
		foreach ( array_filter( $by, 'is_array' ) as $x ) {
			$n   = (int) ( $x['n'] ?? 0 );
			$est = 'invoice' !== ( $x['kind'] ?? '' );
			$out[ $est ? 'est' : 'inv' ] += $n;
			$out['est_lines']            += $est && ! empty( $x['has_lines'] ) ? $n : 0;
		}
		return $out;
	}

	/** The job looks at itself: since when is it not up to date (kept in its state), and the note after a day of it. While all is well once an hour ($now: this run did not go well). */
	private static function look( bool $now ): void {
		if ( ( ! $now && 0 === self::$st['bad'] && self::now() - self::$st['looked'] < HOUR_IN_SECONDS ) || 'on' !== self::mode_now() ) {
			return;
		}
		self::$st['looked'] = self::now();
		$f                  = self::facts( self::$st, self::key_opt(), self::counts() );
		self::$st['bad']    = in_array( $f['line'], array( 'late', 'stuck' ), true ) ? ( self::$st['bad'] > 0 ? self::$st['bad'] : self::now() ) : 0;
		self::tell( self::$st['bad'] );
	}

	/** The administrators' note: there once it has not been up to date for a day, gone when it is again. */
	private static function tell( int $since ): void {
		ZEST_Desk_Catchup::history_note( 'history_late', $since > 0 && self::now() - $since > DAY_IN_SECONDS ? sprintf( self::words( 'note_late' ), self::when( $since ) ) : '' );
	}

	/* ─────────────────────────── the panel ─────────────────────────── */

	/** Must a person type the check code of their own copy of the key before On? Not again for the key and the site they checked. */
	private static function needs_code(): bool {
		$k = self::key_opt();
		return '' === $k['kid'] || self::kid() !== $k['kid'] || self::home() !== $k['home'];
	}

	/** May those who see every older document open, and send again, estimates made in the billing system itself? */
	public static function resend_on(): bool {
		return 'on' === (string) get_option( self::RESEND, 'off' );
	}

	/**
	 * What the Admin screen draws, every sentence in words; null where there is nothing to keep a history of. Off: the switch alone,
	 * nothing read and nothing asked. $ask false: the store gave no answer a moment ago, so it is not asked again.
	 */
	public static function panel( bool $ask = true ): ?array {
		global $wpdb;
		if ( ! self::possible() ) {
			return null;
		}
		$m    = self::mode();
		$k    = self::key_opt();
		$name = ZEST_Desk::billing_name();
		$out  = array(
			'mode'      => $m,
			'ever'      => '' !== $k['kid'],
			'need_code' => self::needs_code(),
			'good'      => false,
			/* translators: %s: the billing system's name */
			'title'     => sprintf( __( 'History of %s', 'zorderz' ), $name ),
			/* translators: %s: the billing system's name */
			'about'     => sprintf( __( 'A sealed copy of the estimates and invoices in %s, kept in a store of its own in case this site\'s own copies are lost.', 'zorderz' ), $name ),
			'say'       => '' !== $k['kid'] ? __( 'Off: nothing new is copied. What was copied before is still in the store.', 'zorderz' ) : __( 'Off: nothing is copied.', 'zorderz' ),
			'notes'     => array(),
			'table'     => null,
			'small'     => array(),
			'resend'    => self::resend_on(),
			'words'     => self::panel_words( $name ),
		);
		if ( 'off' === $m ) {
			return $out;
		}
		$had = $wpdb->suppress_errors( true );
		try {
			$st   = self::state( true );
			$here = self::counts();
			$r    = $ask ? ZEST_Docs_Gate::call( 'hist.stats', array(), 5 ) : array();
			$ok   = ! empty( $r['ok'] ) && is_array( $r['result'] );
			if ( $ok && in_array( $st['wait']['why'], array( 'gateway', 'nodb', 'refused' ), true ) ) {
				$st['wait']['why'] = '';   // it answers now; the job goes on at its next try
			}
			if ( 'on' === $m ) {
				$f    = self::facts( $st, $k, $here, $ok && self::other_store( $r['result'], $st, $here['held'] ) );
				$late = in_array( $f['line'], array( 'late', 'stuck' ), true );
				$out  = array( 'good' => ! $late, 'say' => self::line_words( $f, $st, $here ), 'notes' => array_map( array( __CLASS__, 'note_words' ), $f['notes'] ) ) + $out;
				// the job says it itself while it runs; when it does not, whoever opens this screen does
				$from = self::last_run( $st, $k );
				$bad  = $st['bad'] > 0 ? $st['bad'] : ( self::now() - $from > self::STOPPED_S ? $from : 0 );
				self::tell( $late ? $bad : 0 );
			} else {
				$out['say'] = '' !== $k['why'] ? self::words( 'why_' . $k['why'] ) : __( 'Paused: changes are noted here and copied when it is on again.', 'zorderz' );
			}
			return self::with_table( $out, $here, $ok && is_array( $r['result']['by'] ?? null ) ? self::there( $r['result']['by'] ) : null );
		} finally {
			$wpdb->suppress_errors( $had );
		}
	}

	/** The words of the screen that stand still. */
	private static function panel_words( string $name ): array {
		return array(
			'modes'     => array( array( 'off', __( 'Off', 'zorderz' ) ), array( 'on', __( 'On', 'zorderz' ) ), array( 'paused', __( 'Paused', 'zorderz' ) ) ),
			'ask'       => self::words( 'need_code' ),
			'code'      => __( 'Check code', 'zorderz' ),
			'go'        => __( 'Check and turn on', 'zorderz' ),
			'on'        => __( 'The history is on. The first copy takes a few hours.', 'zorderz' ),
			'on_again'  => __( 'The history is on again.', 'zorderz' ),
			'off_ask'   => __( 'Turn it off? What is in the store stays. Changes from now on are not copied.', 'zorderz' ),
			'off_yes'   => __( 'Turn off', 'zorderz' ),
			'again'     => __( 'Check everything again', 'zorderz' ),
			'again_ask' => __( 'Compare every document with the store again? Nothing is deleted. It takes a few hours.', 'zorderz' ),
			/* translators: %s: the billing system's name */
			'resend'    => sprintf( __( 'Open and send again estimates made in %s itself', 'zorderz' ), $name ),
			'resend_about' => __( 'For the owner, administrators, and the office, on the Earlier tab, while the history is on. Off: they stay a line in the list, as before.', 'zorderz' ),
			'resend_on' => __( 'Allowed', 'zorderz' ),
			'resend_off' => __( 'Not allowed', 'zorderz' ),
			'allow'     => __( 'Allow', 'zorderz' ),
			'forbid'    => __( 'Do not allow', 'zorderz' ),
			/* translators: %s: the billing system's name */
			'look'      => sprintf( __( 'Look up a number of %s', 'zorderz' ), $name ),
			'kinds'     => array( array( 'estimate', __( 'Estimate', 'zorderz' ) ), array( 'invoice', __( 'Invoice', 'zorderz' ) ) ),
			'look_go'   => __( 'Look up', 'zorderz' ),
			'summary'   => __( 'Only a summary is kept: no lines.', 'zorderz' ),
		);
	}

	/** The one sentence on how it stands. */
	private static function line_words( array $f, array $st, array $here ): string {
		$full = self::when( (int) $st['full_at'] );
		switch ( $f['line'] ) {
			case 'done':
				/* translators: %s: a time */
				return sprintf( __( 'On: every estimate and invoice is copied. Last full check: %s. New changes follow within an hour or two.', 'zorderz' ), $full );
			case 'done_estimates':
				/* translators: %s: a time */
				return sprintf( __( 'On: every estimate is copied. Last full check: %s. New changes follow within an hour or two.', 'zorderz' ), $full );
			case 'late':
				/* translators: %s: a time */
				return sprintf( __( 'On, but not up to date. Last full check: %s.', 'zorderz' ), $full );
			case 'part':
				return __( 'On: copied, except the lines of some older estimates.', 'zorderz' );
			case 'again':
				/* translators: %s: a time */
				return sprintf( __( 'On: checking everything again since %s.', 'zorderz' ), self::when( (int) $f['since'] ) );
		}
		$of  = static function ( $n, $all ): string {
			return self::count_words( null === $n ? null : ( null === $all ? (int) $n : min( (int) $n, (int) $all ) ) );
		};
		$say = array( 'stuck' === $f['line'] ? __( 'On, but the first copy is held up.', 'zorderz' ) : __( 'On: copying.', 'zorderz' ) );
		if ( null !== $here['inv'] ) {
			/* translators: 1: how many are copied, 2: of how many */
			$say[] = sprintf( __( 'Invoices: %1$s of %2$s.', 'zorderz' ), $of( $here['sent_inv'], $here['inv'] ), self::count_words( $here['inv'] ) );
		}
		/* translators: 1: how many are copied, 2: of how many, 3: how many of them with their lines */
		$say[] = sprintf( __( 'Estimates: %1$s of %2$s, %3$s with their lines.', 'zorderz' ), $of( $here['sent_est'], $here['est'] ), self::count_words( $here['est'] ), $of( $here['sent_lines'], $here['est'] ) );
		return implode( ' ', $say );
	}

	/** One reason: [ code, a number or null, a time or 0 ]. */
	private static function note_words( array $n ): string {
		list( $code, $num, $at ) = $n;
		$count = self::count_words( $num );
		if ( 'marks' === $code ) {
			/* translators: 1: a number of estimates, 2: the billing system's name */
			return sprintf( _n( '%1$s estimate waits: %2$s cannot be read just now.', '%1$s estimates wait: %2$s cannot be read just now.', (int) $num, 'zorderz' ), $count, ZEST_Desk::billing_name() );
		}
		if ( 'ids' === $code ) {
			/* translators: 1: a number of estimates, 2: how many a day */
			return sprintf( _n( '%1$s estimate is still to be read one at a time, at most %2$d a day. This goes on by itself.', '%1$s estimates are still to be read one at a time, at most %2$d a day. This goes on by itself.', (int) $num, 'zorderz' ), $count, self::ID_DAY );
		}
		$w = self::words( $code );
		return false === strpos( $w, '%s' ) ? $w : sprintf( $w, self::when( (int) $at ) );
	}

	/** Here, and in the store; and what was set aside or is not given any more. */
	private static function with_table( array $out, array $here, ?array $there ): array {
		$row          = static function ( string $label, $a, $b ): array {
			return array( $label, '' === $a ? '' : self::count_words( $a ), '' === $b ? '' : self::count_words( $b ) );
		};
		$out['table'] = array(
			'heads' => array( __( 'On this site', 'zorderz' ), __( 'In the store', 'zorderz' ) ),
			'rows'  => array(
				$row( __( 'Invoices', 'zorderz' ), $here['inv'], $there['inv'] ?? null ),
				$row( __( 'Estimates', 'zorderz' ), $here['est'], $there['est'] ?? null ),
				$row( __( 'Estimates with all their lines', 'zorderz' ), '', $there['est_lines'] ?? null ),
				$row( __( 'Waiting to go', 'zorderz' ), $here['waiting'], '' ),
				$row( __( 'Set aside', 'zorderz' ), $here['aside'], '' ),
			),
		);
		if ( null === $there ) {
			$out['small'][] = __( 'The store\'s counts could not be read just now.', 'zorderz' );
		}
		if ( (int) $here['aside'] > 0 ) {
			/* translators: %s: how many */
			$out['notes'][] = sprintf( _n( '%s could not be copied, or not in its newest version, and was set aside. The site\'s error log names it.', '%s could not be copied, or not in their newest version, and were set aside. The site\'s error log names them.', (int) $here['aside'], 'zorderz' ), self::count_words( $here['aside'] ) );
		}
		if ( (int) $here['gone'] > 0 ) {
			/* translators: 1: a number of estimates, 2: the billing system's name */
			$out['small'][] = sprintf( _n( '%1$s estimate can no longer be read in %2$s (deleted there, or turned into an invoice). What this site had of it is copied.', '%1$s estimates can no longer be read in %2$s (deleted there, or turned into an invoice). What this site had of them is copied, for some only a summary.', (int) $here['gone'], 'zorderz' ), self::count_words( $here['gone'] ), ZEST_Desk::billing_name() );
		}
		return $out;
	}

	/**
	 * An administrator's press: on (with the check code of their own copy of the key, when it was not checked for this key and this
	 * site), paused, off, again. null when it was done; else { code, message }, and nothing was changed.
	 */
	public static function press( int $uid, string $what, string $code = '' ): ?array {
		global $wpdb;
		$no = static function ( string $c, string $key ): array {
			return array( 'code' => $c, 'message' => self::words( $key ) );
		};
		if ( 'off' === $what ) {
			$had = $wpdb->suppress_errors( true );
			self::set_mode( 'off' );
			self::empty_box();
			$wpdb->suppress_errors( $had );
			self::tell( 0 );
			self::log( 'switched off by user ' . $uid );
			return null;
		}
		$k = self::key_opt();
		if ( 'again' === $what ) {
			if ( 'on' === self::mode() ) {
				update_option( self::KEY, array( 'again' => max( self::now(), (int) $k['again'] + 1 ) ) + $k, true );
				self::log( 'everything is to be compared again, by user ' . $uid );
			}
			return null;
		}
		if ( ! in_array( $what, array( 'on', 'paused' ), true ) ) {
			return null;
		}
		if ( ! ZEST_Docs_Gate::configured() ) {
			return array( 'code' => 'not_configured', 'message' => ZEST_Docs_Gate::message_for( 'not_configured' ) );
		}
		if ( 'on' === $what && self::site_copy() ) {
			return $no( 'history_site_copy', 'site_copy' );
		}
		if ( ! self::possible() ) {
			return $no( 'history_cannot', 'cannot' );
		}
		if ( self::needs_code() ) {
			if ( '' === trim( $code ) ) {
				return $no( 'history_need_code', 'need_code' );
			}
			$typed = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]+/', '', $code ) );
			if ( 1 !== preg_match( '/^[0-9A-F]{12}\z/', $typed ) ) {
				return $no( 'history_not_code', 'not_code' );
			}
			$right = ZEST_Docs_Gate::key_code();
			if ( '' === $right || ! hash_equals( $right, $typed ) ) {
				self::log( 'the code typed by user ' . $uid . ' is not this key\'s' );
				return $no( 'history_wrong', 'wrong' );
			}
			if ( '' !== $k['kid'] && $k['kid'] !== self::kid() ) {
				$k['again'] = max( self::now(), (int) $k['again'] + 1 );   // another key: everything is locked and sent again
				$k['gone']  = $k['again'];
			}
			$k = array( 'kid' => self::kid(), 'home' => self::home(), 'who' => $uid, 'when' => self::now() ) + $k;
		}
		$had  = $wpdb->suppress_errors( true );
		$made = self::ensure_table();
		$wpdb->suppress_errors( $had );
		if ( '' === $made ) {
			return $no( 'history_no_table', 'no_table' );
		}
		$k['why'] = '';
		$k['on']  = 'on' === $what ? self::now() : $k['on'];
		update_option( self::KEY, $k, true );
		self::set_mode( $what );
		ZEST_Desk_Catchup::history_note( 'history_paused', '' );
		self::tell( 0 );
		self::log( 'switched ' . $what . ' by user ' . $uid );
		return null;
	}

	/* ─────────────────────────── the look-up ─────────────────────────── */

	/** What stands above a document out of the sealed copy ($d: ZEST_History_Body::as_doc()): whose word it is, its status then, and when it was copied. */
	public static function from_words( array $d ): string {
		$names = array(
			'draft'    => __( 'Draft', 'zorderz' ),
			'sent'     => __( 'Sent', 'zorderz' ),
			'viewed'   => __( 'Viewed', 'zorderz' ),
			'replied'  => __( 'Replied', 'zorderz' ),
			'accepted' => __( 'Accepted', 'zorderz' ),
			'invoiced' => __( 'Invoiced', 'zorderz' ),
			'partial'  => __( 'Partly paid', 'zorderz' ),
			'paid'     => __( 'Paid', 'zorderz' ),
			'autopaid' => __( 'Paid', 'zorderz' ),
			'overdue'  => __( 'Overdue', 'zorderz' ),
			'disputed' => __( 'Disputed', 'zorderz' ),
		);
		$word  = (string) $d['status'];
		$word  = '' === $word ? __( 'not known', 'zorderz' ) : ( $names[ $word ] ?? ucfirst( $word ) );
		if ( 1 === (int) $d['vis_state'] ) {
			/* translators: %s: a status */
			$word = sprintf( __( '%s, deleted', 'zorderz' ), $word );
		} elseif ( 2 === (int) $d['vis_state'] ) {
			/* translators: %s: a status */
			$word = sprintf( __( '%s, archived', 'zorderz' ), $word );
		}
		$when = self::when( (int) strtotime( (string) $d['as_of'] ) );
		return ! empty( $d['lines_ok'] ) && ZEST_History_Body::ROW === (int) $d['grade']
			/* translators: 1: a status, 2: a time */
			? sprintf( __( 'From the sealed copy, as this app had it (the billing system\'s own was not read). Status then: %1$s. Copied %2$s.', 'zorderz' ), $word, $when )
			/* translators: 1: a status, 2: a time */
			: sprintf( __( 'From the sealed copy. Its status in the billing system then: %1$s. Copied %2$s.', 'zorderz' ), $word, $when );
	}

	/**
	 * One document out of the sealed copy, by its number in the billing system: only one this person may see by the Earlier tab's own
	 * rule. A number that is not there and one that may not be seen get the same words, and the same looks are made for both.
	 *
	 * @return array { code, message } | { pick: [ { fb_id, number, name, issued, total } ] } | { row, body }
	 */
	public static function look_up( int $uid, string $kind, string $number, string $id ): array {
		$kind   = 'invoice' === $kind ? 'invoice' : 'estimate';
		$number = trim( (string) preg_replace( '/^\s*#\s*/', '', $number ) );
		$key    = ZEST_History_Body::number_key( $number );
		if ( '' === $key ) {
			return array( 'code' => 'history_number', 'message' => self::words( 'number' ) );
		}
		$none = array( 'code' => 'not_found', 'message' => sprintf( self::words( 'none_' . $kind ), $number ) );
		if ( '' === self::key_opt()['kid'] ) {
			return $none;
		}
		$r = ZEST_Docs_Gate::call( 'hist.find', array( 'kind' => $kind, 'number_key' => $key ), 8 );
		if ( empty( $r['ok'] ) ) {
			return self::refused( $r );
		}
		$found = array();
		foreach ( is_array( $r['result']['rows'] ?? null ) ? $r['result']['rows'] : array() as $x ) {
			if ( is_array( $x ) && $kind === ( $x['kind'] ?? '' ) && ZEST_Desk::fb_id_ok( $x['fb_id'] ?? '' ) ) {
				$found[ 'k' . $x['fb_id'] ] = $x;
			}
		}
		$mine   = array();
		$unread = false;
		foreach ( $found ? $found : array( array( 'fb_id' => '1' ) ) as $x ) {   // none there: the same look, so the time it takes says nothing either
			$see    = 'invoice' === $kind ? ZEST_Desk_Old::may_see_invoice( $uid, (string) $x['fb_id'] ) : ZEST_Desk_Old::may_see_estimate( $uid, (string) $x['fb_id'] );
			$unread = $unread || null === $see;
			if ( true === $see && $found && in_array( $id, array( '', (string) $x['fb_id'] ), true ) ) {
				$mine[] = $x;
			}
		}
		if ( $unread ) {
			return array( 'code' => 'read_failed', 'message' => self::words( 'unread' ) );
		}
		if ( count( $mine ) > 1 ) {
			return array( 'pick' => array_map( static function ( $x ) {
				$l = (array) ZEST_Docs_Gate::unseal( (string) ( $x['label'] ?? '' ) );
				return array( 'fb_id' => (string) $x['fb_id'], 'number' => (string) ( $l['number'] ?? '' ), 'name' => (string) ( $l['name'] ?? '' ), 'issued' => (string) ( $x['issued'] ?? '' ), 'total' => ZEST_Docs_Gate::money( (int) ( $x['total_cents'] ?? 0 ) ) );
			}, $mine ) );
		}
		$got = $mine ? self::open_one( $uid, $kind, (string) $mine[0]['fb_id'] ) : $none;
		return 'not_found' === ( $got['code'] ?? '' ) ? $none : $got;
	}

	/** One document from the store, opened: { row, body }, or { code, message } (not_found: the store has none). Who may see it was asked before. */
	private static function open_one( int $uid, string $kind, string $id ): array {
		$r = ZEST_Docs_Gate::call( 'hist.get', array( 'kind' => $kind, 'fb_id' => $id, 'who' => $uid ) );
		if ( empty( $r['ok'] ) ) {
			return 'not_found' === ( $r['error'] ?? '' ) ? array( 'code' => 'not_found', 'message' => '' ) : self::refused( $r );
		}
		$b = ZEST_Docs_Gate::unseal( (string) ( $r['result']['body'] ?? '' ) );
		return ZEST_History_Body::is_body( $b, $kind, $id ) ? array( 'row' => (array) ( $r['result']['row'] ?? array() ), 'body' => $b ) : array( 'code' => 'history_locked', 'message' => self::words( 'locked' ) );
	}

	private static function refused( array $r ): array {
		$err = (string) ( $r['error'] ?? 'error' );
		$own = array( 'unknown_op' => 'gateway', 'history_not_configured' => 'nodb' );
		return array( 'code' => $err, 'message' => isset( $own[ $err ] ) ? self::words( $own[ $err ] ) : (string) ( $r['message'] ?? ZEST_Docs_Gate::message_for( $err ) ) );
	}

	/* ─────────────────────────── estimates made in the billing system itself, for the Earlier tab ─────────────────────────── */

	/** Can they be opened from here: allowed, and the history on (not paused), on the site and with the key it was checked for? */
	public static function opens(): bool {
		return self::resend_on() && self::keeps();
	}

	/** The same without the permission: for one that is on the desk already. */
	public static function keeps(): bool {
		return 'on' === self::mode() && '' === self::trouble();
	}

	/**
	 * Of these estimates, those the store has whole (the billing system's own document with its lines, by the store's own word): id =>
	 * { want, why }. want 1 or 2: a newer version is on its way there; 3: its newest could not be copied (why). null when it could not
	 * be read. (Grade -1: everything is being compared again; the store has it all the same.)
	 */
	public static function whole( array $ids ): ?array {
		global $wpdb;
		if ( ! $ids || ! self::keeps() ) {
			return array();
		}
		$had   = $wpdb->suppress_errors( true );
		$known = self::known( 'e', $ids );
		$wpdb->suppress_errors( $had );
		if ( null === $known ) {
			return null;
		}
		$out = array();
		foreach ( $known as $id => $r ) {
			if ( $r['sent_at'] > 0 && 1 === $r['has_lines'] && ( $r['grade'] >= ZEST_History_Body::SENT || -1 === $r['grade'] ) ) {
				$out[ $id ] = array( 'want' => $r['want'], 'why' => $r['why'] );
			}
		}
		return $out;
	}

	/** One of them as an older document (ZEST_History_Body::as_doc()), read from the store once a request; { code, message } when it cannot be (not_found: not there, or not whole). */
	public static function whole_doc( int $uid, string $id ): array {
		if ( ! isset( self::$docs[ $id ] ) ) {
			$r = self::open_one( $uid, 'estimate', $id );
			if ( isset( $r['body'] ) ) {
				$d = ZEST_History_Body::as_doc( $r['body'] );
				$r = $d['grade'] >= ZEST_History_Body::SENT && $d['lines_ok'] ? $d : array( 'code' => 'not_found', 'message' => '' );
			}
			self::$docs[ $id ] = $r;
		}
		return self::$docs[ $id ];
	}
}
