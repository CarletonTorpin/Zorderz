<?php
/**
 * ZCC_Copy_Admin: Settings, Commission, Invoice copy.
 *
 * The switch (off, keep it and compare only, keep it and count from it), what the copy holds and whether it can be used
 * now, where the last counts came from, the last checks against the billing system, and, while it is off, a button that
 * deletes what it stored. Words, dates, minutes and how many: never an amount, a customer or an invoice number.
 *
 * Who: an administrator who may see costs, never in Privacy View, on the shared device or while previewing the app as
 * another role (ZCC_Visibility). Every change needs its nonce.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Copy_Admin {

	public static function init(): void {
		add_action( 'admin_post_zcc_copy_switch', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_zcc_copy_forget', array( __CLASS__, 'forget' ) );
	}

	private static function allowed(): bool {
		return current_user_can( 'manage_options' ) && ZCC_Visibility::may_see_costs( get_current_user_id() );
	}

	private static function back( string $msg ): void {
		wp_safe_redirect( add_query_arg( array( 'page' => ZCC_Admin::PAGE, 'tab' => 'copy', 'zcc_msg' => rawurlencode( $msg ) ), admin_url( 'options-general.php' ) ) );
		exit;
	}

	public static function save(): void {
		if ( ! self::allowed() || ! check_admin_referer( 'zcc_copy_switch' ) ) {
			wp_die( 'Forbidden' );
		}
		$want = isset( $_POST['copy'] ) ? sanitize_key( wp_unslash( (string) $_POST['copy'] ) ) : '';
		$res  = ZCC_Invoice_Copy::set_switch( $want );
		self::back( $res['ok'] ? __( 'Saved.', 'zorderz' ) : $res['error'] );
	}

	public static function forget(): void {
		if ( ! self::allowed() || ! check_admin_referer( 'zcc_copy_forget' ) ) {
			wp_die( 'Forbidden' );
		}
		$res = ZCC_Invoice_Copy::forget();
		self::back( $res['ok'] ? __( 'The stored invoices were deleted.', 'zorderz' ) : $res['error'] );
	}

	/* ─────────────────────────── words ─────────────────────────── */

	private static function n( int $n ): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::number( $n ) : (string) $n;
	}

	/** "Jan 1, 2026 to Jan 31, 2026", dates written the business's way; '' when the period is not known. */
	private static function period_words( string $from, string $to ): string {
		if ( '' === $from || '' === $to ) {
			return '';
		}
		$fmt = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_text' ) ? ZDZ_Business_Profile::date_text( 'M j, Y' ) : 'Y-m-d';
		$utc = new \DateTimeZone( 'UTC' );
		/* translators: 1: a date, 2: a date */
		return sprintf( __( '%1$s to %2$s', 'zorderz' ), wp_date( $fmt, strtotime( $from . ' UTC' ), $utc ), wp_date( $fmt, strtotime( $to . ' UTC' ), $utc ) );
	}

	/** What the counts read now, in one sentence. */
	public static function now_words( array $st ): string {
		switch ( $st['may_answer'] ) {
			case '':
				return __( 'Counts come from the copy. A question about the last 7 days still reads the billing system, unless the Chat app read it within the last 15 minutes.', 'zorderz' );
			case 'shadow':
				return __( 'Counts are read from the billing system, and then compared with the copy.', 'zorderz' );
			case 'off':
				return __( 'Counts are read from the billing system. Nothing is kept.', 'zorderz' );
			default:
				return __( 'Counts are read from the billing system until the copy can be used.', 'zorderz' )
					. ( empty( $st['stands_in'] ) ? '' : ' ' . __( 'If that system cannot be read, the chat\'s count of what was sold comes from the copy and says how old it is.', 'zorderz' ) );
		}
	}

	/** Why the copy was not used, or not ready, in a few words. */
	public static function why_words( string $code ): string {
		$words = array(
			'shadow'        => __( 'compare only', 'zorderz' ),
			'untrusted'     => __( 'the copy could not be used', 'zorderz' ),
			'recent'        => __( 'a question about the last few days', 'zorderz' ),
			'error'         => __( 'the copy could not be read', 'zorderz' ),
			'read failed'   => __( 'the copy could not be read', 'zorderz' ),
			'loading'       => __( 'still reading the history', 'zorderz' ),
			'dirty'         => __( 'reading the history again', 'zorderz' ),
			'stale'         => __( 'too old', 'zorderz' ),
			'not caught up' => __( 'not caught up', 'zorderz' ),
			'no analytics'  => __( 'the Chat app is off', 'zorderz' ),
			'no table'      => __( 'not set up', 'zorderz' ),
			'no sealing'    => __( 'codes cannot be sealed', 'zorderz' ),
		);
		return $words[ $code ] ?? $code;
	}

	/** One check's result in words. */
	public static function verdict_words( string $v ): string {
		$words = array(
			'same'            => __( 'The same', 'zorderz' ),
			'differs ids'     => __( 'Other invoices', 'zorderz' ),
			'differs amounts' => __( 'The same invoices, but a detail differs', 'zorderz' ),
			'differs counts'  => __( 'The same invoices, but a count differs', 'zorderz' ),
		);
		if ( isset( $words[ $v ] ) ) {
			return $words[ $v ];
		}
		/* translators: %s: why, a few words */
		return 0 === strpos( $v, 'not trusted ' ) ? sprintf( __( 'Not compared: %s', 'zorderz' ), self::why_words( substr( $v, 12 ) ) ) : '';
	}

	/** Each cause a check can name for a difference, worst first: { its name, what it means }. */
	public static function causes(): array {
		return array(
			'missed'  => array( __( 'Missed by the copy', 'zorderz' ), __( 'It was changed before the copy was up to date, and the copy does not have the change. This is the one to act on: switch the copy off and on again, and it reads the history again.', 'zorderz' ) ),
			'silent'  => array( __( 'Changed with no new time', 'zorderz' ), __( 'The billing system changed it and kept its old time, so the hourly read may not hear of it.', 'zorderz' ) ),
			'status'  => array( __( 'A new status with no new time', 'zorderz' ), __( 'The same, but only the status differs.', 'zorderz' ) ),
			'list'    => array( __( 'Unchanged, but in one list only', 'zorderz' ), __( 'Both sides have the same invoice, and only one of them listed it for this period.', 'zorderz' ) ),
			'unclear' => array( __( 'Not clear', 'zorderz' ), __( 'Its time could not be read, or nothing said why.', 'zorderz' ) ),
			'overdue' => array( __( 'Marked overdue by the date', 'zorderz' ), __( 'The due date passed. Nothing else differs.', 'zorderz' ) ),
			'newer'   => array( __( 'Newer in the billing system', 'zorderz' ), __( 'It was changed after the copy was last up to date. The next hourly read brings it.', 'zorderz' ) ),
			'older'   => array( __( 'Newer in the copy', 'zorderz' ), __( 'The copy got the change while the check ran.', 'zorderz' ) ),
		);
	}

	/** Why one check differed: "Missed by the copy: 1 (40 minutes before it was up to date). Newer in the billing system: 2. The count was the same." */
	public static function why_differs_words( array $row ): string {
		$out = array();
		foreach ( array_intersect_key( self::causes(), $row['why'] ?? array() ) as $k => $w ) {
			$n     = self::n( (int) $row['why'][ $k ] );
			$out[] = 'missed' === $k && null !== ( $row['missed_min'] ?? null )
				/* translators: 1: a cause, 2: how many invoices, 3: a length of time, like "40 minutes" */
				? sprintf( __( '%1$s: %2$s (%3$s before it was up to date).', 'zorderz' ), $w[0], $n, ZCC_Invoice_Copy::ago( 60 * (int) $row['missed_min'] ) )
				/* translators: 1: a cause, 2: how many invoices */
				: sprintf( __( '%1$s: %2$s.', 'zorderz' ), $w[0], $n );
		}
		if ( $out && '' !== ( $row['answer'] ?? '' ) ) {
			$out[] = 'same' === $row['answer'] ? __( 'The count was the same.', 'zorderz' ) : __( 'The count differed.', 'zorderz' );
		}
		return implode( ' ', $out );
	}

	/** "12 the same, 1 differs, 2 not compared", with what was skipped and why they differed, or "None yet." */
	public static function tally_words( array $t ): string {
		$n       = static function ( string $k ) use ( $t ): int { return (int) ( $t['totals'][ $k ] ?? 0 ); };
		$differs = $n( 'differs ids' ) + $n( 'differs amounts' ) + $n( 'differs counts' );
		$skipped = array_sum( array_map( 'intval', $t['skipped'] ) );
		$parts   = array();
		foreach ( array(
			/* translators: %s: a number */
			array( $n( 'same' ), __( '%s the same', 'zorderz' ) ),
			/* translators: %s: a number */
			array( $differs, _n( '%s differs', '%s differ', $differs, 'zorderz' ) ),
			/* translators: %s: a number */
			array( $n( 'not trusted' ), __( '%s not compared, the copy was not ready', 'zorderz' ) ),
			/* translators: %s: a number */
			array( $skipped, __( '%s skipped, so as not to slow the site down', 'zorderz' ) ),
		) as $p ) {
			if ( $p[0] > 0 ) {
				$parts[] = sprintf( $p[1], self::n( $p[0] ) );
			}
		}
		if ( ! $parts ) {
			return __( 'None yet.', 'zorderz' );
		}
		$why = array();
		foreach ( array_intersect_key( self::causes(), $t['why'] ?? array() ) as $k => $w ) {
			$why[] = $w[0] . ': ' . self::n( (int) $t['why'][ $k ] );
		}
		return implode( ', ', $parts ) . '.' . ( $why
			/* translators: %s: causes with how many checks each */
			? ' ' . sprintf( __( 'Why they differed, by the worst cause of each check: %s.', 'zorderz' ), implode( ', ', $why ) ) : '' );
	}

	/** Where the counts came from: "12 from the copy, 3 from the billing system (2: too old, 1: …)". */
	private static function answers_words( array $c ): string {
		if ( $c['copy'] + $c['live'] + $c['stale'] <= 0 ) {
			return __( 'None yet.', 'zorderz' );
		}
		$why = array();
		foreach ( $c['why'] as $code => $n ) {
			$why[] = self::n( (int) $n ) . ': ' . self::why_words( (string) $code );
		}
		/* translators: 1: a number, 2: a number */
		return sprintf( __( '%1$s from the copy, %2$s from the billing system', 'zorderz' ), self::n( $c['copy'] ), self::n( $c['live'] ) ) . ( $why ? ' (' . implode( ', ', $why ) . ')' : '' ) . '.'
			/* translators: %s: a number */
			. ( $c['stale'] > 0 ? ' ' . sprintf( _n( '%s more came from an older copy, with its age, because the billing system could not be read.', '%s more came from an older copy, with its age, because the billing system could not be read.', $c['stale'], 'zorderz' ), self::n( $c['stale'] ) ) : '' );
	}

	/* ─────────────────────────── the tab ─────────────────────────── */

	public static function render(): void {
		if ( ! self::allowed() ) {
			return;
		}
		$st = ZCC_Invoice_Copy::status();
		$ck = ZCC_Copy_Check::status();
		?>
		<h2><?php esc_html_e( 'Invoice copy', 'zorderz' ); ?></h2>
		<p class="description" style="max-width:70em"><?php esc_html_e( 'Commission can keep its own copy of the billing system\'s invoices, so a count over a long period is quick and still answers while that system is down. The copy holds customers\' names, addresses and invoice lines; gate and door codes are taken out before anything is stored. Commission, piece-rate pay, locked months and every screen always read the billing system itself.', 'zorderz' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="zcc_copy_switch"><?php wp_nonce_field( 'zcc_copy_switch' ); ?>
			<fieldset>
				<legend class="screen-reader-text"><?php esc_html_e( 'Invoice copy', 'zorderz' ); ?></legend>
			<?php foreach ( array(
				'off'    => array( __( 'Off', 'zorderz' ), __( 'Nothing is kept. Counts read the billing system.', 'zorderz' ) ),
				'shadow' => array( __( 'Keep it, compare only', 'zorderz' ), __( 'The copy is filled in the background and kept up to date by the Chat app\'s hourly read. Counts still read the billing system, and are checked against the copy. Start here, and look at the checks below for a few days.', 'zorderz' ) ),
				'on'     => array( __( 'Keep it, and count from it', 'zorderz' ), __( 'The counts the chat gives come from the copy while it is up to date, and from the billing system when it is not. While the billing system cannot be read, a count of what was sold may come from a copy up to 14 days old, and says how old it is; pay never does. Surveys can take its list of recently paid invoices from it.', 'zorderz' ) ),
			) as $k => $w ) : ?>
				<p><label><input type="radio" name="copy" value="<?php echo esc_attr( $k ); ?>" <?php checked( $k, $st['switch'] ); ?>> <strong><?php echo esc_html( $w[0] ); ?></strong></label><br><span class="description"><?php echo esc_html( $w[1] ); ?></span></p>
			<?php endforeach; ?>
			</fieldset>
			<?php submit_button( __( 'Save', 'zorderz' ) ); ?>
		</form>
		<?php
		if ( 'off' === $st['switch'] ) {
			self::render_forget( $st );
			return;
		}
		$rows = array(
			array( __( 'Now', 'zorderz' ), self::now_words( $st ) . ( '' !== $st['why_not'] ? ' ' . $st['why_not'] : '' ) ),
			array( __( 'Invoices held', 'zorderz' ), null === $st['rows'] ? __( 'Not known: the copy could not be read.', 'zorderz' ) : self::n( $st['rows'] ) ),
			array( __( 'History', 'zorderz' ), '' !== $st['walking'] ? $st['walking'] : ( $st['history_at'] > 0
				/* translators: %s: a date and time */
				? sprintf( __( 'Read to the end on %s.', 'zorderz' ), ZCC_Invoice_Copy::when( $st['history_at'] ) ) : __( 'Not read yet.', 'zorderz' ) ) ),
			array( __( 'Up to date with the billing system', 'zorderz' ), null === $st['caught_up_at'] ? __( 'Not yet.', 'zorderz' ) : ZCC_Invoice_Copy::when( $st['caught_up_at'] ) ),
			array( __( 'Counts answered', 'zorderz' ), self::answers_words( $ck ) ),
			array( __( 'Live counts checked against the copy', 'zorderz' ), self::tally_words( $ck['shadow'] ) ),
			array( __( 'Counts from the copy checked live', 'zorderz' ), self::tally_words( $ck['recheck'] ) ),
		);
		if ( ! empty( $st['autopaid'] ) ) {
			$rows[] = array( __( 'Paid automatically', 'zorderz' ), sprintf(
				/* translators: %s: a number */
				_n( '%s invoice in the copy was collected from a saved card. It counts as paid, on the day it was paid.', '%s invoices in the copy were collected from a saved card. They count as paid, on the day each was paid.', $st['autopaid'], 'zorderz' ),
				self::n( $st['autopaid'] )
			) );
		}
		?>
		<h3><?php esc_html_e( 'How it is doing', 'zorderz' ); ?></h3>
		<table class="widefat striped zcc-wide-table" style="max-width:70em"><tbody>
			<?php foreach ( $rows as $r ) : ?>
				<tr><th scope="row" style="width:16em"><?php echo esc_html( $r[0] ); ?></th><td><?php echo esc_html( $r[1] ); ?></td></tr>
			<?php endforeach; ?>
		</tbody></table>
		<?php
		$shadow  = ZCC_Copy_Check::rows( 'shadow' );
		$recheck = ZCC_Copy_Check::rows( 'recheck' );
		self::render_checks( __( 'The last live counts, checked against the copy', 'zorderz' ), $shadow );
		self::render_checks( __( 'The last counts from the copy, checked live', 'zorderz' ), $recheck );
		self::render_causes( array_merge( $shadow, $recheck ) );
		?>
		<p class="description" style="max-width:70em"><?php esc_html_e( '"Other invoices" for a period that includes today is usually an invoice made or paid since the Chat app last read the billing system: look at how many minutes later the check ran. "A detail differs" is an amount, a paid date, a status or a line. Notes and addresses are compared too, but no count reads them. A gate or door code that was taken out is never counted as a difference.', 'zorderz' ); ?></p>
		<?php
	}

	private static function render_checks( string $title, array $rows ): void {
		if ( ! $rows ) {
			return;
		}
		$yes = array( 'same' => __( 'Same', 'zorderz' ), 'differs' => __( 'Different', 'zorderz' ), '' => '' );
		?>
		<h3><?php echo esc_html( $title ); ?></h3>
		<table class="widefat striped zcc-wide-table" style="max-width:70em"><thead><tr>
			<th scope="col"><?php esc_html_e( 'When', 'zorderz' ); ?></th><th scope="col"><?php esc_html_e( 'Period', 'zorderz' ); ?></th><th scope="col"><?php esc_html_e( 'Counted by', 'zorderz' ); ?></th><th scope="col"><?php esc_html_e( 'Result', 'zorderz' ); ?></th><th scope="col"><?php esc_html_e( 'Why it differed', 'zorderz' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Order', 'zorderz' ); ?></th><th scope="col"><?php esc_html_e( 'Notes and address', 'zorderz' ); ?></th><th scope="col"><?php esc_html_e( 'Minutes after the last read', 'zorderz' ); ?></th>
		</tr></thead><tbody>
		<?php foreach ( $rows as $r ) : ?>
			<tr>
				<td><?php echo esc_html( ZCC_Invoice_Copy::when( $r['at'] ) ); ?></td>
				<td><?php echo esc_html( self::period_words( $r['from'], $r['to'] ) ); ?></td>
				<td><?php echo esc_html( 'issued' === $r['basis'] ? __( 'Invoice date', 'zorderz' ) : __( 'Paid date', 'zorderz' ) ); ?></td>
				<td><?php echo esc_html( self::verdict_words( $r['verdict'] ) ); ?></td>
				<td><?php echo esc_html( self::why_differs_words( $r ) ); ?></td>
				<td><?php echo esc_html( $yes[ $r['order'] ] ); ?></td>
				<td><?php echo esc_html( $yes[ $r['whole'] ] ); ?></td>
				<td><?php echo esc_html( null === $r['lag_min'] ? '' : self::n( $r['lag_min'] ) ); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody></table>
		<?php
	}

	/** What each cause means, for the causes the lists above name. */
	private static function render_causes( array $rows ): void {
		$named = array();
		foreach ( $rows as $r ) {
			$named += $r['why'] ?? array();
		}
		if ( ! $named ) {
			return;
		}
		?>
		<h3><?php esc_html_e( 'What "Why it differed" means', 'zorderz' ); ?></h3>
		<table class="widefat striped zcc-wide-table" style="max-width:70em"><tbody>
			<?php foreach ( array_intersect_key( self::causes(), $named ) as $w ) : ?>
				<tr><th scope="row" style="width:16em"><?php echo esc_html( $w[0] ); ?></th><td><?php echo esc_html( $w[1] ); ?></td></tr>
			<?php endforeach; ?>
		</tbody></table>
		<p class="description" style="max-width:70em"><?php esc_html_e( 'The number beside a cause is how many invoices had it. Only the first cause is a fault of the copy.', 'zorderz' ); ?></p>
		<?php
	}

	/** While the switch is off: what is still stored, and the button that deletes it. */
	private static function render_forget( array $st ): void {
		if ( empty( $st['rows'] ) ) {
			return;
		}
		?>
		<h3><?php esc_html_e( 'Still stored', 'zorderz' ); ?></h3>
		<p><?php
			/* translators: %s: a number */
			echo esc_html( sprintf( _n( '%s invoice from before is still stored. Nothing reads it.', '%s invoices from before are still stored. Nothing reads them.', $st['rows'], 'zorderz' ), self::n( $st['rows'] ) ) );
		?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Delete the stored invoices? The billing system keeps its own. Switching the copy on again reads them again.', 'zorderz' ) ); ?>');">
			<input type="hidden" name="action" value="zcc_copy_forget"><?php wp_nonce_field( 'zcc_copy_forget' ); ?>
			<button class="button"><?php esc_html_e( 'Delete the stored invoices', 'zorderz' ); ?></button>
		</form>
		<?php
	}
}
