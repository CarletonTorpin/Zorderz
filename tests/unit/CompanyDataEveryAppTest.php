<?php
/**
 * Company Data takes every app's records along, and nobody can forget to say so.
 *
 * This test reads the whole theme and every app (CompanyDataScan: no site, no database), finds every table that is made
 * and every setting that is stored, and asks each app's own list (company-data.php) about it:
 *
 *   - a table or a setting that belongs to no app's list fails: a new app says what is its own, or is not in the file;
 *   - one that goes, although its name sounds like a key, a lock or one machine's own mark, fails until its app says why it
 *     goes ("goes") or that it stays;
 *   - so does a column that sounds like a trail of where somebody was, or like something locked;
 *   - so does a column that marks a row as a test of an account in Privacy View ("pv_test"), until the app's list says that
 *     such rows stay ("rows"), and a kind of WordPress record made for tests ("..._test"), until it says so too ("posts");
 *   - a name the reader cannot follow fails until somebody has read it (READ_BY_HAND).
 *
 * WHEN THIS TEST FAILS after a change of yours, open the app's company-data.php (ZDZ_Company_Data in the theme explains the
 * list) and add one line. Do not add the name here.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/company-data-scan.php';

final class CompanyDataEveryAppTest extends TestCase {

	/**
	 * Expressions that cannot be followed by reading, and the names they stand for. [] means that the names are written out
	 * where they are handed over, and are read there.
	 */
	const READ_BY_HAND = array(
		'zorderz-apps/apps/agreements/includes/class-zagr-alerts.php'         => array( '$key' => array( 'zagr_alerted_*' ) ),
		'zorderz-apps/apps/estimate/includes/class-zest-edit-token.php'       => array( "user meta ''" => array( 'zest_et_*' ), 'user meta $k' => array( 'zest_et_*' ) ),
		'zorderz-apps/apps/estimate/includes/class-zest-fb-sizes.php'         => array( "(string)\$r['option_name']" => array( 'zest_bv_sz_*', 'zest_bv_szlast_*' ) ),
		'zorderz-apps/apps/estimate/includes/class-zest-rows-note.php'        => array( '(string)$name' => array( 'zest_rows_note_*' ) ),
		'zorderz-apps/apps/estimate/includes/class-zest-pack.php'             => array( '$opt' => array(), '$o' => array() ),
		'zorderz-apps/apps/jobs/includes/class-zjob-pack.php'                 => array( '$opt' => array() ),
		'zorderz-apps/apps/knowledge/includes/class-zkv-private.php'          => array( '$name' => array( 'zkv_pend_*', 'zkv_tmpf_*' ) ),
		'zorderz-apps/apps/media/inc/class-zml-3d.php'                        => array( "\$r['name']" => array( 'zml_3d_p_*', 'zml_3d_d_*' ) ),
		'zorderz-apps/apps/prep/includes/class-zprep-pack.php'                => array( '$opt' => array() ),
		'zorderz-apps/apps/prep/includes/class-zprep-reader-pack.php'         => array( '$opt' => array() ),
		'zorderz-apps/apps/surveys/includes/class-zsv-pack.php'               => array( '$option' => array() ),
		'zorderz-apps/uninstall.php'                                          => array( '(string)$name' => array( 'zana_agg_figs_*' ) ),
		'zorderz/inc/class-zdz-core-credentials.php'                          => array( '$name' => array( 'zdz_core_poe_api_key', 'zkv_poe_api_key', 'zl_poe_api_key', 'zl_ns_api_key', 'zic_stripe_secret', 'zic_stripe_webhook_secret', 'zic_fb_client_secret' ), '$ename' => array( 'zdz_core_ns_email', 'zl_ns_email' ) ),
		// the export itself reads and writes whatever its own lists allow; the pack and the sweep are handed the names
		'zorderz/inc/class-zdz-data-portability.php'                          => array( '$name' => array(), '(string)$name' => array(), 'user meta $mk' => array() ),
		'zorderz/inc/class-zdz-identity-pack.php'                             => array( '$n' => array(), '(string)$name' => array(), '$name' => array(), '$row' => array(), '$option' => array() ),
		'zorderz/inc/class-zdz-sweep.php'                                     => array( '$cursor_key' => array() ),
		'zorderz/inc/class-zdz-token-service.php'                             => array(
			"\$fam.'access_token'"     => array( 'zdz_core_fb_access_token', 'zl_fb_access_token', 'zdz_surveys_fb_access_token' ),
			"\$fam.'refresh_token'"    => array( 'zdz_core_fb_refresh_token', 'zl_fb_refresh_token', 'zdz_surveys_fb_refresh_token' ),
			"\$fam.'account_id'"       => array( 'zdz_core_fb_account_id', 'zl_fb_account_id', 'zdz_surveys_fb_account_id' ),
			"\$prefix.'client_id'"     => array( 'zdz_core_fb_client_id', 'zl_fb_client_id', 'zdz_surveys_fb_client_id' ),
			"\$prefix.'access_token'"  => array( 'zdz_core_fb_access_token' ),
			"\$prefix.'refresh_token'" => array( 'zdz_core_fb_refresh_token' ),
			'$name'                    => array(),
		),
	);

	/** Settings of WordPress itself (and one of a shop plugin) that Zorderz reads. */
	const WORDPRESS = array(
		'WPLANG', 'admin_email', 'blog_charset', 'blogdescription', 'blogname', 'date_format', 'default_role', 'gmt_offset', 'home', 'permalink_structure', 'rewrite_rules', 'template_root',
		'ms_files_rewriting', 'uploads_use_yearmonth_folders', 'woocommerce_placeholder_image',               // where this server keeps files, and a shop's stand-in picture
		'site_icon', 'site_logo', 'widget_block', 'widget_custom_html', 'widget_media_audio', 'widget_media_gallery', 'widget_media_image', 'widget_media_video', 'widget_text',   // read once: which pictures the site itself shows
		'siteurl', 'start_of_week', 'template', 'time_format', 'timezone_string', 'users_can_register', 'woocommerce_terms_page_id', '_transient_timeout_*',
	);

	/** A name that sounds like a key, a lock, a queue, a sign-in, or one machine's own mark. */
	const SOUNDS_LIKE_STAYING = '/(?:^|_)(?:locks?|cursor|queued?|cached?|cooldown|backoff|brake|pending|nonce|secrets?|tokens?|keys?|hash|pin|sessions?|state|last|seen|fails?|failed|streak|throttle|version|ver|schema|db|ready|done|told|poll|sync|sweep|retry|tries|push|vapid|signin|login|passkey|hub|lease|kick|heartbeat|hb|until|since|codes?|busy|running|today|daily|spend|checked)(?:_|\*|$)/';

	/** A column that sounds like a trail of where a person was, or like something locked or secret. */
	const COLUMN_SOUNDS_LIKE_STAYING = '/(?:^|_)(?:track|breadcrumbs?|pings|sealed|enc|tokens?|secret|password|auth|pin|nonce)(?:_json)?$/';

	/** @var CompanyDataScan|null read once: it is the whole tree */
	private static $scan = null;

	/** @var array<string,array> */
	private static $lists = array();

	private $wpdb;

	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	/** Every app's list, as the apps plugin hands them over: app => list. */
	public static function lists(): array {
		if ( ! self::$lists ) {
			foreach ( glob( self::root() . '/zorderz-apps/apps/*/company-data.php' ) as $file ) {
				$said = include $file;
				self::$lists[ basename( dirname( $file ) ) ] = is_array( $said ) ? $said : array();
			}
		}
		return self::$lists;
	}

	protected function setUp(): void {
		$this->wpdb      = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = (object) array( 'prefix' => 'wp_' );
		$GLOBALS['zdz_test_filters']['zdz_export_app_data'] = static function () { return CompanyDataEveryAppTest::lists(); };
		ZDZ_Company_Data::reset();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->wpdb;
		unset( $GLOBALS['zdz_test_filters']['zdz_export_app_data'] );
		ZDZ_Company_Data::reset();
	}

	public static function tearDownAfterClass(): void {
		self::$scan = null;
	}

	private static function scan(): CompanyDataScan {
		if ( null === self::$scan ) {
			self::$scan = new CompanyDataScan( CompanyDataScan::tree( self::root() ), self::READ_BY_HAND );
		}
		return self::$scan;
	}

	/* ── what is wrong with a scan ────────────────────────────────────────── */

	/** Every table, setting, column and expression of a scan that somebody still has to decide about, each with what to do. */
	public static function open_questions( CompanyDataScan $s ): array {
		$out = array();
		foreach ( array( 'tables' => $s->tables, 'settings' => $s->options, 'people' => $s->user_meta ) as $part => $names ) {
			foreach ( $names as $name => $files ) {
				$name = (string) $name;
				$said = ZDZ_Company_Data::rule( $part, $name );
				$in   = ' (' . implode( ', ', array_slice( array_keys( $files ), 0, 2 ) ) . ')';
				if ( '' === $said['area'] ) {
					$known = 'people' === $part || ( 'settings' === $part && array_filter( self::WORDPRESS, static function ( $w ) use ( $name ) { return ZDZ_Company_Data::fits( $w, $name ); } ) );
					if ( ! $known ) {
						$out[] = "$part: $name belongs to no app's company-data.php$in";
					}
					continue;
				}
				if ( $said['said'] ) {
					continue; // somebody has decided, and said why
				}
				$goes = 'tables' === $part ? ZDZ_Data_Portability::table_rule( str_replace( '*', '1', $name ) )
					: ( 'settings' === $part ? ZDZ_Data_Portability::option_rule( str_replace( '*', '1', $name ) ) : ZDZ_Data_Portability::meta_rule( 'people', str_replace( '*', '1', $name ) ) );
				if ( $goes['go'] && preg_match( self::SOUNDS_LIKE_STAYING, $name ) ) {
					$out[] = "$part: $name goes into the file, and sounds as if it should not. Say in the list of {$said['area']} why it goes, or that it stays$in";
				}
			}
		}
		foreach ( $s->kinds as $name => $files ) {
			$name = (string) $name;
			$in   = ' (' . implode( ', ', array_slice( array_keys( $files ), 0, 2 ) ) . ')';
			if ( '' === ZDZ_Company_Data::area_of( $name ) ) {
				$out[] = "posts: $name belongs to no app's company-data.php$in";
			} elseif ( ZDZ_Data_Portability::post_rule( $name )['go'] && ! ZDZ_Company_Data::rule( 'posts', $name )['said'] && preg_match( '/_tests?$/', $name ) ) {
				$out[] = "posts: $name goes into the file, and sounds like tests. Say in the list of " . ZDZ_Company_Data::area_of( $name ) . " that it stays, or why it goes$in";
			}
		}
		foreach ( array_keys( $s->columns ) as $column ) {
			list( $table, $c ) = explode( '.', $column, 2 );
			$area              = ZDZ_Company_Data::area_of( $table );
			if ( 'pv_test' === $c && '' !== $area && ZDZ_Data_Portability::table_rule( $table )['go'] && $c !== ( ZDZ_Company_Data::of_table( 'rows', $table )[0] ?? '' ) ) {
				$out[] = "columns: $column marks tests of an account in Privacy View. Say in the list of $area that such rows stay (\"rows\"), and what hangs on them (\"belongs\")";
			}
			if ( '' === $area || ! ZDZ_Data_Portability::table_rule( $table )['go'] || ! preg_match( self::COLUMN_SOUNDS_LIKE_STAYING, $c ) || null !== ZDZ_Company_Data::column( $table, $c ) ) {
				continue;
			}
			$why = array_filter( array_keys( ZDZ_Company_Data::areas()[ $area ]['goes'] ), static function ( $p ) use ( $column ) { return ZDZ_Company_Data::fits( (string) $p, $column ); } );
			if ( ! $why ) {
				$out[] = "columns: $column goes into the file, and sounds as if it should not. Say in the list of $area why it goes, or that it stays empty";
			}
		}
		foreach ( $s->unread as $file => $expressions ) {
			foreach ( array_keys( $expressions ) as $x ) {
				$out[] = "unread: $file: $x. Write the name so that it can be followed, or read it and add it to READ_BY_HAND";
			}
		}
		return $out;
	}

	/* ── the tests ────────────────────────────────────────────────────────── */

	public function test_every_app_has_a_list(): void {
		$main = (string) file_get_contents( self::root() . '/zorderz-apps/zorderz-apps.php' );
		$this->assertSame( 1, preg_match( '/function zdz_apps_manifest\(\) \{\s*return \[(.*?)\n\t\];/s', $main, $m ) );
		preg_match_all( '/^\t\t\'([a-z0-9-]+)\' => \[/m', $m[1], $apps );
		$this->assertGreaterThan( 30, count( $apps[1] ) );
		foreach ( $apps[1] as $app ) {
			$this->assertArrayHasKey( $app, self::lists(), "$app says nothing of its records: add zorderz-apps/apps/$app/company-data.php" );
			$this->assertNotEmpty( self::lists()[ $app ]['names'] ?? array(), "$app does not say how its tables and settings begin" );
		}
		$this->assertStringContainsString( "'zdz_export_app_data'", $main, 'the loader hands the lists over' );
		$this->assertStringContainsString( "'apps/' . \$slug . '/company-data.php'", $main );
	}

	public function test_a_list_is_whole_and_says_why_in_plain_words(): void {
		$kinds = ZDZ_Company_Data::kinds();
		$seen  = array();
		foreach ( ZDZ_Company_Data::areas() as $area => $list ) {
			$raw = self::lists()[ $area ] ?? null;
			if ( null !== $raw ) {
				$this->assertSame( array_values( $raw['names'] ), $list['names'], "$area: every beginning is one a Zorderz app may have" );
				$this->assertSame( array(), array_diff( array_keys( $raw ), array_keys( $list ) ), "$area: a part of the list that nobody reads" );
			}
			foreach ( $list['names'] as $n ) {
				$this->assertArrayNotHasKey( $n, $seen, "$n is claimed twice" );
				$seen[ $n ] = $area;
			}
			$why = array();
			foreach ( array( 'tables', 'columns', 'posts', 'settings', 'people', 'records' ) as $part ) {
				foreach ( $list[ $part ] as $name => $x ) {
					$this->assertArrayHasKey( $x[0] ?? '', $kinds, "$area: $name has no known kind" );
					$why[ $name ] = $x[1] ?? '';
				}
			}
			foreach ( $list['rows'] as $name => $x ) {
				$this->assertArrayHasKey( $x[2] ?? '', $kinds, "$area: $name" );
				$why[ $name ] = $x[3] ?? '';
			}
			foreach ( $list['belongs'] as $name => $on ) {
				foreach ( $on as $column => $parent ) {
					$this->assertTrue( isset( $list['rows'][ $parent ] ) || isset( $list['belongs'][ $parent ] ), "$area: rows of $name hang on $parent, whose rows all go" );
				}
			}
			foreach ( $list['takes'] as $type => $takes ) {
				foreach ( $takes as $key => $x ) {
					$this->assertCount( 2, $x, "$area: $type $key: who says it, and what holds when nobody does" );
				}
			}
			foreach ( $list['goes'] + $why + array_combine( $list['says'], $list['says'] ) as $name => $words ) {
				$this->assertMatchesRegularExpression( '/^\S.{12,}[.?]$/s', $words, "$area: $name needs a reason, a plain sentence" );
				$this->assertDoesNotMatchRegularExpression( '/[\x{2013}\x{2014}]|\bAI\b/u', $words, "$area: $name" );
			}
			foreach ( $list['files'] as $name => $f ) {
				$this->assertNotEmpty( $f['types'], "$area: which files of $name go?" );
				$this->assertSame( array(), array_intersect( $f['types'], array( 'php', 'phtml', 'phar', 'js', 'html', 'svg', 'htaccess' ) ), "$area: $name" );
			}
		}
	}

	public function test_every_table_and_setting_of_the_tree_is_decided(): void {
		$s = self::scan();
		// the reader reads: far fewer names than these would mean that it no longer does
		$this->assertGreaterThan( 160, count( $s->tables ) );
		$this->assertGreaterThan( 650, count( $s->options ) );
		$this->assertGreaterThan( 2500, count( $s->columns ) );
		foreach ( array( 'zdz_jobs', 'zagr_agreements', 'zrp_signs', 'zhr_entries', 'zdh_drops', 'zter_decisions', 'zles_hosts', 'zrcpt_approval_cutoff_gmt', 'zcc_month_lock_*' ) as $name ) {
			$this->assertTrue( isset( $s->tables[ $name ] ) || isset( $s->options[ $name ] ) || (bool) preg_grep( '/^' . preg_quote( rtrim( $name, '*' ), '/' ) . '/', array_map( 'strval', array_keys( $s->options ) ) ), $name );
		}
		$this->assertSame( array( 'zdz_bug_report', 'zrcpt_receipt', 'zrcpt_receipt_test' ), array_values( preg_grep( '/^z/', preg_grep( '/taxonomy|zdz_item/', array_keys( $s->kinds ), PREG_GREP_INVERT ) ) ) );
		foreach ( array( 'zest_estimates.pv_test', 'zl_batches.pv_test', 'zsch_appointments.pv_test' ) as $c ) {
			$this->assertArrayHasKey( $c, $s->columns );
		}
		// a row hangs on another by a column that is really there
		foreach ( self::lists() as $area => $list ) {
			foreach ( $list['belongs'] ?? array() as $table => $on ) {
				foreach ( array_keys( $on ) as $c ) {
					$this->assertArrayHasKey( "$table.$c", $s->columns, $area );
				}
			}
		}
		$open = self::open_questions( $s );
		$this->assertSame( array(), $open, "Company Data does not know what to do with:\n  " . implode( "\n  ", $open ) . "\n" );
	}

	/** The test of the test: an app that nobody told Company Data about. */
	public function test_a_made_up_apps_records_are_not_overlooked(): void {
		$app = <<<'PHP'
<?php
class ZQQ_Store {
	const OPT = 'zqq_settings';
	const TABLES = array( 'boxes' => array( 'zqq_boxes', 'box_id' ) );
	public static function t( $kind ) { global $wpdb; return $wpdb->prefix . self::TABLES[ $kind ][0]; }
	public static function install() {
		global $wpdb;
		$c = $wpdb->get_charset_collate();
		dbDelta( 'CREATE TABLE ' . self::t( 'boxes' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			track_json longtext NULL,
			PRIMARY KEY  (id)
		) $c;" );
		update_option( self::OPT, array() );
	}
	public static function odd( $names ) { foreach ( file( $names ) as $line ) { delete_option( $line ); } }
}
PHP;
		$scan = static function ( string $php ) { return new CompanyDataScan( array( 'zorderz-apps/apps/qq/store.php' => $php ), array(), true ); };
		$open = self::open_questions( $scan( $app ) );
		$this->assertCount( 3, $open, implode( "\n", $open ) );
		$this->assertStringStartsWith( 'tables: zqq_boxes belongs to no app', $open[0] );
		$this->assertStringStartsWith( 'settings: zqq_settings belongs to no app', $open[1] );
		$this->assertStringStartsWith( 'unread: ', $open[2] );

		// Its list is there: the ordinary goes by itself; what sounds like a lock, a secret or a trail is asked about.
		$lists                                               = self::lists();
		$GLOBALS['zdz_test_filters']['zdz_export_app_data'] = static function () use ( &$lists ) { return $lists; };
		$lists['qq']                                         = array( 'names' => array( 'zqq_' ) );
		ZDZ_Company_Data::reset();
		$app  = str_replace( array( 'delete_option( $line )', "update_option( self::OPT, array() );" ), array( 'echo $line', "update_option( self::OPT, array() ); add_option( 'zqq_send_lock', 1 );" ), $app );
		$open = self::open_questions( $scan( $app ) );
		$this->assertCount( 2, $open, implode( "\n", $open ) );
		$this->assertStringStartsWith( 'settings: zqq_send_lock goes into the file', $open[0] );
		$this->assertStringStartsWith( 'columns: zqq_boxes.track_json goes into the file', $open[1] );

		$lists['qq'] += array( 'settings' => array( 'zqq_send_lock' => array( 'state', 'A lock held for a moment.' ) ), 'columns' => array( 'zqq_boxes.track_json' => array( 'trail', 'Where somebody was.' ) ) );
		ZDZ_Company_Data::reset();
		$this->assertSame( array(), self::open_questions( $scan( $app ) ) );
		$this->assertTrue( ZDZ_Data_Portability::is_importable_table( 'zqq_boxes' ) );
		$this->assertTrue( ZDZ_Data_Portability::option_rule( 'zqq_settings' )['go'] );
		$this->assertFalse( ZDZ_Data_Portability::option_rule( 'zqq_send_lock' )['go'] );
	}

	/** The ways a name is written in the apps, each followed to its end. */
	public function test_the_reader_follows_a_name_to_its_end(): void {
		$php = <<<'PHP'
<?php
define( 'ZQQ_OPT', 'zqq_a' );
const ZQQ_B = 'zqq_b';
trait ZQQ_Uses { public function save() { update_option( self::HOW, 1 ); } }
class ZQQ_One { use ZQQ_Uses; const HOW = 'zqq_how'; const LIST = array( 'x' => 'zqq_x', 'zqq_key' => 'y' );
	private static function key( string $svc, string $what ): string { return 'zqq_' . $svc . '_' . $what; }
	public static function go( $id ) {
		global $wpdb;
		get_option( ZQQ_OPT ); get_option( ZQQ_B ); get_option( self::key( 'mail', 'until' ) ); update_option( "zqq_job_{$id}", 1 ); get_option( 'zqq_y' . md5( $id ) );
		foreach ( self::LIST as $o ) { delete_option( $o ); }
		foreach ( array_keys( array( 'zqq_k1' => 1 ) ) as $o ) { delete_option( $o ); }
		$name = $id ? 'zqq_yes' : 'zqq_no'; get_option( $name );
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value) VALUES (%s, %s)", '_zqq_once_' . $id, 1 ) );
		$wpdb->insert( $wpdb->options, array( 'option_name' => 'zqq_inserted', 'option_value' => 1 ) );
		self::put( 'zqq_handed', 2 ); get_user_meta( $id, 'zqq_person', true );
		ZDZ_Sweep::run( array( 'cursor_key' => 'zqq_cursor' ) );
		$t = "{$wpdb->prefix}zqq_t"; $wpdb->query( "CREATE TABLE IF NOT EXISTS `{$t}` ( id int, body text )" );
	}
	private static function put( $name, $v ) { update_option( $name, $v ); }
}
PHP;
		$s = new CompanyDataScan( array( 'a.php' => $php ), array(), true );
		$this->assertSame( array(), $s->unread );
		$this->assertSame(
			array( '_zqq_once_*', 'y', 'zqq_a', 'zqq_b', 'zqq_cursor', 'zqq_handed', 'zqq_how', 'zqq_inserted', 'zqq_job_*', 'zqq_k1', 'zqq_mail_until', 'zqq_no', 'zqq_x', 'zqq_y*', 'zqq_yes' ),
			array_keys( $s->options )
		);
		$this->assertSame( array( 'zqq_t' ), array_keys( $s->tables ) );
		$this->assertSame( array( 'zqq_t.id', 'zqq_t.body' ), array_keys( $s->columns ) );
		$this->assertSame( array( 'zqq_person' ), array_keys( $s->user_meta ) );
	}
}
