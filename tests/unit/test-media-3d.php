<?php
/**
 * Media's 3D files, run through the shipped class and its real request handlers. The gateway answers from here.
 *
 *   1  who may add them: nobody until an administrator turns it on and the gateway is set up; never the shared device, an
 *      account in Privacy View, Demo Mode or a staging copy;
 *   2  begin: what may be sent, the ticket (as the gateway reads it), one record per upload, a day's limit;
 *   3  done: only the person who began it, only once the gateway holds the whole file sealed; the preview and one private
 *      row, never two for one file;
 *   4  what the page says it read is kept only as closed fields;
 *   5  the item: an hour to play, 15 minutes to open the original, nothing for anyone excluded; a photo is left alone;
 *   6  deleting: 30 days later, never a file something here still stands for, and tried again until the gateway answers;
 *   7  the settings: the page, the credentials entry and the Identity Pack, none of which ever shows the secret.
 *
 * Run: php tests/unit/test-media-3d.php
 */
require __DIR__ . '/support/media-3d-site.php';
foreach ( array( 'core-crypto', 'core-credentials', 'identity-pack', 'business-profile' ) as $m3_file ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-' . $m3_file . '.php';
}
require dirname( __DIR__, 2 ) . '/zorderz-apps/apps/media/app.php';

/** The options table and the media store's table, answered from the stand-in site's own data. */
final class Media3d_DB extends ZDZ_Test_Empty_DB {
	public $fails = false;
	private $ids  = array();
	private $last = 0;

	/** As WordPress stores a value: words as they are, a list serialized. */
	private static function stored( $v ): string { return is_array( $v ) ? serialize( $v ) : (string) $v; }

	public function get_var( $sql ) {
		$this->last_error = $this->fails ? 'lost connection' : '';
		if ( preg_match( "/^SELECT option_value FROM wp_options WHERE option_name = '([^']+)' LIMIT 1$/", $sql, $m ) ) {
			return isset( $GLOBALS['zdz_test_options'][ $m[1] ] ) ? self::stored( $GLOBALS['zdz_test_options'][ $m[1] ] ) : null;
		}
		if ( preg_match( "/^SELECT id FROM wp_zdz_user_media WHERE source_ref = '([^']+)' LIMIT 1$/", $sql, $m ) ) {
			foreach ( $this->fails ? array() : ZDZ_User_Media::$rows as $id => $row ) {
				if ( $row['source_ref'] === $m[1] ) {
					return $id;
				}
			}
			return null;
		}
		throw new LogicException( 'An unexpected question: ' . $sql );
	}
	public function get_results( $sql, $out = null ) {
		if ( ! preg_match( "/^SELECT option_id, option_name, option_value FROM wp_options WHERE option_name LIKE '([^']+)%' AND option_id > (\d+) ORDER BY option_id LIMIT (\d+)$/", $sql, $m ) ) {
			throw new LogicException( 'An unexpected question: ' . $sql );
		}
		$this->ids = array_intersect_key( $this->ids, $GLOBALS['zdz_test_options'] );
		$rows      = array();
		foreach ( $GLOBALS['zdz_test_options'] as $name => $v ) {
			$this->ids[ $name ] = $this->ids[ $name ] ?? ++$this->last;
			if ( 0 === strpos( $name, stripslashes( stripslashes( $m[1] ) ) ) && $this->ids[ $name ] > (int) $m[2] ) {
				$rows[] = array( 'option_id' => $this->ids[ $name ], 'option_name' => $name, 'option_value' => self::stored( $v ) );
			}
		}
		return array_slice( $rows, 0, (int) $m[3] );
	}
}
function maybe_unserialize( $v ) { return is_string( $v ) && 0 === strpos( $v, 'a:' ) ? unserialize( $v, array( 'allowed_classes' => false ) ) : $v; } // sentinel:allow the test stand-in for WordPress's maybe_unserialize(); no objects
function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? $r['body'] : ''; }
$GLOBALS['wpdb'] = new Media3d_DB();

const M3_ADMIN = 1, M3_TECH = 7, M3_DEVICE = 9, M3_CUSTOMER = 12, M3_ACCOUNT = 60;
$GLOBALS['zdz_test_user_roles'] = array( M3_ADMIN => array( 'administrator' ), M3_TECH => array( 'zdz_tech' ), M3_DEVICE => array( 'zdz_general' ), M3_CUSTOMER => array( 'subscriber' ), M3_ACCOUNT => array( 'administrator' ) );
final class ZDZ_Media_Share { public static function is_kiosk( int $uid ): bool { return M3_DEVICE === $uid; } }

$secret  = 'example-secret-0123456789-abcdefghij';
$address = 'https://zdz-media-gate.example.workers.dev';
$GLOBALS['zdz_test_options'] = array();
$opt     = &$GLOBALS['zdz_test_options'];
$set     = static function ( array $o ) use ( &$opt ) { $opt = $o + $opt; ZML_3D::flush(); };
$ready   = array( 'zml_3d_gate_url' => $address . '/', 'zdz_core_media_gate_secret' => $secret );

/** The gateway: what it says it holds, and everything it was asked. */
$GLOBALS['m3_gate'] = array( 'asked' => array(), 'holds' => array(), 'answers' => 'yes' );
ZML_3D::$transport = static function ( $url, $args ) {
	$g      = &$GLOBALS['m3_gate'];
	$body   = json_decode( $args['body'] ?? 'null', true );
	$g['asked'][] = array( 'url' => $url, 'args' => $args, 'body' => $body );
	$json   = static function ( array $j, int $code = 200 ) { return array( 'response' => array( 'code' => $code ), 'body' => json_encode( $j ) ); };
	if ( 'down' === $g['answers'] ) {
		return new WP_Error( 'http_request_failed', 'no answer' );
	}
	if ( 'stranger' === $g['answers'] ) {
		return $json( array( 'ok' => false, 'error' => 'unauthorized' ), 401 );
	}
	if ( 'page' === $g['answers'] ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => '<html>not JSON</html>' );
	}
	if ( '/health' === substr( $url, -7 ) ) {
		return $json( array( 'ok' => true, 'service' => 'zdz-media-gate', 'version' => '1.0.0', 'ready' => array( 'bucket' => true, 'gate_secret' => true, 'mirror_secret' => false, 'kek' => true, 'origins' => true ) ) );
	}
	if ( 'delete' === $body['op'] ) {
		$had = isset( $g['holds'][ $body['k'] ] );
		unset( $g['holds'][ $body['k'] ] );
		return $json( array( 'ok' => true, 'deleted' => $had ) );
	}
	if ( 'stats' === $body['op'] ) {
		return $json( ( $g['stats'] ?? array() ) + array( 'ok' => true, 'objects' => 1234, 'bytes' => 3221225472, 'partial' => false ) );
	}
	return $json( isset( $g['holds'][ $body['k'] ] ) ? array( 'ok' => true, 'exists' => true ) + $g['holds'][ $body['k'] ] : array( 'ok' => true, 'exists' => false ) );
};
$asked = static function ( string $op ): array {
	$out = array();
	foreach ( $GLOBALS['m3_gate']['asked'] as $a ) {
		if ( ( $a['body']['op'] ?? '' ) === $op ) {
			$out[] = $a['body']['k'] ?? '';
		}
	}
	return $out;
};
/** Read a pass as the gateway does: its signature first, then its purpose. */
$open = static function ( string $token, string $purpose ) use ( $secret ) {
	list( $body, $sig ) = explode( '.', $token ) + array( '', '' );
	return hash_hmac( 'sha256', $purpose . '|' . $body, $secret ) === $sig ? json_decode( base64_decode( strtr( $body, '-_', '+/' ) ), true ) : null;
};
$grant  = static function ( string $url ) use ( $open, $address ) { return 0 === strpos( $url, $address . '/get?g=' ) ? $open( rawurldecode( substr( $url, strlen( $address . '/get?g=' ) ) ), 'get' ) : null; };
$record = static function ( string $prefix, string $key ) use ( &$opt ) { return $opt[ $prefix . md5( $key ) ] ?? null; };
$ask    = static function ( string $action, int $uid, array $post, ?array $poster = null ) {
	$GLOBALS['zdz_test_current_user'] = $uid;
	$_POST  = $post + array( 'nonce' => 'nonce-' . ZML_NONCE );
	$_FILES = $poster ? array( 'poster' => $poster ) : array();
	return m3_reply( static function () use ( $action ) { do_action( 'wp_ajax_' . $action ); } );
};
$picture = static function ( int $w = 1280, int $h = 960, ?string $bytes = null ): array {
	$b     = 'Media3d_Photo_Bytes';
	$bytes = $bytes ?? $b::jpeg( $b::frame( $w, $h ) );
	return array( 'name' => 'preview.jpg', 'type' => 'image/jpeg', 'error' => UPLOAD_ERR_OK, 'size' => strlen( $bytes ), 'tmp_name' => $b::file( $bytes ) );
};

/* ── 1  who may add 3D files ── */
$set( $ready );
m3_ok( ! ZML_3D::may_upload( M3_ADMIN ) && array( 'on' => false ) === ZML_3D::page_config( M3_ADMIN ), '1  off by default: not even an administrator, and the page is told nothing else', ZML_3D::page_config( M3_ADMIN ) );
$set( array( 'zml_3d_mode' => 'owners' ) );
m3_ok( ZML_3D::may_upload( M3_ADMIN ) && ! ZML_3D::may_upload( M3_TECH ), '1  administrators only: an administrator yes, a technician no' );
$set( array( 'zml_3d_mode' => 'team' ) );
m3_ok( ZML_3D::may_upload( M3_ADMIN ) && ZML_3D::may_upload( M3_TECH ), '1  everyone who uses the app: both' );
m3_ok( ! ZML_3D::may_upload( M3_DEVICE ) && ! ZML_3D::may_upload( 0 ) && ! ZML_3D::may_upload( M3_CUSTOMER ), '1  never the shared device, nobody, or an account that does not use the app' );
foreach ( array( 'http://zdz-media-gate.example.workers.dev', 'https://zdz-media-gate.example.workers.dev/?a=1', 'https://user@example.com', 'javascript:alert(1)', '' ) as $bad ) {
	$set( array( 'zml_3d_gate_url' => $bad ) );
	m3_ok( ! ZML_3D::configured() && ! ZML_3D::may_upload( M3_ADMIN ), '1  not an https address (' . $bad . '): not set up, so nobody' );
}
$set( $ready );
foreach ( array( '', 'too-short', str_repeat( 'a', 31 ), str_repeat( 'a b ', 10 ) ) as $bad ) {
	$set( array( 'zdz_core_media_gate_secret' => $bad ) );
	m3_ok( ! ZML_3D::configured() && '' === ZML_3D::grant( 'v1/2027/03/' . str_repeat( 'a', 32 ) . '.mov' ), '1  a secret of no use (' . strlen( $bad ) . ' characters): not set up, and no grant is made' );
}
$set( $ready + array( 'zml_3d_mode' => 'everyone' ) );
$set( array( 'zml_3d_mode' => 'everyone' ) );
m3_ok( 'off' === ZML_3D::mode(), '1  a word that is not one of the three reads as off' );
$set( $ready );
$set( array( 'zml_3d_mode' => 'team' ) );
$cfg = ZML_3D::page_config( M3_TECH );
m3_ok( true === $cfg['on'] && 8388608 === $cfg['part'] && 4294967296 === $cfg['max'] && 0 === strpos( $cfg['accept'], '.heic,.heif,.mov,' ) && false !== strpos( $cfg['scans'], '.ply' ) && false === strpos( $cfg['scans'], '.mov' ), '1  the page is told what may be picked, scans apart', $cfg );
final class ZDZ_Privacy_View { public static function is_on( $uid = null ) { return M3_ACCOUNT === ( null === $uid ? get_current_user_id() : (int) $uid ); } }
m3_ok( ! ZML_3D::may_upload( M3_ACCOUNT ) && ZML_3D::may_upload( M3_ADMIN ), '1  never an account in Privacy View, though it is an administrator' );
final class ZDZ_Kiosk_Demo { public static $on = false; public static function is_active(): bool { return self::$on; } }
final class ZDZ_Staging_Guard { public static $on = false; public static function is_active(): bool { return self::$on; } }
ZDZ_Kiosk_Demo::$on = true;
m3_ok( ! ZML_3D::may_upload( M3_ADMIN ), '1  never in Demo Mode' );
ZDZ_Kiosk_Demo::$on = false;
ZDZ_Staging_Guard::$on = true;
m3_ok( ! ZML_3D::may_upload( M3_ADMIN ), '1  never on a staging copy: it holds the live site\'s keys' );
ZDZ_Staging_Guard::$on = false;

/* ── 2  begin ── */
$begin = static function ( int $uid, string $name, $size = 1000 ) use ( $ask ) { return $ask( 'zml_3d_begin', $uid, array( 'name' => $name, 'size' => $size ) ); };
foreach ( array( 'photo-1001.jpg' => '.jpg', 'lamp.php' => '.php', 'noname' => 'no extension' ) as $name => $says ) {
	$r = $begin( M3_TECH, $name );
	m3_ok( $r && ! $r->ok && false !== strpos( (string) $r->data, '(' . $says . ')' ), '2  ' . $name . ' is not a 3D file this takes, and the words say which kind it is', $r ? $r->data : null );
}
foreach ( array( '0', '-5', '4294967297', '12.5', 'big', array( '5' ) ) as $size ) {
	$r = $begin( M3_TECH, 'IMG_1001.MOV', $size );
	m3_ok( $r && ! $r->ok && false !== strpos( (string) $r->data, '4 GB' ), '2  a size of ' . json_encode( $size ) . ' is refused' );
}
$r = $begin( M3_CUSTOMER, 'IMG_1001.MOV' );
m3_ok( $r && ! $r->ok, '2  someone who may not add 3D files is refused by the server too' );
$r = $ask( 'zml_3d_begin', M3_TECH, array( 'nonce' => 'nope', 'name' => 'IMG_1001.MOV', 'size' => 1000 ) );
m3_ok( $r && ! $r->ok && 403 === $r->status && ! preg_grep( '/^zml_3d_p_/', array_keys( $opt ) ), '2  a bad nonce is refused, and nothing is begun' );
$r = m3_reply( static function () { do_action( 'wp_ajax_nopriv_zml_3d_begin' ); } );
$s = m3_reply( static function () { do_action( 'wp_ajax_nopriv_zml_3d_done' ); } );
m3_ok( $r && $s && ! $r->ok && ! $s->ok && 403 === $r->status && 403 === $s->status, '2  nobody signed in: both are refused' );

$r = $begin( M3_TECH, 'IMG_1001.MOV', 26000000 );
$up = $r->data;
m3_ok( $r->ok && preg_match( ZML_3D::KEY_RE, $up['key'] ) && '.mov' === substr( $up['key'], -4 ) && 'spatial_video' === $up['kind'] && $address === $up['gate'], '2  a spatial video: a key of its own in the gateway\'s shape', $up );
$t = $open( $up['ticket'], 'up' );
m3_ok( array( 'p', 'k', 'n', 'ct', 'u', 'x' ) === array_keys( $t ) && 'up' === $t['p'] && $up['key'] === $t['k'] && 26000000 === $t['n'] && 'video/quicktime' === $t['ct'] && M3_TECH === $t['u'] && $t['x'] > time() && $t['x'] <= time() + 3600, '2  its ticket: this file, this size, this person, an hour; the type is the server\'s own', $t );
m3_ok( null === $open( $up['ticket'], 'get' ), '2  a ticket to add is not a grant to see' );
m3_ok( array( 'k' => $up['key'], 'u' => M3_TECH, 'n' => 26000000, 'm' => 'IMG_1001.MOV' ) === array_diff_key( $record( 'zml_3d_p_', $up['key'] ), array( 't' => 0 ) ), '2  the upload is remembered, in a record of its own' );
$a = $begin( M3_TECH, 'scan-shelf-A.PLY' )->data;
$b = $begin( M3_ADMIN, 'IMG_1002.HEIC' )->data;
m3_ok( 'scan' === $a['kind'] && 'application/octet-stream' === $open( $a['ticket'], 'up' )['ct'] && 'spatial_photo' === $b['kind'] && $record( 'zml_3d_p_', $a['key'] ) && $record( 'zml_3d_p_', $b['key'] ) && $record( 'zml_3d_p_', $up['key'] ), '2  three uploads at once: three records, none written over' );
$GLOBALS['zdz_test_user_meta'][ M3_TECH ]['zml_3d_day'] = array( 'd' => current_time( 'Y-m-d' ), 'n' => 300 );
$r = $begin( M3_TECH, 'IMG_1003.MOV' );
m3_ok( $r && ! $r->ok && false !== strpos( (string) $r->data, 'tomorrow' ), '2  a day\'s limit of uploads begun' );
$GLOBALS['zdz_test_user_meta'][ M3_TECH ]['zml_3d_day'] = array( 'd' => '2027-01-01', 'n' => 300 );
m3_ok( $begin( M3_TECH, 'IMG_1003.MOV' )->ok, '2  a new day counts from nothing' );
m3_ok( ! preg_match( ZML_3D::KEY_RE, 'v1/2027/03/' . str_repeat( 'a', 32 ) . ".mov\n" ) && '' === ZML_3D::grant( '../wp-config.php' ), '2  a key with a line break after it, or a path, is no key' );

// The gateway's own test vectors (gateway/contract-vectors.json): the two sides sign alike, byte for byte.
m3_ok( 'ef60bc83489b615d9528fd4c3f9358d76733676f4dea641b7bb6fb5bc0b23b1d' === ZML_3D::sign( '1700000000', str_repeat( 'A', 32 ), '{"op":"stats"}' ), '2  a request is signed as the gateway checks it' );
$token = ZML_3D::token( 'up', array( 'k' => 'v1/2026/01/0123456789abcdef0123456789abcdef.mov', 'n' => 20971520, 'ct' => 'video/quicktime', 'u' => 7, 'x' => 4102444800 ) );
m3_ok( '.ebc76b9f5cf4b55f5c0d15c178214fc4c9ddc9172c610e7cb29f94704570d65b' === strstr( $token, '.' ), '2  a ticket is signed as the gateway checks it', $token );

/* ── 3  done ── */
$facts = array( 'views' => 2, 'baseline_mm' => 19.24, 'fov_deg' => 63.4, 'duration_ms' => 12500, 'sound' => true, 'model' => 'Phone Model 12', 'codec' => 'hvc1', 'frame' => '1920x1080', 'location' => true, 'other' => '<b>' );
$post  = array( 'key' => $up['key'], 'inspect' => json_encode( $facts ), 'note' => 'Shelf A <b>from the yard</b>', 'batch_id' => 'batch_3d_1001', 'batch_seq' => '0', 'batch_count' => '2', 'captured_at' => '2027-03-09 09:15:00', 'gps_lat' => '10.25', 'gps_lng' => '20.5' );
$done  = static function ( int $uid, array $p, ?array $poster ) use ( $ask ) { return $ask( 'zml_3d_done', $uid, $p, $poster ); };
$gate  = &$GLOBALS['m3_gate'];
$no    = static function ( $r, string $why ) { m3_ok( $r && ! $r->ok && ! ZDZ_User_Media::$rows && ! $GLOBALS['m3_att'], '3  ' . $why . ': refused, and nothing is kept', $r ? $r->data : null ); };
$whole = array( 'n' => 26000000, 'c' => 26006352, 'sealed' => true );
$gate['holds'][ $up['key'] ] = $whole;
$no( $done( M3_ADMIN, $post, $picture() ), 'someone else\'s upload, even for an administrator' );
$no( $done( M3_TECH, array( 'key' => 'v1/2027/03/' . str_repeat( 'a', 32 ) . '.mov' ) + $post, $picture() ), 'a key that was never begun' );
$no( $done( M3_TECH, array( 'key' => array( $up['key'] ) ) + $post, $picture() ), 'a list where a key belongs' );
foreach ( array( 'does not hold it' => null, 'holds less of it' => array( 'n' => 1000 ) + $whole, 'holds it unsealed' => array( 'sealed' => false ) + $whole ) as $why => $holds ) {
	$gate['holds'] = $holds ? array( $up['key'] => $holds ) : array();
	$no( $done( M3_TECH, $post, $picture() ), 'the gateway ' . $why );
}
$gate['holds'][ $up['key'] ] = $whole;
foreach ( array( 'down', 'stranger', 'page' ) as $how ) {
	$gate['answers'] = $how;
	$no( $done( M3_TECH, $post, $picture() ), 'the gateway answers nothing of use (' . $how . ')' );
}
$gate['answers'] = 'yes';
$no( $done( M3_TECH, $post, null ), 'no preview' );
$no( $done( M3_TECH, $post, $picture( 0, 0, 'words, not a picture' ) ), 'a preview that is not a picture' );
$no( $done( M3_TECH, $post, $picture( 8000, 6000 ) ), 'a preview far bigger than the page draws' );
$no( $done( M3_TECH, $post, array( 'size' => 3145729 ) + $picture() ), 'a preview over its limit' );
m3_ok( null !== $record( 'zml_3d_p_', $up['key'] ), '3  and the upload is still there for Try again' );

$gate['asked'] = array();
$r    = $done( M3_TECH, $post, $picture() );
$row  = ZDZ_User_Media::last();
$last = end( $gate['asked'] );
$h    = $last['args']['headers'];
m3_ok( $r && $r->ok && 'spatial_video' === $row['media_type'] && '3d:' . $up['key'] === $row['source_ref'] && 'IMG_1001.MOV' === $row['filename'] && M3_TECH === $row['user_id'] && 'zdz-media' === $row['source_app'], '3  one row: the kind, the file it stands for, its name, its person', $r ? $r->data : null );
m3_ok( 'private' === $row['privacy'], '3  private until its owner shares it, as any photo added in Media' );
m3_ok( $address . '/site' === $last['url'] && 'POST' === $last['args']['method'] && 0 === $last['args']['redirection'] && 'body' === $last['args']['data_format'] && ZML_3D::sign( $h['X-Zdz-Time'], $h['X-Zdz-Nonce'], $last['args']['body'] ) === $h['X-Zdz-Sig'] && preg_match( '/^[A-Za-z0-9_-]{32}\z/', $h['X-Zdz-Nonce'] ) && abs( time() - (int) $h['X-Zdz-Time'] ) < 5, '3  the site\'s question to the gateway is signed over its exact body, and never follows a redirect', $h );
$d3 = $row['meta']['d3'];
m3_ok( $up['key'] === $d3['key'] && 26000000 === $d3['n'] && 'video/quicktime' === $d3['ct'] && 2.0 === $d3['views'] && 19.24 === $d3['baseline_mm'] && true === $d3['sound'] && 'Phone Model 12' === $d3['model'] && ! isset( $d3['other'] ), '3  what the file holds, in closed fields; the size is the site\'s own', $d3 );
m3_ok( '2027-03-09 09:15:00' === $row['captured_at'] && 10.25 === $row['gps_lat'] && 20.5 === $row['gps_lng'] && 'file' === $row['meta']['geo_source'] && 'batch_3d_1001' === $row['meta']['batch']['id'] && 2 === $row['meta']['batch']['count'] && 'Shelf A from the yard' === $row['description'], '3  the file\'s own time and place, its batch, and the note as plain words' );
$att = (int) $row['wp_attachment_id'];
m3_ok( $up['key'] === get_post_meta( $att, '_zml_3d_key', true ) && 1 === count( $GLOBALS['m3_att'] ) && 'image/jpeg' === $GLOBALS['m3_att'][ $att ]['mime'], '3  WordPress keeps the preview alone, marked with the file it stands for' );
m3_ok( null === $record( 'zml_3d_p_', $up['key'] ) && true === $r->data['item']['is_video'] && 'batch_3d_1001' === $r->data['batch_id'], '3  the upload is crossed off, and the page is given the item, ready to play' );
$r = $done( M3_TECH, $post, $picture() );
m3_ok( $r && $r->ok && 41 === $r->data['item']['id'] && 1 === count( ZDZ_User_Media::$rows ) && 1 === count( $GLOBALS['m3_att'] ), '3  the same save again (its answer was lost): the same item, and nothing twice', $r ? $r->data : null );
m3_ok( ! $done( M3_ADMIN, $post, $picture() )->ok, '3  that file is not saved again for anyone else' );

$gate['holds'][ $b['key'] ] = array( 'n' => 1000, 'c' => 1016, 'sealed' => true );
ZDZ_User_Media::$fails = true;
$GLOBALS['m3_deleted'] = array();
$r = $done( M3_ADMIN, array( 'key' => $b['key'] ) + $post, $picture() );
m3_ok( $r && ! $r->ok && 1 === count( $GLOBALS['m3_deleted'] ) && ! preg_grep( '/^zml_3d_d_/', array_keys( $opt ) ) && null !== $record( 'zml_3d_p_', $b['key'] ), '3  the row could not be saved: the preview goes, and the stored file stays for Try again' );
ZDZ_User_Media::$fails = false;
$r = $done( M3_ADMIN, array( 'key' => $b['key'], 'captured_at' => '2027-13-41 99:99:99', 'gps_lat' => '95', 'batch_id' => '<x>' ) + $post, $picture() );
$row = ZDZ_User_Media::last();
m3_ok( $r && $r->ok && '' === $row['captured_at'] && '' === $row['gps_lat'] && '' === $row['gps_lng'] && preg_match( '/^batch_3d_[0-9a-f]{16}\z/', $row['meta']['batch']['id'] ) && false === $row['meta']['d3']['sound'], '3  Try again saves it; an impossible date or place is none; a photo has no sound, whatever the page says', $row['captured_at'] );

/* ── 4  what the page read, in closed fields ── */
$keep = array( 'ZML_3D', 'clean_inspect' );
m3_ok( array( 'sound' => false ) === $keep( json_encode( array( 'views' => 3, 'baseline_mm' => -1, 'fov_deg' => 400, 'model' => 'Phone"><img src=x>', 'codec' => 'hvc1x', 'frame' => '1920x1080;', 'points' => 'many', 'format' => "PLY\n" ) ), 'scan' ), '4  numbers out of range, and words that are not of the shape, are dropped' );
m3_ok( array( 'sound' => false ) === $keep( str_repeat( 'x', 5000 ), 'scan' ) && array( 'sound' => false ) === $keep( array( 'views' => 2 ), 'scan' ) && array( 'sound' => false ) === $keep( '[1,2]', 'scan' ), '4  too long, not text, or not a set of fields: nothing is kept' );

/* ── 5  the item the page is given ── */
$video = ZDZ_User_Media::get_by_id( 41 );
$it    = zml_shape_item( $video, M3_TECH );
$play  = $grant( $it['file_url'] );
$get   = $grant( $it['d3']['open'] );
m3_ok( true === $it['is_video'] && 12500 === $it['duration_ms'] && $up['key'] === $play['k'] && ! isset( $play['dl'] ) && $play['x'] > time() + 3500 && $play['x'] <= time() + 3600, '5  a 3D video plays from the store for an hour', $play );
m3_ok( 1 === $get['dl'] && 'IMG_1001.MOV' === $get['nm'] && $get['x'] <= time() + 900, '5  its original downloads under its own name, for 15 minutes', $get );
m3_ok( false === $it['can_rotate'] && false === $it['can_mark'] && '3D video, both eyes · lenses 19.2 mm apart · Phone Model 12 · 24.8 MB' === $it['d3']['label'], '5  it is not turned or drawn on, and one line says what it holds', $it['d3']['label'] );
$none = static function ( array $i ) { return false === $i['is_video'] && '' === $i['d3']['open'] && false === strpos( (string) json_encode( $i ), 'get?g=' ); };
ZDZ_Kiosk_Demo::$on = true;
$demo = zml_shape_item( $video, M3_TECH );
ZDZ_Kiosk_Demo::$on = false;
m3_ok( $none( zml_shape_item( $video, M3_ACCOUNT ) ) && $none( zml_shape_item( $video, M3_DEVICE ) ) && $none( $demo ), '5  an account in Privacy View, the shared device and Demo Mode are given no address of the file anywhere' );
$scan = zml_shape_item( array( 'media_type' => 'scan', 'meta_json' => json_encode( array( 'd3' => array( 'key' => $a['key'], 'points' => 1234567, 'n' => 2048 ) ) ), 'filename' => "scan \"A\".ply\r\n" ) + $video, M3_TECH );
m3_ok( false === $scan['is_video'] && '3D scan, 1,234,567 points · 2 KB' === $scan['d3']['label'] && $video['file_url'] === $scan['file_url'] && 'scan _A_.ply__' === $grant( $scan['d3']['open'] )['nm'], '5  a scan shows its preview; its name is safe in an address', $scan['d3'] );
m3_ok( '3D photo, with depth · lenses 12 mm apart' === ZML_3D::label( 'spatial_photo', array( 'views' => 1, 'depth' => true, 'baseline_mm' => 12.02 ) ) && '3D video (one view found)' === ZML_3D::label( 'spatial_video', array() ), '5  the line says what is missing, too' );
m3_ok( 'Flat video, one view · Phone Model 12' === ZML_3D::label( 'spatial_video', array( 'views' => 1, 'flat' => true, 'baseline_mm' => 19.2, 'model' => 'Phone Model 12' ) ) && 'Flat photo, no 3D in it' === ZML_3D::label( 'spatial_photo', array( 'views' => 1, 'flat' => true ) ) && '3D video (one view found)' === ZML_3D::label( 'spatial_video', array( 'views' => 1, 'flat' => false ) ) && 'Flat video, one view' === ZML_3D::label( 'spatial_video', array( 'flat' => true ) ), '5  one with no 3D in it is called flat, and the lenses say nothing then' );
m3_ok( array( true, false, false, false, false ) === array_map( static function ( $a ) { return ZML_3D::is_flat( ...$a ); }, array( array( 'spatial_photo', array( 'flat' => true ) ), array( 'spatial_photo', array( 'views' => 1, 'depth' => true ) ), array( 'spatial_video', array( 'views' => 1 ) ), array( 'spatial_video', array( 'flat' => false ) ), array( 'scan', array( 'views' => 1, 'flat' => true ) ) ) ), '5  only what the page found flat is called so, and a scan never is' );
m3_ok( true === ZML_3D::clean_inspect( '{"views":1,"flat":1}', 'spatial_video' )['flat'] && ! isset( ZML_3D::clean_inspect( '{"flat":1}', 'scan' )['flat'] ) && ! isset( ZML_3D::clean_inspect( '{}', 'spatial_photo' )['flat'] ), '5  what the page says of it is kept as yes or no' );
$photo = zml_shape_item( array( 'media_type' => 'photo', 'meta_json' => $video['meta_json'] ) + $video, M3_TECH );
m3_ok( ! isset( $photo['d3'] ) && true === $photo['can_rotate'] && $video['file_url'] === $photo['file_url'], '5  a photo is left as it is, whatever is beside it' );
$turn = static function () { $GLOBALS['zdz_test_current_user'] = M3_TECH; $_POST = array( 'nonce' => 'nonce-' . ZML_NONCE, 'media_id' => 41, 'cw' => 90 ); return m3_reply( 'zml_ajax_rotate' ); };
$no3d = $turn();
ZDZ_User_Media::$rows[41]['media_type'] = 'photo';
$yes  = $turn();
ZDZ_User_Media::$rows[41]['media_type'] = 'spatial_video';
m3_ok( $no3d && ! $no3d->ok && 'Only photos can be rotated.' === $no3d->data && $yes && $yes->ok, '5  the server turns a photo, and never a 3D file\'s preview', $no3d ? $no3d->data : null );

/* ── 6  deleting ── */
$gate['asked'] = array();
$day   = 86400;
$queue = static function ( string $key, int $due, int $tries = 0 ) use ( &$opt ) { $opt[ 'zml_3d_d_' . md5( $key ) ] = array( 'k' => $key, 'due' => $due, 'tries' => $tries ); };
$key   = static function ( string $c ) { return 'v1/2027/03/' . str_repeat( $c, 32 ) . '.mov'; };
wp_delete_attachment( $att, true );
unset( ZDZ_User_Media::$rows[41] );
$q = $record( 'zml_3d_d_', $up['key'] );
m3_ok( ! $gate['asked'] && $q && $q['due'] > time() + 30 * $day - 10 && $q['due'] <= time() + 30 * $day, '6  its preview deleted: the file is to go in 30 days, so a mistake can be put right', $q );
wp_delete_attachment( media_handle_upload( 'poster' ), true );
m3_ok( 1 === count( preg_grep( '/^zml_3d_d_/', array_keys( $opt ) ) ), '6  any other picture deleted: nothing to do' );
ZML_3D::daily();
m3_ok( ! $gate['asked'] && $record( 'zml_3d_d_', $up['key'] ), '6  before the 30 days, nothing is deleted' );
$queue( $up['key'], time() - 1 );
ZDZ_Staging_Guard::$on = true;
ZML_3D::daily();
m3_ok( ! $gate['asked'], '6  a staging copy never deletes from the live store' );
ZDZ_Staging_Guard::$on = false;
$gate['answers'] = 'down';
ZML_3D::daily();
m3_ok( 1 === $record( 'zml_3d_d_', $up['key'] )['tries'], '6  the gateway is down: kept for the next day' );
$gate['answers'] = 'yes';
$gate['asked']   = array();
ZML_3D::daily();
m3_ok( array( $up['key'] ) === $asked( 'delete' ) && null === $record( 'zml_3d_d_', $up['key'] ) && ! isset( $gate['holds'][ $up['key'] ] ), '6  the next day it is deleted, and crossed off' );

$opt[ 'zml_3d_p_' . md5( $key( 'b' ) ) ] = array( 'k' => $key( 'b' ), 'u' => M3_TECH, 't' => time() - 3 * $day, 'n' => 5, 'm' => 'x.mov' );
$opt[ 'zml_3d_p_' . md5( $key( 'c' ) ) ] = array( 'k' => $key( 'c' ), 'u' => M3_TECH, 't' => time() - 3600, 'n' => 5, 'm' => 'x.mov' );
$opt[ 'zml_3d_p_' . md5( $b['key'] ) ]   = array( 'k' => $b['key'], 'u' => M3_ADMIN, 't' => time() - 3 * $day, 'n' => 5, 'm' => 'x.heic' );   // saved: its preview carries the key
$gate['asked'] = array();
ZML_3D::daily();
m3_ok( null === $record( 'zml_3d_p_', $key( 'b' ) ) && $record( 'zml_3d_d_', $key( 'b' ) )['due'] <= time() && null !== $record( 'zml_3d_p_', $key( 'c' ) ), '6  begun three days ago and never saved: to be deleted; begun an hour ago: left alone' );
m3_ok( null === $record( 'zml_3d_p_', $b['key'] ) && null === $record( 'zml_3d_d_', $b['key'] ), '6  begun three days ago and saved: its file is never deleted' );
$queue( $b['key'], time() - 1 );
ZML_3D::daily();
m3_ok( array( $key( 'b' ) ) === $asked( 'delete' ) && null === $record( 'zml_3d_d_', $b['key'] ), '6  the unsaved one goes the next day; a delete for a file still in use is dropped, not sent', $asked( 'delete' ) );

unset( $GLOBALS['m3_meta'][ (int) $row['wp_attachment_id'] ] );   // the second item's preview is gone, and its row is not
foreach ( array( 'its preview gone alone while the item lives' => false, 'the store cannot be asked' => true ) as $why => $fails ) {
	$k = $fails ? $key( 'd' ) : $b['key'];
	$queue( $k, time() - 1 );
	$gate['asked']          = array();
	$GLOBALS['wpdb']->fails = $fails;
	ZML_3D::daily();
	$GLOBALS['wpdb']->fails = false;
	m3_ok( ! $asked( 'delete' ) && $record( 'zml_3d_d_', $k )['due'] > time() + 29 * $day, '6  ' . $why . ': kept, and looked at again in 30 days' );
}
ZDZ_User_Media::$rows = array();
$queue( $b['key'], time() - 1 );
ZML_3D::daily();
m3_ok( array( $b['key'] ) === $asked( 'delete' ), '6  once the item is gone too, its file goes' );

for ( $i = 0; $i < 230; $i++ ) {
	$queue( 'v1/2027/03/' . md5( 'later' . $i ) . '.mov', time() + $day );
}
$queue( $key( 'e' ), time() - 1 );
$gate['asked'] = array();
ZML_3D::daily();
m3_ok( array( $key( 'e' ) ) === $asked( 'delete' ), '6  one that is due behind 230 that are not is reached all the same' );
foreach ( array( 'down', 'stranger' ) as $how ) {
	foreach ( array( '1', '2', '3' ) as $c ) {
		$queue( $key( $c ), time() - 1 );
	}
	$gate['answers'] = $how;
	$gate['asked']   = array();
	ZML_3D::daily();
	m3_ok( 1 === count( $gate['asked'] ), '6  the gateway answers nothing of use (' . $how . '): asked once, and the rest wait for tomorrow', count( $gate['asked'] ) );
}
$gate['answers'] = 'yes';
ZML_3D::ensure_daily();
$on = isset( $GLOBALS['m3_cron']['zml_3d_daily'] );
$set( array( 'zml_3d_gate_url' => '' ) );
ZML_3D::ensure_daily();
m3_ok( $on && ! isset( $GLOBALS['m3_cron']['zml_3d_daily'] ), '6  the daily pass runs only while the gateway is set up' );
$gate['asked'] = array();
ZML_3D::daily();
m3_ok( ! $gate['asked'] && $record( 'zml_3d_d_', $key( '1' ) ), '6  with no gateway nothing is asked and nothing is forgotten' );
$set( $ready );

/* ── 7  the settings ── */
do_action( 'admin_menu' );
m3_ok( array( 'parent' => 'zdz-core-settings', 'title' => '3D uploads', 'cap' => 'manage_options' ) === ( $GLOBALS['m3_pages']['zml-3d'] ?? null ), '7  the page is under Zorderz, for administrators' );
$save = static function ( int $uid, array $p ) { $GLOBALS['zdz_test_current_user'] = $uid; return ZML_3D::handle_post( $p + array( 'zml_3d_save' => '1', '_zml_3d' => 'nonce-zml_3d_save', 'mode' => 'owners', 'gate_url' => '' ) ); };
$was  = $opt;
m3_ok( 'refused' === $save( M3_TECH, array() ) && 'refused' === $save( M3_ADMIN, array( '_zml_3d' => 'nope' ) ) && 'refused' === $save( M3_ADMIN, array( 'mode' => array( 'team' ) ) ) && 'refused' === $save( M3_ADMIN, array( 'mode' => 'everyone' ) ) && 'bad_url' === $save( M3_ADMIN, array( 'gate_url' => 'http://example.com' ) ) && 'bad_url' === $save( M3_ADMIN, array( 'gate_url' => array( 'x' ) ) ) && '' === ZML_3D::handle_post( array() ) && $was === $opt, '7  no administrator, a bad nonce, a word that is no choice, an address that is not https: nothing is changed' );
m3_ok( 'saved' === $save( M3_ADMIN, array( 'gate_url' => $address . '/' ) ) && 'owners' === ZML_3D::mode() && $address === ZML_3D::gate_url(), '7  an administrator saves the choice and the address' );
$GLOBALS['zdz_test_current_user'] = M3_ADMIN;
$_POST = array();
ob_start();
ZML_3D::admin_page();
$page = ob_get_clean();
m3_ok( false !== strpos( $page, substr( hash( 'sha256', $secret ), 0, 12 ) ) && false === strpos( $page, $secret ), '7  the page shows the secret\'s fingerprint, never the secret' );
m3_ok( false !== strpos( $page, '1,234 files, 3.00 GB' ) && false !== strpos( $page, 'mirror secret: not set' ) && false !== strpos( $page, 'Yes, version 1.0.0' ) && preg_match( '/value="owners"\s+checked/', $page ), '7  and what is stored, what the gateway lacks, and the choice as it is' );
$GLOBALS['m3_gate']['stats'] = array( 'objects' => 1, 'bytes' => 107374182 );
ob_start();
ZML_3D::admin_page();
m3_ok( false !== strpos( (string) ob_get_clean(), '1 file, 0.10 GB' ), '7  one file is one file' );
unset( $GLOBALS['m3_gate']['stats'] );
$GLOBALS['zdz_test_current_user'] = M3_TECH;
ob_start();
ZML_3D::admin_page();
m3_ok( '' === ob_get_clean(), '7  the page is empty for anyone else' );
$gate['answers'] = 'page';
m3_ok( array( 'ok' => false ) === ZML_3D::health(), '7  an address that answers with something else is not the gateway' );
$gate['answers'] = 'yes';

$entry = ZDZ_Core_Credentials::services()['media_gateway'] ?? null;
m3_ok( $entry && array( 'url' => 'zml_3d_gate_url', 'secret' => 'zdz_core_media_gate_secret' ) === $entry['canonical'] && true === $entry['fields']['secret'][1] && $secret === ZDZ_Core_Credentials::get( 'media_gateway', 'secret' ), '7  the platform\'s credentials screen takes the entry, and reads the same rows' );
$told = static function ( string $salt ): bool { return false !== strpos( implode( ' ', apply_filters( 'zdz_salt_watch_breaks', array(), array( $salt ) ) ), 'the media gateway\'s signing secret' ); };
m3_ok( in_array( 'zdz_core_media_gate_secret', apply_filters( 'zdz_export_secret_option_names', array() ), true ) && $told( 'auth' ) && ! $told( 'nonce' ), '7  the secret is left out of an export, and a change of the salt it is sealed under says what stops' );
$stays = array( 'ZDZ_Data_Portability', 'is_non_portable_option' );   // the platform's own rule, with every app's patterns
m3_ok( $stays( 'zml_3d_d_' . md5( 'x' ) ) && $stays( 'zml_3d_p_' . md5( 'x' ) ) && ! $stays( 'zml_3d_mode' ), '7  deletes to come never travel to another site, where they would delete files' );

$pack = apply_filters( 'zdz_identity_pack_consumers', array() )['media-gateway'] ?? null;
$plan = ZML_3D::plan( array( 'media_gateway.url' => 'https://store.example.com/media/', 'media_gateway.secret' => 'secret://media_gate_secret' ) );
m3_ok( $pack && array( 'connections' ) === $pack['files'] && array( array( 'option' => 'zml_3d_gate_url', 'key' => null, 'value' => 'https://store.example.com/media' ) ) === $plan['writes'] && ! $plan['refused'] && false !== strpos( $plan['notes'][0], 'is filled' ), '7  a pack gives the address, and names the row that holds the secret', $plan );
$plan = ZML_3D::plan( array( 'media_gateway.url' => 'http://store.example.com', 'media_gateway.secret' => $secret ) );
m3_ok( ! $plan['writes'] && 2 === count( $plan['refused'] ) && false === strpos( json_encode( $plan ), $secret ), '7  an address that is not https and a value in place of a reference are refused, and the value is not repeated', $plan );
m3_ok( 1 === count( ZML_3D::plan( array( 'media_gateway.secret' => 'secret://docs_gate_secret' ) )['refused'] ), '7  and so is a reference to another row' );

define( 'ZDZ_MEDIA_GATE_URL', 'https://fixed.example.com' );
$set( array( 'zml_3d_gate_url' => 'https://other.example.com' ) );
m3_ok( 'https://fixed.example.com' === ZML_3D::gate_url() && 'saved' === $save( M3_ADMIN, array( 'gate_url' => 'https://third.example.com' ) ) && 'https://other.example.com' === $opt['zml_3d_gate_url'], '7  wp-config.php wins, and the page then changes only who may add' );
m3_done();
