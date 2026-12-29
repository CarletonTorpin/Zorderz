<?php
/**
 * What a business decides per role: the role's name, and what it may see and do with the business's data.
 *
 * Standalone: no WordPress, no network. Run: php tests/unit/test-role-settings.php
 *
 *   - a business that sets nothing has the platform's defaults, key by key;
 *   - its own answer for a role goes over them, a person's own setting goes over both;
 *   - the shared device is never widened, a role the platform does not know gets nothing;
 *   - an Identity Pack's org.yml says the same thing (roles[].data_permissions), unknown keys and answers left out;
 *   - WordPress' own screens show the role names the business uses.
 */

error_reporting( E_ALL & ~E_DEPRECATED );
define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/zdz-role-settings-' . getmypid() );

$GLOBALS['opt']    = array();
$GLOBALS['filter'] = array();
$GLOBALS['roles']  = array( 1 => array( 'zdz_owner' ), 2 => array( 'zdz_sales' ), 3 => array( 'zdz_general' ), 4 => array( 'customer' ), 5 => array( 'administrator' ) );
$GLOBALS['meta']   = array();
$GLOBALS['wp']     = (object) array(
	'roles'      => array( 'zdz_mfg' => array( 'name' => 'Stored name' ), 'editor' => array( 'name' => 'Editor' ) ),
	'role_names' => array( 'zdz_mfg' => 'Stored name', 'editor' => 'Editor' ),
);

function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opt'] ) ? $GLOBALS['opt'][ $k ] : $d; }
function add_action() { return true; }
function add_filter() { return true; }
function apply_filters( $h, $v ) { return isset( $GLOBALS['filter'][ $h ] ) ? $GLOBALS['filter'][ $h ]( $v ) : $v; }
function get_user_meta( $u, $k, $s = false ) { return $GLOBALS['meta'][ $u ][ $k ] ?? ''; }
function get_userdata( $u ) { return isset( $GLOBALS['roles'][ $u ] ) ? (object) array( 'ID' => $u, 'roles' => $GLOBALS['roles'][ $u ], 'allcaps' => array() ) : false; }
function user_can( $u, $c ) { return false; }
function do_action( $h, ...$a ) { $GLOBALS['did'][] = array( $h, $a ); }
function wp_roles() { return $GLOBALS['wp']; }
function get_template_directory() { return WP_CONTENT_DIR; }

$inc = dirname( __DIR__, 2 ) . '/zorderz/inc/';
require $inc . 'class-zdz-user-roles.php';
require $inc . 'class-zdz-data-permissions.php';
require $inc . 'class-zdz-identity-pack.php';

$pass = 0;
$fail = 0;
function ok( $c, $m ) { global $pass, $fail; if ( $c ) { $pass++; } else { $fail++; echo "FAIL: $m\n"; } }
function may( $u, $k ) { ZDZ_Data_Permissions::flush_cache(); return ZDZ_Data_Permissions::can( $u, $k ); }

/* a person who gets another role */
function update_user_meta( $u, $k, $v ) { $GLOBALS['meta'][ $u ][ $k ] = $v; return true; }
function delete_user_meta( $u, $k ) { unset( $GLOBALS['meta'][ $u ][ $k ] ); return true; }
function apps_after( array $list, $new, $old ) {
	$GLOBALS['meta'][2]['zdz_allowed_apps'] = $list;
	ZDZ_User_Roles::follow_role( 2, $new, $old ? array( $old ) : array() );
	$out = $GLOBALS['meta'][2]['zdz_allowed_apps'];
	$GLOBALS['before'] = $GLOBALS['meta'][2]['zdz_role_before'] ?? '';
	unset( $GLOBALS['meta'][2] );
	return $out;
}
ok( array( 'zdz-notes', 'scheduler' ) === apps_after( array( 'estimate-creator', 'sales-analytics', 'leads', 'commission-calculator', 'zdz-notes', 'scheduler' ), 'zdz_tech', 'zdz_sales' ), 'a salesperson who becomes field staff gives back the sales apps and keeps what was given beyond them' );
ok( ZDZ_User_Roles::get_default_apps_for_role( 'zdz_sales' ) === apps_after( array(), 'zdz_sales', 'subscriber' ), 'an account made with no role of the team gets the role\'s apps when it is given one' );
ok( array( 'stock' ) === apps_after( array( 'stock' ), '', 'zdz_sales' ) && 'zdz_sales' === $GLOBALS['before'], 'a role that is taken away is remembered' );
ok( array( 'zdz_person_apps_set', array( 2 ) ) === end( $GLOBALS['did'] ), 'and the apps everybody has are asked to give themselves' );
ok( array( 'zdz-notes' ) === apps_after( array( 'leads', 'invoice', 'stock' ), 'zdz_tech', 'zdz_owner' ), 'who held every app by role keeps none of them' );
ok( array( 'stock' ) === apps_after( array( 'stock' ), '', 'zdz_sales' ) && array( 'stock' ) === apps_after( array( 'stock' ), 'zdz_tech', '' ), 'no role given, or none before: the list stays' );

/* nothing set */
$same = true;
foreach ( ZDZ_Data_Permissions::ROLE_DEFAULTS as $role => $row ) {
	foreach ( ZDZ_Data_Permissions::ALL_KEYS as $k ) {
		$same = $same && ( $row[ $k ] ?? 'deny' ) === ZDZ_Data_Permissions::role_defaults( $role )[ $k ];
	}
}
ok( $same, 'nothing set: the platform\'s defaults, every role and key' );
ok( ZDZ_Data_Permissions::role_defaults( 'administrator' ) === ZDZ_Data_Permissions::role_defaults( 'zdz_admin' ), 'a WordPress administrator has the administrator\'s row' );
ok( ! in_array( 'allow', ZDZ_Data_Permissions::role_defaults( 'customer' ), true ), 'a role the platform does not know gets nothing' );

/* the business's own answers */
ok( ! may( 2, 'view_others_data' ) && may( 2, 'handoff_jobs' ), 'sales, as the platform has it' );
$GLOBALS['opt']['zdz_role_data_permissions'] = array(
	'zdz_sales'   => array( 'view_others_data' => 'allow', 'handoff_jobs' => 'deny', 'access_web_research' => 'perhaps', 'no_such_key' => 'allow' ),
	'zdz_general' => array( 'view_others_data' => 'allow' ),
	'customer'    => array( 'view_others_data' => 'allow' ),
);
ok( may( 2, 'view_others_data' ) && ! may( 2, 'handoff_jobs' ), 'the business\'s answer goes over the default, both ways' );
ok( may( 2, 'access_web_research' ) && ! isset( ZDZ_Data_Permissions::role_defaults( 'zdz_sales' )['no_such_key'] ), 'an answer or a key it does not know changes nothing' );
ok( ! may( 3, 'view_others_data' ), 'the shared device is never widened' );
ok( ! may( 4, 'view_others_data' ), 'nor a role the platform does not know' );
$GLOBALS['meta'][2]['zdz_data_permissions'] = array( 'view_others_data' => 'deny' );
ok( ! may( 2, 'view_others_data' ), 'a person\'s own setting goes over the role\'s' );
$GLOBALS['filter']['zdz_role_data_permissions'] = static function ( $v ) { return 'broken'; };
ok( may( 2, 'handoff_jobs' ), 'a filter that answers nonsense leaves the platform\'s defaults' );
unset( $GLOBALS['filter']['zdz_role_data_permissions'] );

/* a pack */
@mkdir( WP_CONTENT_DIR, 0700, true );
file_put_contents( WP_CONTENT_DIR . '/org.yml', "roles:\n  zdz_mfg:\n    label: \"Head baker\"\n    data_permissions: { view_others_data: allow, access_web_research: perhaps, no_such_key: allow }\n  zdz_tech:\n    label: \"Driver\"\n" );
$read = new ReflectionMethod( 'ZDZ_Identity_Pack', 'read_org_roles' );
$read->setAccessible( true );
$rows = $read->invoke( null, WP_CONTENT_DIR );
ok( array( 'view_others_data' => 'allow' ) === ( $rows['zdz_mfg']['data_permissions'] ?? null ), 'org.yml: known keys and answers only' );
ok( 'Driver' === ( $rows['zdz_tech']['label'] ?? '' ) && ! isset( $rows['zdz_tech']['data_permissions'] ), 'org.yml: a role may be renamed alone' );
unlink( WP_CONTENT_DIR . '/org.yml' );
rmdir( WP_CONTENT_DIR );

/* names */
$labels = ZDZ_User_Roles::get_role_labels();
ok( 'Production Lead' === $labels['zdz_mfg'] && 'Field Staff' === $labels['zdz_tech'], 'plain names until the business gives its own' );
$GLOBALS['opt']['zdz_role_labels'] = array( 'zdz_mfg' => 'Head baker', 'zdz_made_up' => 'Nobody' );
ZDZ_User_Roles::name_wp_roles();
$two = ZDZ_User_Roles::tell_apart( array( 'administrator' => array( 'name' => 'Administrator' ), 'zdz_admin' => array( 'name' => 'Administrator' ) ) );
ok( array( 'WP Administrator', 'Administrator' ) === array_column( $two, 'name' ), 'two administrators in one list can be told apart' );
ok( array( 'Administrator', 'Office' ) === array_column( ZDZ_User_Roles::tell_apart( array( 'administrator' => array( 'name' => 'Administrator' ), 'zdz_admin' => array( 'name' => 'Office' ) ) ), 'name' ), 'a business that named its own keeps both names' );
ok( 'Head baker' === $GLOBALS['wp']->role_names['zdz_mfg'] && 'Head baker' === $GLOBALS['wp']->roles['zdz_mfg']['name'], 'WordPress\' own screens show the business\'s name for a role' );
ok( 'Editor' === $GLOBALS['wp']->role_names['editor'] && array( 'zdz_mfg', 'editor' ) === array_keys( $GLOBALS['wp']->roles ), 'WordPress\' own roles stay, and none is made' );

echo $fail ? "$fail failed, $pass passed\n" : "OK ($pass checks)\n";
exit( $fail ? 1 : 0 );
