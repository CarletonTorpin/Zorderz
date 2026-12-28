<?php
/**
 * ZPREP_Job_Sizes — the sizes of a customer's job that somebody typed, or read off a photo, in Prep.
 *
 * A job is planned from the measurements written on its CRM lead. A business without a CRM has no lead, and a lead may hold
 * no measurements yet: such a job used to stop at "no measurements". Here whoever works the job types them, or photographs
 * the sheet they are on and compares it (the photo is not kept). They are then the job's measurements for everybody who
 * opens it, until its lead has measurements of its own: those come first, and the page says so.
 *
 * WHERE THEY ARE KEPT. In this table, one row a job. Beside it a note with the same lines goes on the job's Project in the
 * Notes app, where that is there and the person may write on it, so that somebody outside Prep can read them.
 *
 * The note's text is a measurement block as Prep reads one (ZPREP_Notes, ZPREP_Match), so a typed job is held to the same
 * check against billing as any other.
 *
 * TWO PEOPLE. Every save names the version it was made from. When somebody else has saved meanwhile it is refused, and both
 * can look.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Job_Sizes {

	const TABLE    = 'zprep_job_sizes';
	const MAX_ROWS = 200;

	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	public static function migrate(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( self::schema_sql() );
	}

	/** The table, as dbDelta() is handed it. */
	public static function schema_sql(): string {
		global $wpdb;
		$table   = self::table_name();
		$charset = $wpdb->get_charset_collate();
		return "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			job_key VARCHAR(80) NOT NULL DEFAULT '',
			lead_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			source_job VARCHAR(64) NOT NULL DEFAULT '',
			customer VARCHAR(191) NOT NULL DEFAULT '',
			pieces LONGTEXT NULL,
			source VARCHAR(16) NOT NULL DEFAULT '',
			note_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			updated_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY one_job (job_key),
			KEY idx_lead (lead_id)
		) {$charset};";
	}

	/* ================================================================
	 * THE ROWS (pure)
	 * ================================================================ */

	/**
	 * What was typed, cleaned, or why it cannot be kept: { rows, error }. A row has a count and both sizes, or none where its
	 * kind has a standard size.
	 *
	 * @param callable $standard kind => has it a standard size?
	 */
	public static function check( $raw, array $colors, callable $standard ): array {
		$rows = ZPREP_Remakes::normalize_pieces( is_array( $raw ) ? array_slice( $raw, 0, self::MAX_ROWS ) : array(), $colors );
		if ( ! $rows ) {
			return array( 'rows' => array(), 'error' => __( 'Add at least one row (quantity and size).', 'zorderz' ) );
		}
		foreach ( $rows as $i => $r ) {
			$w = '' !== $r['width'];
			$h = '' !== $r['height'];
			if ( $w !== $h || ( ! $w && ! $standard( $r['kind'] ) ) ) {
				/* translators: %d: the number of a row. */
				return array( 'rows' => array(), 'error' => sprintf( __( 'Row %d needs a width and a height.', 'zorderz' ), $i + 1 ) );
			}
		}
		return array( 'rows' => $rows, 'error' => '' );
	}

	/** The rows as measurements the plan is made of. A size left out stays out: the kind's standard size is Prep's to fill in. PURE. */
	public static function measurements( array $rows, string $usual_color ): array {
		return array_map( static function ( $r ) use ( $usual_color ) {
			return array(
				'kind'        => $r['kind'],
				'qty'         => (int) $r['qty'],
				'width_in'    => '' === $r['width'] ? null : (float) $r['width'],
				'height_in'   => '' === $r['height'] ? null : (float) $r['height'],
				'shape'       => $r['shape'],
				'color'       => '' !== $r['color'] ? $r['color'] : $usual_color,
				'side'        => '',
				'source_line' => '',
				'confidence'  => 100,
				'notes'       => $r['notes'],
			);
		}, $rows );
	}

	/**
	 * The rows as a measurement note, the way one stands on a lead: "1. Lamp [12" x 24"] × 2, grey". PURE apart from the names of
	 * the kinds.
	 *
	 * @param int $at when they were written down (unix).
	 */
	public static function note( array $rows, string $customer, string $number, int $at ): string {
		$num   = static function ( $n ): string { return ZPREP_Remakes::num( (float) $n ); };
		$lines = array( __( 'Sizes typed in Prep', 'zorderz' ) );
		if ( '' !== $customer ) {
			$lines[] = 'Customer: ' . $customer;
		}
		if ( '' !== $number ) {
			$lines[] = 'Estimate #: ' . $number;
		}
		$lines[] = 'Note written: ' . gmdate( 'Y-m-d\TH:i:s\Z', $at );
		foreach ( $rows as $i => $r ) {
			$lines[] = ( $i + 1 ) . '. ' . ZPREP_Settings::kind_label( $r['kind'] ) . ( '' !== $r['width'] ? ' [' . $num( $r['width'] ) . '" x ' . $num( $r['height'] ) . '"]' : '' ) . ' × ' . (int) $r['qty'] . ( '' !== $r['color'] ? ', ' . $r['color'] : '' );
			if ( '' !== $r['notes'] ) {
				$lines[] = '   (' . $r['notes'] . ')'; // on a line of its own: a word in it is not the name of the piece
			}
		}
		return implode( "\n", $lines );
	}

	/** One mark for one version of the rows. PURE. */
	public static function version( ?array $row ): string {
		return $row ? sha1( (string) $row['pieces'] . '|' . (string) $row['updated_at'] . '|' . (string) $row['updated_by'] ) : '';
	}

	/* ================================================================
	 * THE RECORD
	 * ================================================================ */

	/** What was typed for this job, or null. A job first met by its number and later by its lead is one job. */
	public static function for_job( int $lead_id, string $source_job ): ?array {
		global $wpdb;
		$key = ZPREP_Cut_State::default_job_key( $lead_id, $source_job );
		if ( '' === $key ) {
			return null;
		}
		$table = self::table_name();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE job_key = %s", $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a class constant; the key is a placeholder.
		if ( ! is_array( $row ) && $lead_id > 0 ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE lead_id = %d AND ( source_job = %s OR source_job = '' OR %s = '' ) ORDER BY id DESC LIMIT 1", $lead_id, $source_job, $source_job ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		$rows        = json_decode( (string) $row['pieces'], true );
		$row['rows'] = is_array( $rows ) ? $rows : array();
		return $row['rows'] ? $row : null;
	}

	/** What was typed for these jobs: key => row. */
	public static function of_keys( array $keys ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $keys ) ) ), 200 ) as $some ) {
			$in = implode( ',', array_fill( 0, count( $some ), '%s' ) );
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM `' . self::table_name() . "` WHERE job_key IN ({$in})", $some ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a class constant; every item of the list is a placeholder.
				$rows = json_decode( (string) ( $row['pieces'] ?? '' ), true );
				if ( is_array( $rows ) && $rows ) {
					$out[ (string) $row['job_key'] ] = array( 'rows' => $rows ) + $row;
				}
			}
		}
		return $out;
	}

	/**
	 * Keep the sizes of a job.
	 *
	 * @param array  $job  { lead_id, source_job, customer }.
	 * @param string $from the version() the person had on the page; '' when there was none.
	 * @param bool   $note may a note of them go on the job's Project? Not for a test.
	 * @return array{ok:bool,message:string,row:?array,noted:bool}
	 */
	public static function save( array $job, array $rows, string $from, bool $photo, int $uid, bool $note = true ): array {
		global $wpdb;
		$lead = (int) ( $job['lead_id'] ?? 0 );
		$src  = substr( trim( (string) ( $job['source_job'] ?? '' ) ), 0, 64 );
		$no   = static function ( string $m, ?array $row = null ): array { return array( 'ok' => false, 'message' => $m, 'row' => $row, 'noted' => false ); };
		$key  = ZPREP_Cut_State::default_job_key( $lead, $src );
		if ( '' === $key ) {
			return $no( __( 'Sizes must belong to a job.', 'zorderz' ) );
		}
		$had = self::for_job( $lead, $src );
		if ( $from !== self::version( $had ) ) {
			$who = $had ? get_userdata( (int) $had['updated_by'] ) : null;
			return $no( $had && $who
				/* translators: %s: a person. */
				? sprintf( __( '%s has changed the sizes of this job since you opened it. Yours were not saved: open the job again and compare.', 'zorderz' ), $who->display_name )
				: __( 'The sizes of this job have changed since you opened it. Yours were not saved: open the job again and compare.', 'zorderz' ), $had );
		}
		$now  = current_time( 'mysql', 1 );
		$data = array(
			'lead_id'    => $lead,
			'source_job' => $src,
			'customer'   => mb_substr( sanitize_text_field( (string) ( $job['customer'] ?? '' ) ), 0, 191 ),
			'pieces'     => (string) wp_json_encode( $rows ),
			'source'     => $photo ? 'photo' : '',
			'updated_by' => $uid,
			'updated_at' => $now,
		);
		$table = self::table_name();
		if ( $had ) {
			// The version is asked for again inside the statement: of two people saving at the same moment, one is told.
			$n = $wpdb->query( $wpdb->prepare(
				"UPDATE `{$table}` SET lead_id = %d, source_job = %s, customer = %s, pieces = %s, source = %s, updated_by = %d, updated_at = %s WHERE id = %d AND updated_at = %s AND updated_by = %d AND pieces = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a class constant; values are placeholders.
				$data['lead_id'], $data['source_job'], $data['customer'], $data['pieces'], $data['source'], $uid, $now, (int) $had['id'], (string) $had['updated_at'], (int) $had['updated_by'], (string) $had['pieces']
			) );
			$same = $data['pieces'] === (string) $had['pieces'] && $uid === (int) $had['updated_by']; // MySQL counts no row where nothing changes
			if ( 1 !== (int) $n && ! $same ) {
				return $no( __( 'The sizes of this job have changed since you opened it. Yours were not saved: open the job again and compare.', 'zorderz' ), self::for_job( $lead, $src ) );
			}
		} else {
			$n = $wpdb->query( $wpdb->prepare(
				"INSERT IGNORE INTO `{$table}` (job_key, lead_id, source_job, customer, pieces, source, created_by, updated_by, created_at, updated_at) VALUES (%s, %d, %s, %s, %s, %s, %d, %d, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
				$key, $data['lead_id'], $data['source_job'], $data['customer'], $data['pieces'], $data['source'], $uid, $uid, $now, $now
			) );
			if ( 1 !== (int) $n ) {
				return $no( __( 'The sizes of this job have changed since you opened it. Yours were not saved: open the job again and compare.', 'zorderz' ), self::for_job( $lead, $src ) );
			}
		}
		$row = self::for_job( $lead, $src );
		return array( 'ok' => null !== $row, 'message' => '', 'row' => $row, 'noted' => $note && null !== $row && self::keep_note( $row, $uid ) );
	}

	/** The number of the estimate a job goes by, for its note, or ''. PURE. */
	public static function number_of( string $source_job ): string {
		return preg_match( ZPREP_Projects::BY_NUMBER, trim( $source_job ), $m ) ? $m[1] : '';
	}

	/** The text of the note that belongs to a row. */
	public static function note_of( array $row ): string {
		$at = strtotime( (string) $row['updated_at'] . ' UTC' );
		return self::note( $row['rows'], (string) $row['customer'], self::number_of( (string) $row['source_job'] ), $at ? (int) $at : time() );
	}

	/**
	 * Put the sizes on the job's Project as a note everyone on the job can read, or bring that note up to date. It is the
	 * person's own note: where they may not write one, or there is no Project, the sizes are kept in Prep alone.
	 */
	private static function keep_note( array $row, int $uid ): bool {
		global $wpdb;
		if ( ! class_exists( 'ZNOTE_Notes' ) || ! method_exists( 'ZNOTE_Notes', 'add' ) || ! method_exists( 'ZNOTE_Notes', 'set_share' ) ) {
			return false;
		}
		try {
			$pid = ZPREP_Projects::of_job( (int) $row['lead_id'], (string) $row['source_job'] );
			if ( '' === $pid || ! ZPREP_Projects::may_open( $uid, $pid ) ) {
				return false;
			}
			$text = self::note_of( $row );
			$old  = (int) $row['note_id'];
			if ( $old > 0 && ! empty( ZNOTE_Notes::edit( $uid, $old, $text )['ok'] ) ) {
				return true;
			}
			$n = ZNOTE_Notes::add( $uid, array( 'body' => $text, 'project_id' => $pid, 'origin' => 'project' ) ); // somebody else's note stays as they wrote it
			if ( empty( $n['ok'] ) || (int) ( $n['id'] ?? 0 ) <= 0 ) {
				return false;
			}
			ZNOTE_Notes::set_share( $uid, (int) $n['id'], 'job' );
			$wpdb->update( self::table_name(), array( 'note_id' => (int) $n['id'] ), array( 'id' => (int) $row['id'] ), array( '%d' ), array( '%d' ) );
			return true;
		} catch ( \Throwable $e ) {
			error_log( '[Zorderz Prep] the note of typed sizes was not kept: ' . get_class( $e ) );
			return false;
		}
	}

	/** The rows and who gave them, for the page: { rows, by, on, version, photo }. */
	public static function for_page( ?array $row ): ?array {
		if ( ! $row ) {
			return null;
		}
		$who = get_userdata( (int) $row['updated_by'] );
		$at  = strtotime( (string) $row['updated_at'] . ' UTC' );
		return array(
			'rows'    => $row['rows'],
			'by'      => $who ? (string) $who->display_name : '',
			'on'      => $at && class_exists( 'ZPREP_Match' ) ? ZPREP_Match::day( (int) $at ) : '',
			'version' => self::version( $row ),
			'photo'   => 'photo' === (string) $row['source'],
		);
	}
}
