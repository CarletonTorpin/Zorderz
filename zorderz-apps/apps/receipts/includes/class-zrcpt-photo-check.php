<?php
/**
 * ZRCPT_Photo_Check: Receipts → Photo check, for administrators.
 *
 * Every receipt is checked against its house before it is made (ZRCPT_Houses::check()). This page asks the same question
 * of receipts that exist already, made before that check, or before a neighbour's receipt or job was known: it lists
 * those with photos that would now be stopped for "Which house?". PAGE receipts at a time, the newest first, only when
 * somebody opens the page.
 *
 * It never changes a receipt, its photos, or its link. "Checked: correct" writes down who looked and when, for exactly
 * these photos with exactly these findings (_zrcpt_photo_checked): when either changes, the receipt is listed again.
 *
 * A receipt that could not be read is listed as that, never passed over as correct.
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRCPT_Photo_Check {

	const SLUG   = 'zrcpt-photo-check';
	const ACTION = 'zrcpt_photo_checked';
	const META   = '_zrcpt_photo_checked';
	const PAGE   = 20;
	const PHOTOS = 24; // small pictures shown of one receipt

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 11 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	public static function menu(): void {
		if ( ! ZRCPT_Privacy_View::on() ) {
			add_submenu_page( 'edit.php?post_type=' . ZRCPT_Receipt::POST_TYPE, __( 'Photo check', 'zorderz' ), __( 'Photo check', 'zorderz' ), 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
		}
	}

	/** What each finding is called on the page. */
	public static function words(): array {
		return array(
			ZRCPT_Houses::WHICH          => __( 'could be of another house', 'zorderz' ),
			ZRCPT_Houses::NEAR_OTHER     => __( 'taken at another house', 'zorderz' ),
			ZRCPT_Houses::JOB_OTHER      => __( 'taken from a different job', 'zorderz' ),
			ZRCPT_Houses::JOB_UNVERIFIED => __( 'taken from a job that cannot be tied to it', 'zorderz' ),
			ZRCPT_Houses::FILED_OTHER    => __( 'filed to another house', 'zorderz' ),
		);
	}

	/* ================================================================== one receipt */

	/** What this check finds about one receipt; null when every photo is right. { unread: true } when it could not be read. */
	public static function look( int $post_id ): ?array {
		$ids = array_merge( (array) get_post_meta( $post_id, '_source_media_ids', true ), (array) get_post_meta( $post_id, ZRCPT_Receipt::BEFORE_META, true ) );
		$ids = array_values( array_filter( array_unique( array_map( 'intval', $ids ) ) ) );
		$row = array(
			'post_id'  => $post_id,
			'title'    => (string) ( get_post_meta( $post_id, '_address_short', true ) ?: get_the_title( $post_id ) ),
			'date'     => (string) get_post_meta( $post_id, '_install_date', true ),
			'invoices' => array_values( array_filter( array_map( 'strval', (array) get_post_meta( $post_id, '_fb_doc_numbers', false ) ), 'strlen' ) ),
			'unread'   => true,
		);
		if ( ! $ids ) {
			return null;
		}
		// Strict, as at Generate: a source that cannot answer makes the receipt "could not be read".
		$was                  = ZRCPT_Houses::$strict;
		ZRCPT_Houses::$strict = true;
		try {
			$by_att = ZRCPT_Houses::photos_for_attachments( $ids );
			if ( null === $by_att ) {
				return $row;
			}
			$for    = 'customer:' . (string) get_post_meta( $post_id, '_fb_customer_id', true );
			$by_att = array_filter( $by_att, static function ( $p ) use ( $for ) { // one uploaded for this customer is that person's word, as at Generate
				return ! in_array( $p['source_app'], array( 'zorderz', 'receipts' ), true ) || ! empty( $p['job_id'] ) || 'customer:' === $for || $for !== $p['source_ref'];
			} );
			$address = (string) ( get_post_meta( $post_id, '_address_full', true ) ?: get_post_meta( $post_id, '_address_short', true ) );
			$target  = ZRCPT_Houses::target( array( 'address' => $address, 'invoice_numbers' => $row['invoices'], 'receipt_id' => $post_id ) );
			$pa      = $by_att ? ZRCPT_Houses::place_all( array_values( $by_att ), $target, $post_id ) : array( 'placements' => array(), 'houses' => array(), 'target' => $target );
		} catch ( \Throwable $e ) {
			error_log( 'ZRCPT photo check: receipt ' . $post_id . ' could not be read - ' . $e->getMessage() );
			return $row;
		} finally {
			ZRCPT_Houses::$strict = $was;
		}
		$counts = array();
		$near   = array();
		$found  = array();
		$media  = array();
		foreach ( $by_att as $att => $p ) {
			$pl = $pa['placements'][ $p['media_id'] ] ?? array();
			if ( ! isset( self::words()[ $pl['status'] ?? '' ] ) ) {
				continue;
			}
			$other = array_values( (array) ( $pl['competitors'] ?? array() ) );
			sort( $other );
			$near                   += array_flip( $other );
			$counts[ $pl['status'] ] = ( $counts[ $pl['status'] ] ?? 0 ) + 1;
			$media[ (int) $att ]     = (int) $p['media_id'];
			$found[ (int) $att ]     = $pl['status'] . '|' . implode( ',', $other ); // with the neighbours: one that is found later is a new finding
		}
		if ( ! $found ) {
			return null;
		}
		ksort( $found );
		$labels = array();
		foreach ( $pa['houses'] as $day ) {
			foreach ( $day as $h ) {
				if ( isset( $near[ $h['key'] ] ) ) {
					$labels[ $h['key'] ] = $h['label'];
				}
			}
		}
		$mark = hash( 'sha256', (string) wp_json_encode( $found ) );
		$seen = get_post_meta( $post_id, self::META, true );
		return array(
			'unread'  => false,
			'photos'  => count( $by_att ),
			'counts'  => $counts,
			'found'   => array_map( static function ( $f ) { return (string) strtok( $f, '|' ); }, $found ),
			'media'   => $media,
			'near'    => array_values( array_filter( $labels, 'strlen' ) ),
			'located' => ZRCPT_Houses::has_point( $pa['target'] ),
			'mark'    => $mark,
			'checked' => is_array( $seen ) && ( $seen['mark'] ?? '' ) === $mark ? $seen : null,
		) + $row;
	}

	/** One page of the check: { rows, looked: how many receipts, more: is there a next page }. */
	public static function batch( int $offset ): array {
		$ids  = get_posts( array( 'post_type' => ZRCPT_Receipt::POST_TYPE, 'post_status' => array( 'publish', 'private', 'draft' ), 'posts_per_page' => self::PAGE + 1, 'offset' => max( 0, $offset ), 'orderby' => 'date', 'order' => 'DESC', 'fields' => 'ids', 'no_found_rows' => true ) );
		$rows = array();
		ZRCPT_Houses::flush_memo();
		foreach ( array_slice( (array) $ids, 0, self::PAGE ) as $id ) {
			$row = self::look( (int) $id );
			if ( $row ) {
				$rows[] = $row;
			}
		}
		return array( 'rows' => $rows, 'looked' => min( self::PAGE, count( (array) $ids ) ), 'more' => count( (array) $ids ) > self::PAGE );
	}

	/* ================================================================== "Checked: correct", and Undo */

	/** Write down that a person looked, or take that back. The findings they saw are the ones that count. */
	public static function mark( int $post_id, string $mark, int $uid ): bool {
		if ( ZRCPT_Receipt::POST_TYPE !== get_post_type( $post_id ) ) {
			return false;
		}
		if ( '' === $mark ) {
			delete_post_meta( $post_id, self::META );
			return true;
		}
		if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $mark ) ) {
			return false;
		}
		update_post_meta( $post_id, self::META, array( 'mark' => $mark, 'by' => $uid, 'at' => gmdate( 'Y-m-d H:i:s' ) ) );
		return true;
	}

	public static function handle(): void {
		$post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is asked for by this id, below
		if ( ! current_user_can( 'manage_options' ) || ZRCPT_Privacy_View::on() || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), self::ACTION . '_' . $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'zorderz' ), '', array( 'response' => 403 ) );
		}
		$undo = ! empty( $_POST['undo'] );
		$mark = sanitize_text_field( wp_unslash( $_POST['mark'] ?? '' ) );
		if ( ( ! $undo && '' === $mark ) || ! self::mark( $post_id, $undo ? '' : $mark, (int) get_current_user_id() ) ) {
			wp_die( esc_html__( 'That is not a receipt on this page.', 'zorderz' ), '', array( 'response' => 400 ) );
		}
		wp_safe_redirect( self::url( absint( wp_unslash( $_POST['offset'] ?? 0 ) ) ) . '#zrcpt-r-' . $post_id );
		exit;
	}

	/* ================================================================== the page */

	/** A page of the check, with the nonce that lets it run: it reads many photos, so it only runs when it is asked to. */
	private static function url( int $offset ): string {
		return add_query_arg( array( 'post_type' => ZRCPT_Receipt::POST_TYPE, 'page' => self::SLUG, 'offset' => max( 0, $offset ), '_wpnonce' => wp_create_nonce( self::SLUG ) ), admin_url( 'edit.php' ) );
	}

	/** Small pictures of the photos in question: by the photo library's own address of each, else by WordPress's. */
	private static function pictures( array $found, array $media ): string {
		$html  = '';
		$words = self::words();
		foreach ( array_slice( $found, 0, self::PHOTOS, true ) as $att => $status ) {
			$lib   = class_exists( 'ZDZ_User_Media' ) ? ZDZ_User_Media::get_by_id( (int) ( $media[ $att ] ?? 0 ) ) : null;
			$large = (string) ( is_array( $lib ) && ! empty( $lib['file_url'] ) ? $lib['file_url'] : wp_get_attachment_url( (int) $att ) );
			$small = (string) ( is_array( $lib ) && ! empty( $lib['thumbnail_url'] ) ? $lib['thumbnail_url'] : wp_get_attachment_image_url( (int) $att, 'thumbnail' ) );
			$small = '' !== $small ? $small : $large;
			if ( '' !== $small ) {
				$html .= '<a href="' . esc_url( '' !== $large ? $large : $small ) . '" target="_blank" rel="noopener"><img src="' . esc_url( $small ) . '" alt="' . esc_attr( $words[ $status ] ) . '" title="' . esc_attr( $words[ $status ] ) . '" loading="lazy" width="56" height="56" style="object-fit:cover;border-radius:4px;margin:0 4px 4px 0"></a>';
			}
		}
		return '' !== $html ? '<div style="margin-top:6px">' . $html . '</div>' : '';
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) || ZRCPT_Privacy_View::on() ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'zorderz' ) );
		}
		echo '<div class="wrap" id="zrcpt-photo-check"><style>@media(max-width:782px){#zrcpt-photo-check thead{display:none}#zrcpt-photo-check td{display:block}}</style><h1>' . esc_html__( 'Photo check', 'zorderz' ) . '</h1><p style="max-width:760px">'
			. esc_html__( 'This page looks at receipts that are made already. It lists those with photos that may be of another house: taken where another house had work the same day, too close to tell apart, or taken from a different job in the camera. Nothing here changes a receipt. Open each one and look at its photos yourself.', 'zorderz' ) . '</p>';
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), self::SLUG ) ) {
			/* translators: %d: how many receipts */
			echo '<p><a class="button button-primary" href="' . esc_url( self::url( 0 ) ) . '">' . esc_html( sprintf( __( 'Check the newest %d receipts', 'zorderz' ), self::PAGE ) ) . '</a></p></div>';
			return;
		}
		$offset = absint( wp_unslash( $_GET['offset'] ?? 0 ) );
		$b      = self::batch( $offset );
		$open   = count( array_filter( $b['rows'], static function ( $r ) { return empty( $r['checked'] ); } ) );
		/* translators: 1: how many receipts were looked at, 2: how many of them need a person, 3: how many a person has checked */
		echo '<p><strong>' . esc_html( sprintf( __( 'Receipts looked at: %1$d. To look at: %2$d. Checked already: %3$d.', 'zorderz' ), $b['looked'], $open, count( $b['rows'] ) - $open ) ) . '</strong>'
			. ( $b['more'] ? '' : ' ' . esc_html__( 'This is the last page.', 'zorderz' ) ) . '</p>';
		if ( $b['rows'] ) {
			echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Receipt', 'zorderz' ) . '</th><th>' . esc_html__( 'What it found', 'zorderz' ) . '</th><th>' . esc_html__( 'Houses near it that day', 'zorderz' ) . '</th><th>' . esc_html__( 'Checked', 'zorderz' ) . '</th></tr></thead><tbody>';
			foreach ( $b['rows'] as $r ) {
				self::row( $r, $offset );
			}
			echo '</tbody></table></div>';
		}
		echo '<p>' . ( $offset > 0 ? '<a class="button" href="' . esc_url( self::url( $offset - self::PAGE ) ) . '">' . esc_html__( 'Newer receipts', 'zorderz' ) . '</a> ' : '' )
			. ( $b['more'] ? '<a class="button button-primary" href="' . esc_url( self::url( $offset + self::PAGE ) ) . '">' . esc_html__( 'Older receipts', 'zorderz' ) . '</a>' : '' ) . '</p></div>';
	}

	private static function row( array $r, int $offset ): void {
		$id   = (int) $r['post_id'];
		$what = esc_html__( 'It could not be read just now. Open this page again.', 'zorderz' );
		$done = '';
		if ( ! $r['unread'] ) {
			$parts = array();
			foreach ( $r['counts'] as $status => $n ) {
				$parts[] = $n . ' ' . self::words()[ $status ];
			}
			/* translators: %d: how many photos */
			$what = esc_html( sprintf( _n( 'Of %d photo:', 'Of %d photos:', $r['photos'], 'zorderz' ), $r['photos'] ) . ' ' . implode( ', ', $parts ) . '.' . ( $r['located'] ? '' : ' ' . __( 'Its address is not on the map, so it was checked against the photos only.', 'zorderz' ) ) ) . self::pictures( $r['found'], $r['media'] );
			$user = $r['checked'] ? get_userdata( (int) $r['checked']['by'] ) : null;
			$when = $r['checked'] ? strtotime( (string) $r['checked']['at'] . ' UTC' ) : 0;
			$done = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="post_id" value="' . $id . '"><input type="hidden" name="offset" value="' . $offset . '">'
				. '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION . '_' . $id ) ) . '">'
				. ( $r['checked']
					? esc_html( trim( ( $user ? $user->display_name : '' ) . ( $when ? ', ' . wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $when ) : '' ), ', ' ) ) . ' <button type="submit" name="undo" value="1" class="button-link">' . esc_html__( 'Undo', 'zorderz' ) . '</button>'
					: '<input type="hidden" name="mark" value="' . esc_attr( $r['mark'] ) . '"><button type="submit" class="button">' . esc_html__( 'Checked: correct', 'zorderz' ) . '</button>' ) . '</form>';
		}
		echo '<tr id="zrcpt-r-' . (int) $id . '"><td><strong>' . esc_html( $r['title'] ) . '</strong><br>' . esc_html( implode( ' · ', array_filter( array( $r['date'], $r['invoices'] ? '#' . implode( ', #', $r['invoices'] ) : '' ) ) ) )
			. '<br><a href="' . esc_url( (string) get_permalink( $id ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open the receipt', 'zorderz' ) . '</a></td><td>' . $what . '</td><td>' . esc_html( implode( ', ', $r['near'] ?? array() ) ) . '</td><td>' . $done . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- $what and $done are escaped where they are made
	}
}
