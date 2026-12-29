<?php
/**
 * ZJOB_Practice — a made-up job to try things on: the opened job, its photos, the questions at the finish, and the
 * "Show code" buttons. In Settings → Zorderz Jobs, for administrators.
 *
 * Make writes one job for the person who pressed, with a made-up customer and made-up gate and lockbox codes, which are
 * sealed on the way in like real ones. It has no estimate, so no Project is made of it, and nothing is sent: not to the
 * CRM (ZJOB_AJAX::create() does that for a job from the form, this does not), not to the billing system, not to the
 * calendar, and nobody is told, since the person who made it is the one who does it. Its name has the word "Test" in it,
 * which is how the rest of Zorderz knows test work (ZJOB_Jobs::is_test_name()).
 *
 * Remove deletes the jobs that Make wrote, by the ids kept in the option zjob_practice, and what hangs on them: their notes,
 * their history, their links to photos, and their codes. One that was renamed since is no longer ours to delete, nor is one
 * that was put on a Project; a scheduled one is taken off the calendar first, and stays when that fails. Photos stay in the
 * photo library, and the record of who opened a code stays too.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Practice {

	/** [ { job, by, at (UTC), name } ] */
	const OPTION = 'zjob_practice';

	/** Kept while one is being made, so that a second press makes no second job. */
	const LOCK = 'zjob_practice_lock';

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'maybe_do' ) );
		add_action( 'zjob_settings_after', array( __CLASS__, 'render' ), 30 );
	}

	/** An administrator; never the shared device or an account in Privacy View. */
	public static function may( int $uid ): bool {
		return $uid > 0 && user_can( $uid, ZJOB_Admin::CAP )
			&& class_exists( 'ZDZ_Hierarchy' ) && ! ZDZ_Hierarchy::is_kiosk( $uid )
			&& ! ZJOB_Privacy_View::on() && ! ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) );
	}

	/** The practice jobs made here that are still known, oldest first. */
	public static function made(): array {
		$v = get_option( self::OPTION, array() );
		return array_values( array_filter( is_array( $v ) ? $v : array(), static function ( $r ) {
			return is_array( $r ) && (int) ( $r['job'] ?? 0 ) > 0;
		} ) );
	}

	/** The one this person has: its id, or 0. */
	public static function of( int $uid ): int {
		foreach ( self::made() as $r ) {
			if ( (int) $r['by'] === $uid && ZJOB_Jobs::get( (int) $r['job'] ) ) {
				return (int) $r['job'];
			}
		}
		return 0;
	}

	/** What the job says. Every word and number is made up. */
	private static function data( int $uid ): array {
		$kinds = array_diff( array_keys( zjob_components() ), array( 'other' ) );
		return array(
			'component'        => (string) ( reset( $kinds ) ?: 'other' ),
			/* translators: %s: a day and a time, such as "Sun Dec 27, 4 PM". Keep a word "test" that stands by itself in it. */
			'customer_name'    => self::named( sprintf( __( 'Test customer (practice, %s)', 'zorderz' ), wp_date( 'D M j, g:i A' ) ) ),
			'assigned_user_id' => $uid,
			'qty'              => 2,
			'customer_address' => '100 Practice Way, Springfield',
			'customer_phone'   => '555-0100',
			/* translators: the four digits are a made-up code; keep the words "gate code" and "lockbox code" as people write them. */
			'access_notes'     => __( "Gate code 5050.\nLockbox code 7719, on the side gate.\nThe dog is friendly.", 'zorderz' ),
			'notes'            => __( 'A practice job. Open it, take a photo, write a note, and finish it: nobody else is told, and nothing is sent.', 'zorderz' ),
		);
	}

	/** A translation without the word that marks a test gets it. */
	private static function named( string $name ): string {
		return ZJOB_Jobs::is_test_name( $name ) ? $name : 'Test: ' . $name;
	}

	/**
	 * Make one for this person.
	 *
	 * @return array{ok:bool,job:int,words:string}
	 */
	public static function make( int $uid ): array {
		$no = static function ( string $words ): array {
			return array( 'ok' => false, 'job' => 0, 'words' => $words );
		};
		if ( ! self::may( $uid ) ) {
			return $no( __( 'Only an administrator can do that.', 'zorderz' ) );
		}
		$lock = (int) get_option( self::LOCK, 0 );
		if ( $lock > 0 && $lock < time() - 60 ) {
			delete_option( self::LOCK ); // whatever was making one has stopped
		}
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			return $no( __( 'A practice job is being made. Look again in a moment.', 'zorderz' ) );
		}
		try {
			if ( self::of( $uid ) > 0 ) {
				return $no( __( 'You have a practice job already. Remove it first to start again.', 'zorderz' ) );
			}
			$data = self::data( $uid );
			$id   = ZJOB_Jobs::create( $data, $uid );
			if ( $id <= 0 ) {
				return $no( __( 'The practice job could not be saved. Try again.', 'zorderz' ) );
			}
			update_option( self::OPTION, array_merge( self::made(), array( array( 'job' => $id, 'by' => $uid, 'at' => gmdate( 'Y-m-d H:i:s' ), 'name' => (string) ( ZJOB_Jobs::get( $id )['customer_name'] ?? $data['customer_name'] ) ) ) ), false );
			/* translators: the four digits are a made-up code; keep the words "door code" as people write them. */
			ZJOB_Notes::add( $id, $uid, __( 'Door code 2468. It is new since last week.', 'zorderz' ) );
			return array( 'ok' => true, 'job' => $id, 'words' => __( 'Your practice job is ready. It is in Jobs, under Present.', 'zorderz' ) );
		} finally {
			delete_option( self::LOCK );
		}
	}

	/**
	 * Delete the practice jobs, and only what belongs to them.
	 *
	 * @return array{ok:bool,removed:int,kept:int,held:int,words:string} kept: renamed since, or on a Project now; held: still on the calendar
	 */
	public static function remove( int $uid ): array {
		global $wpdb;
		$out = array( 'ok' => false, 'removed' => 0, 'kept' => 0, 'held' => 0, 'words' => __( 'Only an administrator can do that.', 'zorderz' ) );
		if ( ! self::may( $uid ) ) {
			return $out;
		}
		$gone = array();
		foreach ( self::made() as $rec ) {
			$id  = (int) $rec['job'];
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZJOB_DB::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; the id is a placeholder.
			if ( ! is_array( $row ) ) {
				if ( '' === (string) $wpdb->last_error ) {
					$gone[] = $id; // not there any more: nothing to delete
				}
				continue;
			}
			if ( (string) $row['customer_name'] !== (string) ( $rec['name'] ?? '' ) || self::on_project( $id ) ) {
				$out['kept']++;
				continue;
			}
			if ( (int) $row['scheduled_appt_id'] > 0 && empty( ZJOB_Jobs::clear_schedule( $id, $uid )['ok'] ) && self::visit_there( (int) $row['scheduled_appt_id'] ) ) {
				$out['held']++;
				continue;
			}
			self::delete( $id );
			$gone[] = $id;
			$out['removed']++;
		}
		// Read again: one made while this ran stays known.
		update_option( self::OPTION, array_values( array_filter( self::made(), static function ( $r ) use ( $gone ) {
			return ! in_array( (int) $r['job'], $gone, true );
		} ) ), false );
		/* translators: %d: how many jobs */
		$words = array( sprintf( _n( '%d practice job removed.', '%d practice jobs removed.', $out['removed'], 'zorderz' ), $out['removed'] ) );
		if ( $out['kept'] > 0 ) {
			/* translators: %d: how many jobs */
			$words[] = sprintf( _n( '%d was renamed or put on a project since, so it stays.', '%d were renamed or put on a project since, so they stay.', $out['kept'], 'zorderz' ), $out['kept'] );
		}
		if ( $out['held'] > 0 ) {
			/* translators: %d: how many jobs */
			$words[] = sprintf( _n( '%d is still on the calendar and could not be taken off, so it stays. Clear its time in Jobs, then remove it again.', '%d are still on the calendar and could not be taken off, so they stay. Clear their times in Jobs, then remove them again.', $out['held'], 'zorderz' ), $out['held'] );
		}
		$out['ok']    = true;
		$out['words'] = implode( ' ', $words );
		return $out;
	}

	/** Did somebody put this job on a Project? When that cannot be told, yes: then it is not deleted. */
	private static function on_project( int $id ): bool {
		try {
			$of = class_exists( 'Zjob_Project' ) ? Zjob_Project::of_jobs( array( $id ) ) : array();
			return null === $of || '' !== (string) ( $of[ $id ] ?? '' );
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	/** Is the visit still on the calendar? An appointment somebody deleted there holds nothing up. */
	private static function visit_there( int $appt ): bool {
		$rows = ZJOB_Visits::rows( array( $appt ) );
		return null === $rows || isset( $rows[ $appt ] );
	}

	/** One job and everything that hangs on it. */
	private static function delete( int $id ): void {
		global $wpdb;
		foreach ( array( ZJOB_Notes::table(), ZJOB_Events::table(), ZJOB_Media::table() ) as $t ) {
			$wpdb->delete( $t, array( 'job_id' => $id ), array( '%d' ) );
		}
		if ( class_exists( 'ZDZ_Sealed' ) && method_exists( 'ZDZ_Sealed', 't_sealed' ) ) {
			$wpdb->delete( ZDZ_Sealed::t_sealed(), array( 'scope_type' => 'job', 'scope_id' => (string) $id ), array( '%s', '%s' ) );
		}
		$wpdb->delete( ZJOB_DB::table(), array( 'id' => $id ), array( '%d' ) );
	}

	/** Make or Remove, then back to the page: reading it again makes nothing twice. */
	public static function maybe_do(): void {
		if ( empty( $_POST['zjob_practice'] ) ) {
			return;
		}
		$uid = (int) get_current_user_id();
		if ( ! self::may( $uid ) ) {
			wp_die( esc_html__( 'Only an administrator can do that.', 'zorderz' ) );
		}
		check_admin_referer( 'zjob_practice' );
		$r = 'remove' === sanitize_key( wp_unslash( $_POST['zjob_practice'] ) ) ? self::remove( $uid ) : self::make( $uid );
		add_settings_error( 'zjob', 'practice', $r['words'], $r['ok'] ? 'updated' : 'error' );
		set_transient( 'settings_errors', get_settings_errors(), 30 ); // how WordPress carries them over to the next page
		wp_safe_redirect( add_query_arg( array( 'page' => ZJOB_Admin::SLUG, 'settings-updated' => 'true' ), admin_url( 'options-general.php' ) ) );
		exit;
	}

	public static function render(): void {
		$uid = (int) get_current_user_id();
		if ( ! self::may( $uid ) ) {
			return;
		}
		$made = self::made();
		?>
		<h2 id="zjob-practice"><?php esc_html_e( 'A practice job', 'zorderz' ); ?></h2>
		<p style="max-width:740px"><?php esc_html_e( 'A made-up job of your own to try things on: open it, take photos, write notes, show its codes, set a time, and answer the questions at the finish. Nothing about it goes to the CRM or the billing system, and nobody is told. If you set a time for it, it is on your calendar like any other. Removing it deletes the job with its notes, history, and codes, and takes it off the calendar first; photos you took stay in the photo library.', 'zorderz' ); ?></p>
		<?php if ( $made ) : ?>
		<ul style="list-style:disc;margin-left:20px">
			<?php foreach ( $made as $r ) : ?><li><?php echo esc_html( (string) ( $r['name'] ?? '' ) ); ?></li><?php endforeach; ?>
		</ul>
		<?php endif; ?>
		<form method="post">
			<?php wp_nonce_field( 'zjob_practice' ); ?>
			<p>
				<?php if ( 0 === self::of( $uid ) ) : ?><button type="submit" name="zjob_practice" value="make" class="button"><?php esc_html_e( 'Make a practice job', 'zorderz' ); ?></button><?php endif; ?>
				<?php if ( $made ) : ?><button type="submit" name="zjob_practice" value="remove" class="button"><?php esc_html_e( 'Remove practice jobs', 'zorderz' ); ?></button><?php endif; ?>
			</p>
		</form>
		<?php
	}
}
