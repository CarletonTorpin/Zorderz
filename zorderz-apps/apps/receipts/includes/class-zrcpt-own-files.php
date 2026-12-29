<?php
/**
 * ZRCPT_Own_Files -- which stored files a receipt's link may hand out: the ones that were put on it, and only while they are
 * still the same files.
 *
 * WHY. A customer has no account, so a receipt hands out its photos by its own link (ZRCPT_Photo_Route). What stands on the
 * page is not enough to go by: a page also holds the customer's address, a note, and the invoice's lines, and an address of
 * a file typed into one of them would put a colleague's photo or a signed paper behind the link.
 *
 * THE LIST. Generate writes the files somebody chose for the receipt (FILES), with WordPress' record each had then, and the
 * day (MADE). The route gives those and no others. A photo that was deleted since, and whose name went to another upload,
 * has another record now, and is not given.
 *
 * A receipt from before there was a list gives what its page shows, but for one thing: a file whose record WordPress made
 * after the receipt was last made is another file than the one that was approved. The names the apps store files under are
 * random (zdz_team_file_name()) and never come twice, so nothing is asked about those.
 *
 * WHEN THE BUSINESS'S SERVER SENDS STORED FILES' ADDRESSES TO THE SIGN-IN (ZDZ_File_Rule, off as Zorderz ships), every picture
 * and paper on the list goes out by the receipt's link, whatever the setting "Photos on a receipt's page" says; the page
 * then shows WordPress' lighter copy of a large photo, and the viewer opens the whole one. check_all() looks through every
 * receipt before that rule goes on.
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRCPT_Own_Files {

	/** A receipt's files: path inside uploads => [ WordPress' record of it (0 for none), when that record was made ]. */
	const FILES = '_zrcpt_files';

	/** When the receipt was last made, 'Y-m-d H:i:s' in UTC. An edit of its title or a visit to the trash does not move it. */
	const MADE = '_zrcpt_made';

	/** Image CDNs the business had before: their addresses stand on earlier receipts. */
	const CDN_WAS = 'zrcpt_cdn_was';

	/** How wide the page's copy of a photo is at most, in pixels. */
	const LIGHT = 1536;

	public static function init(): void {
		add_action( 'pre_post_update', array( __CLASS__, 'keep_the_day' ), 10, 1 );
		add_action( 'update_option_zrcpt_options', array( __CLASS__, 'keep_the_cdn' ), 10, 2 );
		add_filter( 'zdz_file_door_ready', array( __CLASS__, 'ready' ) );
	}

	/** Do stored files open only for whom they are, on this site's server? */
	public static function door_on(): bool {
		return class_exists( 'ZDZ_File_Rule' ) && ZDZ_File_Rule::is_on();
	}

	/* ================================================================== the list */

	/** Generate: the files that were chosen for this receipt, by their addresses on this site. */
	public static function put( int $post_id, array $addresses, string $invoice_url = '' ): void {
		$site = ZRCPT_Photo_Route::env( '', true );
		$list = array();
		foreach ( $site ? $addresses : array() as $url ) {
			$rel = ZRCPT_Photo_Route::rel_path( (string) $url, $site['hosts'], $site['base_path'] );
			if ( '' !== $rel ) {
				$list[ $rel ] = self::record( $rel );
			}
		}
		// The invoice's link, when it was typed by hand and is a file of this site: only one the person may open.
		$rel = $site && '' !== $invoice_url ? ZRCPT_Photo_Route::rel_path( $invoice_url, $site['hosts'], $site['base_path'] ) : '';
		if ( '' !== $rel && class_exists( 'ZDZ_File_Door' ) && '' !== ZDZ_File_Door::verdict( (int) get_current_user_id(), $rel ) ) {
			$list[ $rel ] = self::record( $rel );
		}
		update_post_meta( $post_id, self::FILES, wp_slash( $list ) );
		update_post_meta( $post_id, self::MADE, gmdate( 'Y-m-d H:i:s' ) );
	}

	/**
	 * How many of these photos may the person who makes the receipt not see? Asked while stored files open only for whom they
	 * are: a receipt's link gives its photos to everybody who has it, and a request can name any photo by its number. The
	 * photos that are on this job's receipt already stay on it, whoever makes it again.
	 *
	 * @param string[] $addresses the photos, by their addresses on this site
	 * @param int[]    $made      the receipts this job has already
	 */
	public static function not_theirs( array $addresses, array $made ): int {
		$uid  = (int) get_current_user_id();
		$site = self::door_on() && ! ZRCPT_Media::sees_team( $uid ) ? ZRCPT_Photo_Route::env( '', true ) : null;
		$n    = 0;
		foreach ( $site ? $addresses : array() as $url ) {
			$rel = ZRCPT_Photo_Route::rel_path( (string) $url, $site['hosts'], $site['base_path'] );
			if ( '' === $rel || '' !== ZDZ_File_Door::verdict( $uid, $rel ) ) {
				continue;
			}
			$on = false;
			foreach ( $made as $id ) {
				$on = $on || self::may_give( (int) $id, $rel );
			}
			$n += $on ? 0 : 1;
		}
		return $n;
	}

	/** WordPress' record of a file: [ number, when it was made (UTC) ]; [ 0, '' ] when it has none. */
	private static function record( string $rel ): array {
		$ids  = class_exists( 'ZDZ_File_Door' ) ? ZDZ_File_Door::records( $rel ) : array();
		$main = array_unique( array_map( static function ( $id ) { return (string) get_post_meta( $id, '_wp_attached_file', true ); }, $ids ) );
		// Several records of the very same file (a plugin for translations makes one for each language): the first of them.
		$id   = $ids ? ( 1 === count( $main ) ? min( $ids ) : max( $ids ) ) : 0;
		return array( $id, $id ? (string) get_post_field( 'post_date_gmt', $id ) : '' );
	}

	/** May this receipt's link hand out this file? */
	public static function may_give( int $post_id, string $rel ): bool {
		$random = 1 === preg_match( '#(?:^|/)zdz-[0-9a-f]{32}[^/]*$#', $rel );
		$list   = get_post_meta( $post_id, self::FILES, true );
		if ( is_array( $list ) ) {
			$was = $list[ $rel ] ?? null;
			if ( null === $was ) {
				// Another size of a file on the list: the same record.
				$now = self::record( $rel );
				foreach ( $now[0] ? $list : array() as $one ) {
					$was = is_array( $one ) && (int) $one[0] === $now[0] ? $one : $was;
				}
				return null !== $was;
			}
			if ( $random ) {
				return true;
			}
			$now = self::record( $rel );
			// By its number, or, on a site the business moved to, by the second it was made.
			return (int) $was[0] === $now[0] || ( $now[0] > 0 && '' !== $now[1] && (string) ( $was[1] ?? '' ) === $now[1] );
		}
		if ( self::door_on() && ! isset( self::shown( $post_id )[ $rel ] ) ) {
			return false;
		}
		if ( $random ) {
			return true;
		}
		$now = self::record( $rel );
		if ( $now[0] <= 0 || '' === $now[1] || 0 === strpos( $now[1], '0000' ) ) {
			return true;
		}
		$made = self::made( $post_id );
		return '' === $made || strcmp( $now[1], $made ) <= 0;
	}

	/** What a receipt without a list shows: the files its pictures and links name. An address somebody typed into its words is none. */
	private static function shown( int $post_id ): array {
		static $kept = array();
		$html = (string) get_post_meta( $post_id, '_receipt_html', true );
		$key  = md5( $html );
		if ( ! isset( $kept[ $key ] ) ) {
			$site = ZRCPT_Photo_Route::env( null, true );
			$kept = array( $key => array() );
			if ( $site && preg_match_all( '/<[^>]+>/', $html, $tags ) && preg_match_all( '#' . preg_quote( $site['base_path'], '#' ) . '/([^\s"\'<>()\\\\?\#,;]+)#', str_replace( '\\/', '/', html_entity_decode( implode( ' ', $tags[0] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), $m ) ) {
				$kept[ $key ] = array_fill_keys( array_map( 'rawurldecode', $m[1] ), true );
			}
		}
		return $kept[ $key ];
	}

	/** When the receipt was last made: the day kept, else when its post was last saved. '' when neither is known. */
	private static function made( int $post_id ): string {
		$made = (string) get_post_meta( $post_id, self::MADE, true );
		$made = '' !== $made ? $made : (string) get_post_field( 'post_modified_gmt', $post_id );
		return 0 === strpos( $made, '0000' ) ? '' : $made;
	}

	/** Before anything saves a receipt from before there was a day of its own ("Quick Edit", the trash): the day it had. */
	public static function keep_the_day( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ZRCPT_Receipt::POST_TYPE === get_post_type( $post_id ) && '' === (string) get_post_meta( $post_id, self::MADE, true ) ) {
			$made = self::made( $post_id );
			if ( '' !== $made ) {
				update_post_meta( $post_id, self::MADE, $made );
			}
		}
	}

	/* ================================================================== the picture CDN of before */

	/** The CDN in the settings is changed or taken out: receipts made with it still name it. */
	public static function keep_the_cdn( $was, $now ): void {
		$old = is_array( $was ) ? trim( (string) ( $was['cdn_base_url'] ?? '' ) ) : '';
		if ( '' !== $old && $old !== ( is_array( $now ) ? trim( (string) ( $now['cdn_base_url'] ?? '' ) ) : '' ) ) {
			update_option( self::CDN_WAS, array_slice( array_values( array_unique( array_merge( array( $old ), self::cdns_before() ) ) ), 0, 10 ), false );
		}
	}

	/** @return string[] */
	public static function cdns_before(): array {
		$v = get_option( self::CDN_WAS, array() );
		return array_values( array_filter( is_array( $v ) ? $v : array(), 'is_string' ) );
	}

	/* ================================================================== the page's copy of a large photo */

	/** The lighter copy WordPress made of this very photo, as a file on the disk; the photo itself when there is none. */
	public static function light( string $rel, string $file, string $dir ): string {
		$id = self::record( $rel )[0];
		if ( $id <= 0 || ! in_array( basename( $rel ), array( basename( (string) get_post_meta( $id, '_wp_attached_file', true ) ), basename( (string) wp_get_original_image_path( $id ) ) ), true ) ) {
			return $file;
		}
		$meta = wp_get_attachment_metadata( $id );
		$best = null;
		foreach ( is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : array() as $size ) {
			$w = (int) ( $size['width'] ?? 0 );
			$h = (int) ( $size['height'] ?? 0 );
			// a copy of the whole picture, not a piece cut out of it
			$whole = $w > 0 && $h > 0 && ! empty( $meta['width'] ) && ! empty( $meta['height'] ) && abs( $w / $h - $meta['width'] / $meta['height'] ) < 0.02;
			if ( $whole && max( $w, $h ) <= self::LIGHT && max( $w, $h ) >= 1000 && ( null === $best || $w > $best['width'] ) ) {
				$best = array( 'width' => $w, 'file' => (string) ( $size['file'] ?? '' ) );
			}
		}
		$copy = $best ? ZRCPT_Photo_Route::disk_path( ( false === strpos( $rel, '/' ) ? '' : dirname( $rel ) . '/' ) . basename( $best['file'] ), $dir ) : '';
		return '' !== $copy && filesize( $copy ) < filesize( $file ) ? $copy : $file;
	}

	/* ================================================================== every receipt, before the rule goes on */

	/** zdz_file_door_ready: would a customer miss a picture on a receipt with the rule on? */
	public static function ready( $rows ) {
		$rows   = is_array( $rows ) ? $rows : array();
		$r      = self::check_all();
		$label  = __( 'Photos on your receipts', 'zorderz' );
		$names  = static function ( array $ids ): string {
			$out = array();
			foreach ( array_slice( $ids, 0, 20 ) as $id ) {
				$no    = (string) get_post_meta( $id, '_fb_doc_number', true );
				$out[] = '' !== $no ? '#' . $no : (string) ( get_post_meta( $id, '_address_short', true ) ?: get_the_title( $id ) );
			}
			return implode( ', ', $out ) . ( count( $ids ) > 20 ? ' …' : '' );
		};
		if ( $r['miss'] ) {
			/* translators: 1: invoice numbers, 2: names of other servers */
			$rows[] = array( 'label' => $label, 'ok' => false, 'said' => sprintf( __( 'Customers would miss a picture on these: %1$s. The addresses on them lead to another server, or could not be tied to a file of this site: %2$s. Make those receipts again, then check once more.', 'zorderz' ), $names( $r['miss'] ), implode( ', ', $r['hosts'] ) ) );
		} else {
			/* translators: %s: a number */
			$rows[] = array( 'label' => $label, 'ok' => true, 'said' => sprintf( _n( '%s receipt was looked through. Every photo goes through its receipt\'s own link.', '%s receipts were looked through. Every photo goes through its receipt\'s own link.', $r['n'], 'zorderz' ), number_format_i18n( $r['n'] ) ) );
		}
		if ( $r['gone'] ) {
			// Nothing the rule does: the name went to another file, or the file is gone.
			/* translators: %s: invoice numbers */
			$rows[] = array( 'label' => $label, 'ok' => true, 'said' => sprintf( __( 'These lack a photo that was deleted after they were made. Make them again when it suits: %s.', 'zorderz' ), $names( $r['gone'] ) ) );
		}
		return $rows;
	}

	/**
	 * Every receipt's page, as it would be sent with the rule on.
	 *
	 * @return array{n:int,miss:int[],gone:int[],hosts:string[]} miss: a picture's address stays as it is though a file is there;
	 *         gone: a photo is no longer on the site, or its name is another file's now
	 */
	public static function check_all(): array {
		global $wpdb;
		$out  = array( 'n' => 0, 'miss' => array(), 'gone' => array(), 'hosts' => array() );
		$last = 0;
		$site = ZRCPT_Photo_Route::env( null, true );
		do {
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT 100", ZRCPT_Receipt::POST_TYPE, $last ) ) );
			foreach ( $ids as $id ) {
				$last = $id;
				$out['n']++;
				foreach ( self::pictures( (string) get_post_meta( $id, '_receipt_html', true ) ) as $url ) {
					$rel = $site ? ZRCPT_Photo_Route::rel_path( $url, $site['hosts'], $site['base_path'] ) : '';
					if ( '' === $rel ) {
						// Another server's picture is no matter of the rule, unless it is named like one of ours: a CDN of before.
						$at = $site ? strpos( $url, $site['base_path'] . '/' ) : false;
						if ( false !== $at && '' !== ZRCPT_Photo_Route::disk_path( ZRCPT_Photo_Route::rel_path( substr( $url, $at ), $site['hosts'], $site['base_path'] ), $site['dir'] ) ) {
							$out['miss'][ $id ]                                               = $id;
							$out['hosts'][ (string) wp_parse_url( $url, PHP_URL_HOST ) ] = (string) wp_parse_url( $url, PHP_URL_HOST );
						}
					} elseif ( '' === ZRCPT_Photo_Route::disk_path( $rel, $site['dir'] ) || ! self::may_give( $id, $rel ) ) {
						$out['gone'][ $id ] = $id;
					} elseif ( ! preg_match( ZRCPT_Photo_Route::PATTERN_STORED, $rel ) || '' === ZRCPT_Receipt::receipt_share_url( $id ) ) {
						$out['miss'][ $id ]     = $id;
						$out['hosts'][ $rel ] = basename( $rel );
					}
				}
				clean_post_cache( $id );   // thousands of pages are not held in memory
			}
		} while ( 100 === count( $ids ) );
		return array( 'n' => $out['n'], 'miss' => array_values( $out['miss'] ), 'gone' => array_values( $out['gone'] ), 'hosts' => array_values( $out['hosts'] ) );
	}

	/** @return string[] the addresses of the pictures a page shows */
	private static function pictures( string $html ): array {
		if ( ! preg_match_all( '/<img\b[^>]*?\bsrc\s*=\s*["\']([^"\']+)["\']/i', $html, $m ) ) {
			return array();
		}
		return array_values( array_unique( array_map( static function ( $u ) { return trim( html_entity_decode( $u, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ); }, $m[1] ) ) );
	}
}
