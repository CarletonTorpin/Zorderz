<?php
/**
 * ZJOB_Paperwork — what Jobs brings to the reading of the day of the work out of the paperwork (Zdz_Inference), and the
 * settings of it on this app's page.
 *
 * THE BUSINESS'S OWN PAPER. The estimates and invoices kept on this site are two sources beside the billing system's: the
 * accepted estimates (`own_estimate`, by their row) and the invoices (`own_invoice`), of the days back the setting says.
 * One that also is in the billing system is read there, where it is kept up to date, while that can be read.
 * An invoice is the later word on the estimate it was made from. No network: these are this site's tables.
 *
 * THE LEAD OF A PAPER, for what the CRM says beside a hint: the lead that is kept on the estimate itself. Never a search.
 *
 * Nothing here books anything. The day is a suggestion on the card, in the opened Project (ZJOB_Part_Paper), on the
 * Schedule's board, and in the sheet somebody books from.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Paperwork {

	const FIELD = 'zjob_paper_form';
	const READ  = 'zjob_read_paperwork';

	public static function init(): void {
		add_filter( 'zdz_inference_sources', array( __CLASS__, 'sources' ) );
		add_filter( 'zdz_infer_lead_map', array( __CLASS__, 'leads' ), 10, 2 );
		add_action( 'admin_post_' . self::READ, array( __CLASS__, 'read_now' ) );
	}

	/* ── the sources ─────────────────────────────────────────────────────────────────────────────────── */

	public static function sources( $sources ) {
		$sources = is_array( $sources ) ? $sources : array();
		if ( ! class_exists( 'ZEST_DB' ) ) {
			return $sources;
		}
		$sources[] = array(
			'key'      => 'own_estimate',
			'provider' => 'this_site',
			'parser'   => 'install_date',
			'reader'   => array( __CLASS__, 'read_estimates' ),
			'id_of'    => static function ( $doc ) {
				return (string) $doc['id'];
			},
		);
		$sources[] = array(
			'key'         => 'own_invoice',
			'provider'    => 'this_site',
			'parser'      => 'install_date',
			'reader'      => array( __CLASS__, 'read_invoices' ),
			'id_of'       => static function ( $doc ) {
				return (string) $doc['id'];
			},
			'answers_for' => static function ( $doc ) {
				$out = $doc['from'] > 0 ? array( 'own_estimate:' . $doc['from'] ) : array();
				return '' !== $doc['from_billing'] ? array_merge( $out, array( 'estimate:' . $doc['from_billing'] ) ) : $out;
			},
		);
		return $sources;
	}

	/** Can the billing system be read, so that what is kept there is read there? */
	private static function billing(): bool {
		$fb = class_exists( 'ZDZ_Core_FreshBooks' ) ? new ZDZ_Core_FreshBooks() : null;
		return $fb && method_exists( $fb, 'is_configured' ) && $fb->is_configured();
	}

	private static function since(): string {
		return gmdate( 'Y-m-d', ZJOB_Visits::now() - Zdz_Inference::window_days() * 86400 );
	}

	/** The estimates kept here that a customer said yes to, written or accepted in those days, newest first. Throws when they cannot be read. */
	public static function read_estimates( int $limit ): array {
		global $wpdb;
		$t     = ZEST_DB::estimates_table();
		$words = Zjob_Project::ACCEPTED;
		$sql   = "SELECT e.id, e.doc_number, e.billing_doc_num, e.doc_date, e.created_at, e.updated_at, e.notes, e.items_json FROM {$t} e
			WHERE ( COALESCE( e.doc_date, e.created_at ) >= %s OR e.accepted_at >= %s ) AND e.pv_test = 0 AND e.pv_removed_at IS NULL
			  AND ( e.converted_invoice_id > 0 OR e.status IN ( " . implode( ',', array_fill( 0, count( $words ), '%s' ) ) . ' ) )'
			. ( self::billing() ? " AND e.billing_doc_id = ''" : '' ) . ' ORDER BY e.id DESC LIMIT %d';
		return array_map( static function ( $r ) {
			return self::doc( $r, 'estimate_number', (string) ( '' !== $r['doc_number'] ? $r['doc_number'] : $r['billing_doc_num'] ) );
		}, self::rows( $wpdb->prepare( $sql, array_merge( array( self::since(), self::since() ), $words, array( $limit + 1 ) ) ), $limit, 'own_estimate' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the Estimates app's own table name; every value is a placeholder.
	}

	/** The invoices kept here, newest first, each with the estimate it was made from. Throws when they cannot be read. */
	public static function read_invoices( int $limit ): array {
		global $wpdb;
		$t   = ZEST_DB::invoices_table();
		$e   = ZEST_DB::estimates_table();
		$sql = "SELECT i.id, i.invoice_number, i.source_estimate_id, i.doc_date, i.created_at, i.updated_at, i.notes, i.items_json, COALESCE( e.billing_doc_id, '' ) AS from_billing
			FROM {$t} i LEFT JOIN {$e} e ON e.id = i.source_estimate_id
			WHERE COALESCE( i.doc_date, i.created_at ) >= %s AND i.status NOT IN ( 'void', 'cancelled' ) AND COALESCE( e.pv_test, 0 ) = 0
			ORDER BY i.id DESC LIMIT %d";
		return array_map( static function ( $r ) {
			return self::doc( $r, 'invoice_number', (string) $r['invoice_number'] ) + array( 'from' => (int) $r['source_estimate_id'], 'from_billing' => trim( (string) $r['from_billing'], " 0" ) === '' ? '' : (string) $r['from_billing'] );
		}, self::rows( $wpdb->prepare( $sql, self::since(), $limit + 1 ), $limit, 'own_invoice' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the Estimates app's own table names; every value is a placeholder.
	}

	private static function rows( string $sql, int $limit, string $key ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by both callers.
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			throw new RuntimeException( 'the paper kept on this site could not be read' );
		}
		if ( count( $rows ) > $limit ) {
			Zdz_Inference::cut( $key );
		}
		return array_slice( $rows, 0, $limit );
	}

	/** A row as the parser reads a document: its number, its days, its notes and its lines. */
	private static function doc( array $r, string $number_field, string $number ): array {
		$lines = class_exists( 'ZEST_Book' ) ? ZEST_Book::lines_from_items( (string) $r['items_json'] ) : array();
		return array(
			'id'          => (int) $r['id'],
			$number_field => $number,
			'create_date' => (string) ( $r['doc_date'] ? $r['doc_date'] : $r['created_at'] ),
			'updated'     => (string) ( $r['updated_at'] ?? '' ),
			'notes'       => (string) $r['notes'],
			'lines'       => $lines,
		);
	}

	/**
	 * zdz_infer_lead_map: the CRM lead of each of these papers, as it is kept on its estimate.
	 *
	 * @param array    $map  'scope:id' => lead id
	 * @param string[] $refs
	 */
	public static function leads( $map, $refs = array() ): array {
		global $wpdb;
		$map  = is_array( $map ) ? $map : array();
		$cols = array( 'estimate' => 'billing_doc_id', 'invoice' => 'billing_invoice_id', 'own_estimate' => 'id', 'own_invoice' => 'converted_invoice_id' );
		$ask  = array();
		foreach ( (array) $refs as $ref ) {
			list( $scope, $id ) = array_pad( explode( ':', (string) $ref, 2 ), 2, '' );
			if ( isset( $cols[ $scope ] ) && '' !== $id && ! isset( $map[ $ref ] ) ) {
				$ask[ $scope ][] = $id;
			}
		}
		if ( ! $ask || ! class_exists( 'ZEST_DB' ) ) {
			return $map;
		}
		$t = ZEST_DB::estimates_table();
		foreach ( $ask as $scope => $ids ) {
			$col = $cols[ $scope ];
			foreach ( array_chunk( $ids, 200 ) as $part ) {
				$in = implode( ',', array_fill( 0, count( $part ), '%s' ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the Estimates app's own table, a column of the fixed list above; one %s per id.
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT {$col} AS paper, crm_lead_id FROM {$t} WHERE {$col} IN ({$in}) AND crm_lead_id <> '' ORDER BY id ASC", $part ), ARRAY_A ) as $r ) {
					if ( (int) $r['crm_lead_id'] > 0 ) {
						$map[ $scope . ':' . $r['paper'] ] = (int) $r['crm_lead_id'];
					}
				}
			}
		}
		return $map;
	}

	/* ── the settings ────────────────────────────────────────────────────────────────────────────────── */

	/** Keep what the form says. The caller has checked the capability and the nonce. */
	public static function save( array $in ): void {
		$raw = array( 'on' => ! empty( $in['on'] ) ? 1 : 0, 'line' => (string) ( $in['line'] ?? '' ), 'days' => (string) ( $in['days'] ?? '' ) );
		foreach ( array_keys( Zdz_Inference_Dates::LISTS ) as $k ) {
			$raw[ $k ] = (string) ( $in[ $k ] ?? '' ); // an empty box: the words this page starts with
		}
		$bad = array();
		$new = Zdz_Inference_Dates::clean( $raw, $bad ) + array_intersect_key( Zdz_Inference_Dates::own(), $bad ); // a part that cannot be used stays as it was
		update_option( Zdz_Inference_Dates::OPTION, $new, false );
		foreach ( $bad as $k => $why ) {
			/* translators: 1: which box, 2: what it takes */
			add_settings_error( 'zjob', 'paper-' . $k, sprintf( __( 'The day in the paperwork, %1$s: not saved. It takes %2$s.', 'zorderz' ), $k, $why ), 'error' );
		}
		if ( empty( $new['on'] ) ) {
			Zdz_Inference::run_now(); // with nothing to read it for, what was found goes; no paper is read
		}
	}

	/** The form's rows (inside the settings page's own form and table). */
	public static function settings_rows(): void {
		$n   = self::FIELD;
		$own = Zdz_Inference_Dates::clean( Zdz_Inference_Dates::own() );
		$s   = Zdz_Inference_Dates::settings();
		$box = array(
			'words'        => array( __( 'The day stands after one of these words', 'zorderz' ), __( 'Separated by commas, the plainest one first: it is looked for in the whole paper before the others. "sched" finds "Scheduled" too.', 'zorderz' ) ),
			'skip'         => array( __( 'Never on a line that says', 'zorderz' ), '' ),
			'not_initials' => array( __( 'Capitals that are nobody\'s initials', 'zorderz' ), __( 'Initials before the word, such as "(AB) Scheduled 1/6", say who goes. They are matched with the short code on each person\'s profile.', 'zorderz' ) ),
		);
		?>
		<tr id="zjob-paperwork">
			<th scope="row"><?php esc_html_e( 'The day in the paperwork', 'zorderz' ); ?></th>
			<td>
				<label><input name="<?php echo esc_attr( $n ); ?>[on]" type="checkbox" value="1" <?php checked( $s['on'] ); ?>>
					<?php esc_html_e( 'Read the day of the work out of our estimates and invoices, and suggest it', 'zorderz' ); ?></label>
				<p class="description"><?php esc_html_e( 'For a business that writes it there, such as "Scheduled 1/6, 10 am". Off by default. The day is shown as "Suggested" on the project, on the Schedule\'s board, and in the sheet a visit is booked from. Nothing is on anybody\'s calendar until somebody books it, and a booked visit always wins. Accepted estimates and their invoices are read about once an hour; the invoice, being newer, wins.', 'zorderz' ); ?></p>
				<?php foreach ( $box as $k => $w ) : ?>
				<p><label for="zjob-paper-<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $w[0] ); ?></label><br>
					<input id="zjob-paper-<?php echo esc_attr( $k ); ?>" name="<?php echo esc_attr( $n ); ?>[<?php echo esc_attr( $k ); ?>]" type="text" class="large-text" style="max-width:640px" value="<?php echo esc_attr( implode( ', ', $own[ $k ] ?? array() ) ); ?>" placeholder="<?php echo esc_attr( implode( ', ', Zdz_Inference_Dates::LISTS[ $k ] ) ); ?>">
					<?php if ( '' !== $w[1] ) : ?><br><span class="description"><?php echo esc_html( $w[1] ); ?></span><?php endif; ?></p>
				<?php endforeach; ?>
				<p class="description"><?php esc_html_e( 'Your list takes the place of the one shown in grey; an empty box keeps it.', 'zorderz' ); ?></p>
				<p><label for="zjob-paper-line"><?php esc_html_e( 'Only on a line that says (empty: any line)', 'zorderz' ); ?></label><br>
					<input id="zjob-paper-line" name="<?php echo esc_attr( $n ); ?>[line]" type="text" class="regular-text" value="<?php echo esc_attr( $s['line'] ); ?>"></p>
				<p><label><?php esc_html_e( 'Read the paper of the last', 'zorderz' ); ?>
					<input name="<?php echo esc_attr( $n ); ?>[days]" type="number" class="small-text" min="<?php echo (int) Zdz_Inference_Dates::DAYS[1]; ?>" max="<?php echo (int) Zdz_Inference_Dates::DAYS[2]; ?>" value="<?php echo (int) $s['days']; ?>">
					<?php esc_html_e( 'days', 'zorderz' ); ?></label></p>
				<?php if ( $s['on'] ) : ?>
				<p><?php echo esc_html( self::last_words() ); ?>
					<a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::READ ), self::READ ) ); ?>"><?php esc_html_e( 'Read it now', 'zorderz' ); ?></a></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/** What the last reading found, in a sentence. */
	public static function last_words(): string {
		$l = Zdz_Inference::last_run();
		if ( ! $l ) {
			return __( 'Not read yet.', 'zorderz' );
		}
		/* translators: 1: how long ago ("5 minutes"), 2: how many papers, 3: how many name a day */
		$s = sprintf( __( 'Last read %1$s ago: %2$d papers, %3$d of them with a day.', 'zorderz' ), human_time_diff( (int) $l['at'] ), (int) ( $l['read'] ?? 0 ), (int) ( $l['hints'] ?? 0 ) );
		return 'ok' === ( $l['status'] ?? '' ) ? $s : $s . ' ' . __( 'Not everything could be read. The rest follows with the next reading.', 'zorderz' );
	}

	/** The button "Read it now": an administrator, with the page's own nonce. */
	public static function read_now(): void {
		if ( ! current_user_can( ZJOB_Admin::CAP ) ) {
			wp_die( esc_html__( 'Only an administrator can do that.', 'zorderz' ) );
		}
		check_admin_referer( self::READ );
		Zdz_Inference::run_now();
		wp_safe_redirect( admin_url( 'options-general.php?page=' . ZJOB_Admin::SLUG . '#zjob-paperwork' ) );
		exit;
	}
}
