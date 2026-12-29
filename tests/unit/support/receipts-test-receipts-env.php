<?php
/**
 * The world around Receipts' test receipts, for test-receipts-privacy-view.php and test-receipts-served.php: the
 * platform's Privacy View and the Jobs app as far as Receipts asks them, the media store, people, Projects and photos.
 * Everything is made up. Load after receipts-wp-doubles.php. Not a test file itself.
 *
 * @package Zorderz\Tests
 */

/** The platform's class, as far as Receipts asks it (its own rules have their own tests). */
class ZDZ_Privacy_View {
	const UPLOAD_GONE = 'data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20width=%2240%22%3E%3C/svg%3E';
	public static $on      = array();
	public static $partner = 0;
	public static $gone    = '/gone.svg';
	public static function is_on( $uid = null ) { return ! empty( self::$on[ null === $uid ? get_current_user_id() : (int) $uid ] ); }
	public static function dm_partner() { return self::$partner; }
	public static function mask_prose( $s ) { return (string) $s; }
	public static function gone_url() { return self::$gone; }
	public static function test_mark() { return 'Test Customer'; }
	public static function is_test_name( $name ) { return 1 === preg_match( '/(?<![\p{L}\p{N}])test customer(?![\p{L}\p{N}])/iu', (string) $name ); }
	public static function no_uploads( $s ) { return (string) preg_replace( '#(?:(?:https?:)?//[A-Za-z0-9.\-]+)?/wp-content/uploads/[^\s"\'<>()\\\\]+#', self::$gone, (string) $s ); }
	public static function clean_image( $path, $mime ) { return is_readable( $path ) ? 'REDRAWN:' . basename( $path ) : ''; }
	/** Marks what passed it, so a test can see that the mask was kept. */
	public static function filter_output( $buf, $phase = 0 ) {
		if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) {
			return '';
		}
		return ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ? 'MASKED:' . $buf : $buf;
	}
}

/** The Jobs app. A Project's id is text; a job's is a number. */
class ZRCPT_Test_Jobs {
	public static $projects   = array();
	public static $jobs       = array();   // project id => job ids
	public static $hidden     = array();   // project ids the viewer may not open
	public static $confirmed  = array();   // job id => media ids
}
class Zjob_Project {
	public static function get( string $id ) { return ZRCPT_Test_Jobs::$projects[ $id ] ?? null; }
	public static function jobs_for( string $id ) { return array_map( static function ( $j ) { return array( 'id' => (string) $j ); }, ZRCPT_Test_Jobs::$jobs[ $id ] ?? array() ); }
	public static function list_for( int $uid, array $args = array() ) { return array_values( array_map( static function ( $p ) { return array( 'id' => $p['id'], 'human_code' => $p['human_code'] ); }, ZRCPT_Test_Jobs::$projects ) ); }
}
class Zjob_Project_Visibility {
	public static function may_view_project( int $uid, array $project ) { return ! in_array( $project['id'], ZRCPT_Test_Jobs::$hidden, true ); }
}
class ZJOB_Handoff {
	public static function get( $job ) { foreach ( ZRCPT_Test_Jobs::$jobs as $list ) { if ( in_array( (int) $job, $list, true ) ) { return array( 'id' => (int) $job, 'estimate_id' => 0 ); } } return null; }
}
class Zdz_Flow_Refs {
	public static function get( $kind, $what, $id ) { foreach ( ZRCPT_Test_Jobs::$jobs as $pid => $list ) { if ( in_array( (int) $id, $list, true ) ) { return $pid; } } return null; }
}
class ZJOB_Photos {
	public static function for_jobs( array $jobs, array $opts = array() ) {
		$out = array();
		foreach ( $jobs as $j ) { $out[ (int) $j['id'] ] = array_map( static function ( $m ) { return array( 'media_id' => $m, 'confidence' => 'confirmed' ); }, ZRCPT_Test_Jobs::$confirmed[ (int) $j['id'] ] ?? array() ); }
		return $out;
	}
}
/** The media store: a photo's address is the photo server's. */
class ZDZ_User_Media {
	const TABLE = 'zdz_user_media';
	public static function secure_url( $row, $size = 'full' ) { return home_url( '/?zdz_media=' . (int) $row['id'] . '&t=' . $row['share_token'] . ( 'thumb' === $size ? '&s=thumb' : '' ) ); }
}

/** The database: the media store's rows, a receipt by its link, and the day's counts in the options table. */
class ZRCPT_Test_DB {
	public $prefix     = 'wp_';
	public $options    = 'wp_options';
	public $posts      = 'wp_posts';
	public $postmeta   = 'wp_postmeta';
	public $last_error = '';
	public $away       = false;      // the options table cannot be read or written
	public $rows       = array();    // the counts
	public $media      = array();    // id => row
	public $log        = array();
	public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }
	public function prepare( $q, ...$a ) {
		return preg_replace_callback( '/%d|%s/', static function ( $m ) use ( &$a ) {
			$v = array_shift( $a );
			return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
		}, $q );
	}
	private function gone( string $q ): bool {
		$this->last_error = $this->away && false !== strpos( $q, 'wp_options' ) ? 'away' : '';
		return '' !== $this->last_error;
	}
	public function query( $q ) {
		$this->log[] = $q;
		if ( $this->gone( $q ) ) {
			return false;
		}
		if ( preg_match( "/^INSERT IGNORE INTO `wp_options` \(`option_name`, `option_value`, `autoload`\) VALUES \('([^']+)', '0', 'off'\)$/", $q, $m ) ) {
			if ( isset( $this->rows[ $m[1] ] ) ) {
				return 0;
			}
			$this->rows[ $m[1] ] = '0';
			return 1;
		}
		if ( preg_match( "/^UPDATE `wp_options` SET `option_value` = CAST\(`option_value` AS UNSIGNED\) \+ 1 WHERE `option_name` = '([^']+)' AND CAST\(`option_value` AS UNSIGNED\) < (\d+)$/", $q, $m ) ) {
			if ( ! isset( $this->rows[ $m[1] ] ) || (int) $this->rows[ $m[1] ] >= (int) $m[2] ) {
				return 0;
			}
			$this->rows[ $m[1] ] = (string) ( (int) $this->rows[ $m[1] ] + 1 );
			return 1;
		}
		if ( preg_match( "/^DELETE FROM `wp_options` WHERE `option_name` LIKE '([^']+)' AND `option_name` NOT LIKE '([^']+)'$/", $q, $m ) ) {
			$like = rtrim( stripslashes( stripslashes( $m[1] ) ), '%' );
			$keep = ltrim( stripslashes( stripslashes( $m[2] ) ), '%' );
			foreach ( array_keys( $this->rows ) as $n ) {
				if ( 0 === strpos( $n, $like ) && substr( $n, -strlen( $keep ) ) !== $keep ) {
					unset( $this->rows[ $n ] );
				}
			}
			return 1;
		}
		return 0;
	}
	public function get_var( $q ) {
		$this->log[] = $q;
		if ( $this->gone( $q ) ) {
			return null;
		}
		if ( preg_match( "/^SELECT `option_value` FROM `wp_options` WHERE `option_name` = '([^']+)'$/", $q, $m ) ) {
			return $this->rows[ $m[1] ] ?? null;
		}
		if ( preg_match( "/FROM wp_posts p INNER JOIN wp_postmeta m .* p\.post_type = '([a-z_]+)' AND p\.post_status = 'publish' AND m\.meta_value = '([a-z\-]+)'/", $q, $m ) ) {
			foreach ( ZRCPT_Test_WP::$posts as $id => $p ) {
				if ( $m[1] === $p->post_type && 'publish' === $p->post_status && $m[2] === (string) get_post_meta( $id, '_share_token', true ) ) {
					return (string) $id;
				}
			}
		}
		return null;
	}
	public function get_results( $q, $o = null ) {
		$this->log[] = $q;
		if ( preg_match( '/FROM wp_zdz_user_media WHERE id IN \(([\d,]+)\)/', $q, $m ) ) {
			return array_values( array_intersect_key( $this->media, array_flip( array_map( 'intval', explode( ',', $m[1] ) ) ) ) );
		}
		if ( preg_match( "/FROM wp_zdz_user_media WHERE media_type = 'photo' AND meta_json LIKE '%(.+?)%'/", $q, $m ) ) {
			$like = stripslashes( stripslashes( $m[1] ) );
			return array_values( array_filter( $this->media, static function ( $r ) use ( $like ) { return false !== strpos( (string) $r['meta_json'], $like ); } ) );
		}
		return array();
	}
	public function get_row( $q, $o = null ) { return null; }
	public function get_col( $q ) { return array(); }
}

/** People, Projects and photos, all made up. */
final class ZRCPT_Test_World {
	const ACCOUNT  = 41;
	const OTHER    = 43;   // another account in Privacy View
	const ADMIN    = 7;
	const STAFF    = 9;
	const TEST     = '01J8ZQ4T7M0000000000000001';
	const REAL     = '01J8ZQ4T7M0000000000000002';
	const HIDDEN   = '01J8ZQ4T7M0000000000000003';   // a test the account may not open
	const SITE     = 'https://app.example.com';
	const CDN      = 'https://cdn.example.com';
	const UPLOADS  = '/wp-content/uploads';
	const MONTH    = '2026/03';
	public static $files = array();

	public static function make(): void {
		$GLOBALS['wpdb'] = new ZRCPT_Test_DB();
		ZDZ_Privacy_View::$on      = array( self::ACCOUNT => true, self::OTHER => true );
		ZDZ_Privacy_View::$partner = self::ADMIN;
		foreach ( array( self::ACCOUNT => 'Robin Example', self::OTHER => 'Morgan Example', self::ADMIN => 'Alex Example', self::STAFF => 'Sam Example' ) as $id => $name ) {
			ZRCPT_Test_WP::$users[ $id ] = array( 'display_name' => $name, 'user_login' => 'user' . $id, 'user_email' => 'user' . $id . '@example.com', 'roles' => array( 'zdz_admin' ) );
			ZRCPT_Test_WP::$caps[ $id ]  = array( 'manage_options', 'edit_pages' );
		}
		ZRCPT_Test_WP::$options['zrcpt_approval_cutoff_gmt']   = '2026-01-01 00:00:00';
		ZRCPT_Test_WP::$options['zrcpt_options']               = array( 'cdn_base_url' => self::CDN );
		ZRCPT_Test_WP::$options['zrcpt_privacy_view_mode'] = 'test';

		$n           = 1772000000000;
		self::$files = array(
			'one'       => "photo-$n.jpg",                 // the Camera's, taken for the test job
			'one-small' => "photo-$n-300x225.jpg",         // a size WordPress made of it
			'two'       => 'photo-' . ( $n + 1 ) . '.jpg', // the Camera's too; no stored token
			'both'      => 'photo-' . ( $n + 2 ) . '.jpg', // confirmed on the test job, taken for a real one
			'heic'      => 'photo-' . ( $n + 3 ) . '.heic',
			'used'      => 'photo-' . ( $n + 4 ) . '.jpg', // on the test job, and already on a real receipt
			'upload'    => "IMG_$n.jpg",                   // uploaded for the test job, no attachment
			'elsewhere' => 'photo-' . ( $n + 6 ) . '.jpg', // another test Project's own
			'real'      => 'photo-' . ( $n + 9 ) . '.jpg', // a real customer's
		);
		foreach ( self::$files as $k => $f ) {
			file_put_contents( ZRCPT_Test_WP::$uploads . '/' . self::MONTH . '/' . $f, 'BYTES-' . $k );
		}
		$token = str_repeat( 'a1', 16 );
		$photo = static function ( int $id, int $att, string $day, array $more = array() ) use ( $token ) {
			return $more + array( 'id' => $id, 'user_id' => 9, 'wp_attachment_id' => $att, 'source_app' => 'zdz-camera', 'source_ref' => '', 'file_url' => '', 'captured_at' => $day, 'created_at' => $day, 'gps_lat' => null, 'gps_lng' => null, 'meta_json' => '{"job_id":601,"other":1}', 'share_token' => $token, 'updated_at' => $day );
		};
		$GLOBALS['wpdb']->media = array(
			301 => $photo( 301, 901, '2026-03-20 09:15:00' ),
			302 => $photo( 302, 902, '2026-03-20 09:20:00', array( 'share_token' => '' ) ),
			303 => $photo( 303, 903, '2026-03-20 09:25:00', array( 'meta_json' => '{"job_id":602}' ) ),
			304 => $photo( 304, 904, '2026-03-20 09:30:00' ),
			305 => $photo( 305, 905, '2026-03-20 09:35:00' ),
			306 => $photo( 306, 0, '2026-03-19 16:00:00', array( 'source_app' => 'jobs', 'source_ref' => 'jobphoto:601', 'meta_json' => '', 'file_url' => self::SITE . self::UPLOADS . '/' . self::MONTH . '/' . self::$files['upload'] ) ),
			307 => $photo( 307, 907, '2026-03-20 09:40:00', array( 'meta_json' => '{"job_id":6012}' ) ),   // "job_id":601 is also how 6012 starts
			399 => $photo( 399, 999, '2026-03-21 10:00:00', array( 'meta_json' => '{"job_id":602}' ) ),
		);
		foreach ( array( 901 => 'one', 902 => 'two', 903 => 'both', 904 => 'heic', 905 => 'used', 907 => 'elsewhere', 999 => 'real' ) as $att => $k ) {
			ZRCPT_Test_WP::$meta[ $att ]['_wp_attached_file'] = self::MONTH . '/' . self::$files[ $k ];
			foreach ( $GLOBALS['wpdb']->media as $id => $r ) {
				if ( $att === $r['wp_attachment_id'] ) {
					$GLOBALS['wpdb']->media[ $id ]['file_url'] = self::SITE . self::UPLOADS . '/' . self::MONTH . '/' . self::$files[ $k ];
				}
			}
		}
		ZRCPT_Test_WP::$meta[901]['_wp_attachment_metadata'] = array( 'sizes' => array( 'medium' => array( 'file' => self::$files['one-small'] ) ) );

		$project = static function ( string $id, string $code, string $name, string $address ) {
			return array( 'id' => $id, 'human_code' => $code, 'customer' => array( 'name' => $name, 'business' => '', 'address' => $address ) );
		};
		ZRCPT_Test_Jobs::$projects  = array(
			self::TEST   => $project( self::TEST, 'PRJ-1001', 'Test Customer Jordan &amp; Co', '12 Example Lane, Springfield' ), // as Jobs gives it: escaped
			self::REAL   => $project( self::REAL, 'PRJ-1002', 'Riley Example', '200 Sample Road, Northtown' ),
			self::HIDDEN => $project( self::HIDDEN, 'PRJ-1003', 'Test Customer Casey', '14 Example Lane, Springfield' ),
		);
		ZRCPT_Test_Jobs::$jobs      = array( self::TEST => array( 601 ), self::REAL => array( 602 ), self::HIDDEN => array( 6012 ) );
		ZRCPT_Test_Jobs::$hidden    = array( self::HIDDEN );
		ZRCPT_Test_Jobs::$confirmed = array( 601 => array( 301, 303, 306 ) );

		// one real receipt, approved and sent, that carries a photo of its own
		$html = ZRCPT_Finalize::sanitize( '<p>A customer\'s receipt</p><div class="gallery"><div class="gallery-item"><img src="' . self::SITE . self::UPLOADS . '/' . self::MONTH . '/' . self::$files['real'] . '"></div></div>' );
		ZRCPT_Test_WP::post( 101, array( '_receipt_html' => $html, '_share_token' => 'amber-river-stone-lake', '_zrcpt_sanitized' => ZRCPT_Receipt::SANITIZE_REV . ':' . hash( 'sha256', $html ), '_approved_at' => '2026-03-02 12:00:00', '_created_by' => self::STAFF, '_address_short' => '200 Sample Road', '_source_media_ids' => array( 905, 999 ), '_fb_doc_numbers' => array( '__many' => array( '111' ) ) ), array( 'post_name' => '200-sample-road' ) );
	}

	public static function file( string $k ): string { return self::MONTH . '/' . self::$files[ $k ]; }

	/** The person is signed in, and nothing remembered from another. */
	public static function as_user( int $uid ): void {
		ZRCPT_Test_WP::$uid = $uid;
		ZRCPT_Privacy_View::flush_memo();
		ZRCPT_Houses::flush_memo();
	}

	/** One admin-ajax request as WordPress runs it: the lock on admin_init, then the handler. array( where, ok, data ). */
	public static function ajax( string $action, array $fields, int $uid ): array {
		self::as_user( $uid );
		ZRCPT_Test_WP::$ajax = true;
		$_POST               = wp_slash( array( 'action' => $action, 'nonce' => 'nonce' ) + $fields );
		$_REQUEST            = $_POST;
		$_GET                = array();
		$lock                = ZRCPT_Test_WP::run( array( 'ZRCPT_Privacy_View', 'guard' ) );
		$out                 = array( 'none', null, null );
		if ( 'none' !== $lock[0] ) {
			$out = array( 'lock', 'ok' === $lock[0], $lock[1] );
		} elseif ( isset( ZRCPT_Privacy_View::FIELDS[ $action ] ) ) {
			$r   = ZRCPT_Test_WP::run( array( 'ZRCPT_Privacy_View', 'handle' ) );
			$out = array( 'handler', 'ok' === $r[0], $r[1] );
		}
		ZRCPT_Test_WP::$ajax = false;
		$_POST               = array();
		$_REQUEST            = array();
		return $out;
	}

	public static function said( array $r ): string { return is_array( $r[2] ) ? (string) ( $r[2]['message'] ?? '' ) : (string) $r[2]; }
}
