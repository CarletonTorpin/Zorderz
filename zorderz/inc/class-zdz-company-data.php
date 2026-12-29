<?php
/**
 * ZDZ_Company_Data: what goes into the Company Data file, and what stays on this site and why.
 *
 * ZDZ_Data_Portability writes the file and reads it back; this class answers its one question, "does this go?", for a
 * table, a column, a stored setting, a person's own setting and a value. Export and import ask the same question.
 *
 * WHO SAYS WHAT
 *   Every app says it for itself, in apps/<app>/company-data.php: a small list, returned as an array. Zorderz says it
 *   for the parts every app shares, in kernel() below. The apps plugin hands the lists over on the filter
 *   zdz_export_app_data ( [ app id => list ] ); another plugin may add its own the same way.
 *
 *   THE RULE: whatever begins like one of an app's names goes, unless the list says that it stays. A new table is in the
 *   file the day it is made. tests/unit/CompanyDataEveryAppTest.php reads the whole tree and fails when a table or a
 *   setting belongs to no list, or looks like a key or a machine's own mark and nobody has said which it is.
 *
 *   A list may hold:
 *     label     the app's name, as people see it
 *     names     how its tables and settings begin ( 'zim_' ); the longest beginning that fits decides whose a name is
 *     tables    [ table => [ kind, why ] ]           tables that stay ("*" stands for anything)
 *     columns   [ 'table.column' => [ kind, why ] ]  columns that go out empty
 *     rows      [ table => [ column, [ values ], kind, why ] ]  only rows with one of these values go
 *     belongs   [ table => [ column => table ] ]     a row goes only when the row it hangs on goes: the column holds its id
 *     held      [ table => kind ]                    of what kind the rows are that the app itself holds back (the filter
 *                                                    zdz_export_table_rows); not named here: a person's own
 *     posts     [ post type => [ kind, why ] ]       WordPress records of the app's own kind that stay
 *     settings  [ setting => [ kind, why ] ]         stored settings that stay ("..._privacy_view_mode" always does)
 *     people    [ user setting => [ kind, why ] ]    what is kept on a person and stays
 *     records   [ post setting => [ kind, why ] ]    what is kept on a post or a file and stays
 *     goes      [ name => why ]                      a name that looks as if it stays, and goes
 *     parts     [ setting => [ key => value ] ]      parts of a setting that go out as this value instead; such a setting
 *                                                    never replaces one the other site already has
 *     files     [ name => [ dir => callable, types => [ endings ] ] ]  a folder of the app's own whose files go
 *     make      [ table => callable ]                makes a table that the app only makes when it is first used
 *     before    [ table => callable ]                called on the other site before the table's rows are written
 *     again     [ table => [ settings ] ]            forgotten there after the rows are in, so that an app looks at them
 *     older     [ table => callable ]                a row out of a file of an earlier version, as this version keeps it
 *     renamed   [ table => [ column => the name before ] ]  a column that had another name: a file that has only that one fills it
 *     as_is     [ tables ]                           rows kept word for word (evidence): no address in them is changed
 *     marks     [ post setting => post setting ]     the first is the SHA-256 of the second
 *     takes     [ post type => [ post setting => [ callable, value ] ] ]  what a record takes along that is not kept on it
 *                                                    here: the callable is handed its id and says it. A file without it
 *                                                    brings the value instead
 *     says      [ sentences ]                        more for the page
 *
 *   The kinds, each with one sentence on the page, are in kinds().
 *
 * A VALUE THAT IS LOCKED NEVER GOES, whatever its name: sealed() knows every form in which Zorderz locks a value with this
 * site's own key. Two locks are left alone, because the business holds their keys and types them in again: signed
 * agreements ("a1:") and the document desk's ("s1:").
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Company_Data {

	/** The area of the parts every app shares. */
	const KERNEL = 'zorderz';

	/** @var array<string,array>|null */
	private static $areas = null;

	/** @var array<string,string> name => area, as asked so far */
	private static $whose = array();

	/** Read the lists again (the tests; a list handed over late). */
	public static function reset(): void {
		self::$areas = null;
		self::$whose = array();
	}

	/* ── the kinds ────────────────────────────────────────────────────────── */

	/**
	 * Why a thing stays: kind => [ title, sentence ].
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function kinds(): array {
		return array(
			'key'    => array( __( 'Keys, app passwords, and passkeys', 'zorderz' ), __( 'Nobody who gets hold of the file can use your accounts. Type each key again on the new site. People add their passkeys and phone notices again there.', 'zorderz' ) ),
			'sealed' => array( __( 'Codes locked with this site\'s own key', 'zorderz' ), __( 'Gate codes and the like open only here. The new site shows where there was one. Ask for the code again and type it in there.', 'zorderz' ) ),
			'link'   => array( __( 'Connections', 'zorderz' ), __( 'The tie to a calendar, a mailbox, your billing or the hub belongs to one site. Connect each again on the new one.', 'zorderz' ) ),
			'mail'   => array( __( 'People\'s own email', 'zorderz' ), __( 'The copy of each person\'s mailbox stays here. Once they connect it again on the new site, their email is read again.', 'zorderz' ) ),
			'own'    => array( __( 'What a person keeps for themselves', 'zorderz' ), __( 'A note marked "just you" is left out, and the list says how many there were. So is what a Privacy View account asked for.', 'zorderz' ) ),
			'trail'  => array( __( 'Where people were', 'zorderz' ), __( 'The hours, the routes walked and what came of them go. The minute by minute trail from a phone does not.', 'zorderz' ) ),
			'copy'   => array( __( 'Copies Zorderz fetches again', 'zorderz' ), __( 'Copies of your billing, your customer list and public lists are read again by the new site.', 'zorderz' ) ),
			'queue'  => array( __( 'Work that was under way', 'zorderz' ), __( 'An answer being written, a message waiting to go out, a recording being read. Let it finish here before you make the file.', 'zorderz' ) ),
			'state'  => array( __( 'This site\'s own marks', 'zorderz' ), __( 'Version numbers, timers, locks and counters say how this one site stands. The new site keeps its own.', 'zorderz' ) ),
			'test'   => array( __( 'Test records', 'zorderz' ), __( 'What somebody tried out in Privacy View or on a test page is no part of your business.', 'zorderz' ) ),
		);
	}

	/* ── the lists ────────────────────────────────────────────────────────── */

	/**
	 * Every area's list, whole: area => list. The kernel's comes first.
	 *
	 * @return array<string,array>
	 */
	public static function areas(): array {
		if ( null !== self::$areas ) {
			return self::$areas;
		}
		$said = apply_filters( 'zdz_export_app_data', array() );
		$out  = array( self::KERNEL => self::whole( self::kernel(), __( 'Shared by every app', 'zorderz' ) ) );
		foreach ( is_array( $said ) ? $said : array() as $area => $list ) {
			$area = preg_replace( '/[^a-z0-9-]/', '', strtolower( (string) $area ) );
			if ( '' !== $area && self::KERNEL !== $area && is_array( $list ) ) {
				$out[ $area ] = self::whole( $list, $area );
			}
		}
		return self::$areas = $out;
	}

	/** A list with every part present and in its shape; what isn't is left out. */
	private static function whole( array $list, string $label ): array {
		$names = array();
		foreach ( (array) ( $list['names'] ?? array() ) as $n ) {
			// A name begins with a letter and holds an underscore ("zim_"): never a beginning that would take in WordPress' own.
			if ( is_string( $n ) && preg_match( '/^_?z[a-z]*_[a-z0-9_]*$/', $n ) ) {
				$names[] = $n;
			}
		}
		$out = array( 'label' => is_string( $list['label'] ?? null ) && '' !== $list['label'] ? $list['label'] : $label, 'names' => $names );
		foreach ( array( 'tables', 'columns', 'rows', 'belongs', 'held', 'posts', 'settings', 'people', 'records', 'goes', 'parts', 'files', 'make', 'before', 'again', 'older', 'renamed', 'as_is', 'marks', 'takes', 'says' ) as $part ) {
			$out[ $part ] = is_array( $list[ $part ] ?? null ) ? $list[ $part ] : array();
		}
		return $out;
	}

	/** Whose a name is: the area with the longest beginning that fits, or ''. A name kept hidden ("_zest_…") is its app's. */
	public static function area_of( string $name ): string {
		if ( isset( self::$whose[ $name ] ) ) {
			return self::$whose[ $name ];
		}
		$best = '';
		$len  = 0;
		$bare = ltrim( $name, '_' );
		foreach ( self::areas() as $area => $list ) {
			foreach ( $list['names'] as $n ) {
				if ( strlen( $n ) > $len && ( 0 === strpos( $name, $n ) || 0 === strpos( $bare, $n ) ) ) {
					$best = $area;
					$len  = strlen( $n );
				}
			}
		}
		if ( count( self::$whose ) > 5000 ) {
			self::$whose = array();
		}
		return self::$whose[ $name ] = $best;
	}

	/** An area's name as people see it. */
	public static function label( string $area ): string {
		return (string) ( self::areas()[ $area ]['label'] ?? __( 'Other', 'zorderz' ) );
	}

	/** Does a name fit a pattern ("*" stands for anything)? */
	public static function fits( string $pattern, string $name ): bool {
		if ( false === strpos( $pattern, '*' ) ) {
			return $pattern === $name;
		}
		return 1 === preg_match( '/^' . str_replace( '\*', '.*', preg_quote( $pattern, '/' ) ) . '$/D', $name );
	}

	/** The entry of a list that fits a name best: the name itself, else the longest pattern. Null when none does. */
	private static function best( array $list, string $name ): ?string {
		if ( isset( $list[ $name ] ) ) {
			return $name;
		}
		$best = null;
		foreach ( $list as $pattern => $x ) {
			$pattern = (string) $pattern;
			if ( false !== strpos( $pattern, '*' ) && ( null === $best || strlen( $pattern ) > strlen( $best ) ) && self::fits( $pattern, $name ) ) {
				$best = $pattern;
			}
		}
		return $best;
	}

	/**
	 * What the lists say of a name: [ go, area, kind, why, said ]. `said` is true when a list names it; when none does,
	 * the name's owner lets it go by the rule above, and the caller has its own say (a key by its name, a version mark).
	 *
	 * @param string $part 'tables' | 'posts' | 'settings' | 'people' | 'records'
	 * @return array{go:bool,area:string,kind:string,why:string,said:bool}
	 */
	public static function rule( string $part, string $name ): array {
		$area = self::area_of( $name );
		$out  = array( 'go' => '' !== $area, 'area' => $area, 'kind' => '', 'why' => '', 'said' => false );
		// What is kept on a person or a post may be another part's (an app writes the kernel's setting): every list is asked.
		$lists = in_array( $part, array( 'people', 'records' ), true ) ? array_keys( self::areas() ) : ( '' === $area ? array() : array( $area ) );
		$stay  = null;
		$goes  = null;
		$from  = $area;
		foreach ( $lists as $a ) {
			$list = self::areas()[ $a ];
			$s    = self::best( $list[ $part ], $name );
			$g    = self::best( $list['goes'], $name );
			if ( null !== $s && ( null === $stay || strlen( $s ) > strlen( $stay ) ) ) {
				$stay = $s;
				$from = $a;
			}
			if ( null !== $g && ( null === $goes || strlen( $g ) > strlen( $goes ) ) ) {
				$goes = $g;
				$out  = array( 'go' => true, 'area' => '' !== $area ? $area : $a, 'kind' => '', 'why' => (string) $list['goes'][ $g ], 'said' => true );
			}
		}
		// The closer of the two wins; the same words in both mean that it stays.
		if ( null !== $stay && ( null === $goes || $stay === $name || strlen( $stay ) >= strlen( $goes ) ) ) {
			$x = self::areas()[ $from ][ $part ][ $stay ];
			return array( 'go' => false, 'area' => $from, 'kind' => (string) ( $x[0] ?? 'state' ), 'why' => (string) ( $x[1] ?? '' ), 'said' => true );
		}
		return $out;
	}

	/** Does a list name this very setting among the ones that go ("goes")? A pattern does not count. */
	public static function named( string $name ): bool {
		$area = self::area_of( $name );
		return '' !== $area && isset( self::areas()[ $area ]['goes'][ $name ] );
	}

	/** One part of an area's list for a table (rows, belongs, make, before, again, older, renamed), or null. */
	public static function of_table( string $part, string $bare ) {
		$area = self::area_of( $bare );
		return '' === $area ? null : ( self::areas()[ $area ][ $part ][ $bare ] ?? null );
	}

	/** Of what kind the rows of a table are that an app holds back on the filter zdz_export_table_rows. Any app's list may say it. */
	public static function held( string $bare ): string {
		foreach ( self::areas() as $list ) {
			$x = self::best( $list['held'], $bare );
			if ( null !== $x && isset( self::kinds()[ $list['held'][ $x ] ] ) ) {
				return (string) $list['held'][ $x ];
			}
		}
		return 'own';
	}

	/** Why a column of a table goes out empty: [ kind, why ], or null when it goes as it is. */
	public static function column( string $bare, string $column ): ?array {
		$area = self::area_of( $bare );
		$x    = '' === $area ? null : ( self::areas()[ $area ]['columns'][ $bare . '.' . $column ] ?? null );
		return is_array( $x ) ? array( (string) ( $x[0] ?? 'state' ), (string) ( $x[1] ?? '' ) ) : null;
	}

	/** The parts of a setting that go out as another value: [ key => value ]. */
	public static function parts( string $setting ): array {
		$area = self::area_of( $setting );
		$x    = '' === $area ? null : ( self::areas()[ $area ]['parts'][ $setting ] ?? null );
		return is_array( $x ) ? $x : array();
	}

	/** Are this table's rows kept word for word? */
	public static function as_is( string $bare ): bool {
		$area = self::area_of( $bare );
		return '' !== $area && in_array( $bare, self::areas()[ $area ]['as_is'], true );
	}

	/** Post settings that are the SHA-256 of another: [ mark => of ], from every list. */
	public static function marks(): array {
		$out = array();
		foreach ( self::areas() as $list ) {
			$out += $list['marks'];
		}
		return $out;
	}

	/** What a record of this post type takes along that is not kept on it: [ post setting => [ callable, value ] ]. */
	public static function takes( string $type ): array {
		$area = self::area_of( $type );
		$x    = '' === $area ? null : ( self::areas()[ $area ]['takes'][ $type ] ?? null );
		return is_array( $x ) ? $x : array();
	}

	/**
	 * The apps' own folders: "area/name" => [ dir, types ]. A folder is asked for only when it is needed: the app that owns
	 * it may not have started on this site, and then its files are not there to be read.
	 *
	 * @return array<string,array{dir:string,types:string[]}>
	 */
	public static function folders(): array {
		$out = array();
		foreach ( self::areas() as $area => $list ) {
			foreach ( $list['files'] as $name => $f ) {
				if ( ! preg_match( '/^[a-z0-9-]+$/', (string) $name ) || ! is_callable( $f['dir'] ?? null ) ) {
					continue;
				}
				$dir = rtrim( str_replace( '\\', '/', (string) call_user_func( $f['dir'] ) ), '/' );
				if ( strlen( $dir ) < 4 || false !== strpos( $dir . '/', '/../' ) ) {
					continue; // no folder, or not one to read a business's files from
				}
				$types = array();
				foreach ( (array) ( $f['types'] ?? array() ) as $t ) {
					$t = strtolower( (string) $t );
					if ( preg_match( '/^[a-z0-9]{1,8}$/', $t ) && ! preg_match( '/^(?:php\d?|phtml|phar|phps|pht|cgi|pl|py|sh|exe|js|html?|svg|htaccess|ini)$/', $t ) ) {
						$types[] = $t;
					}
				}
				$out[ $area . '/' . $name ] = array( 'dir' => $dir, 'types' => $types );
			}
		}
		return $out;
	}

	/* ── a value that is locked ───────────────────────────────────────────── */

	/** The marks Zorderz puts before a value it has locked with this site's own key, and what must follow each. */
	const LOCKED = '/^(?:v1[so]|c1[so]|v1):[A-Za-z0-9+\/_=-]{36,}$|^zdzk1:[0-9a-f]{8}:[A-Za-z0-9+\/_=-]{20,}$/D';

	/**
	 * Is this text a value locked with a site's key? Its mark says so, or it opens with this site's key (ZDZ_Core_Crypto).
	 * $strict also takes a long unbroken run nobody can open: what a key looks like that another site's salts locked. A
	 * setting or a person's own setting is asked strictly; a table's cell is not, for a long run there may be anything.
	 */
	public static function sealed( string $v, bool $strict = false ): bool {
		$n = strlen( $v );
		if ( $n < 24 || $n > 1000000 || preg_match( '/[^A-Za-z0-9+\/=:_-]/', $v ) ) {
			return false; // every locked form is one run of these characters
		}
		if ( preg_match( self::LOCKED, $v ) ) {
			return true;
		}
		if ( ! class_exists( 'ZDZ_Core_Crypto' ) || 0 !== $n % 4 ) {
			return false; // the unmarked forms are whole base64
		}
		$form = ZDZ_Core_Crypto::decode( $v )[0];
		return ZDZ_Core_Crypto::FIXED === $form || ZDZ_Core_Crypto::PAIR === $form || 'vault' === $form || ( $strict && 'undecodable' === $form );
	}

	/**
	 * The keys and passwords this site has on Zorderz → Credentials, opened, so that a copy somebody pasted into a message
	 * or a note is found too. Only long ones: a short text could be anybody's words.
	 *
	 * @return string[]
	 */
	public static function own_keys(): array {
		$out = array();
		if ( ! class_exists( 'ZDZ_Core_Credentials' ) || ! method_exists( 'ZDZ_Core_Credentials', 'current_values' ) ) {
			return $out;
		}
		foreach ( ZDZ_Core_Credentials::services() as $svc => $def ) {
			foreach ( ZDZ_Core_Credentials::current_values( (string) $svc ) as $field => $v ) {
				$secret = isset( $def['fields'][ $field ] ) ? ! empty( $def['fields'][ $field ][1] ) : (bool) preg_match( '/key|secret|token|pass|header/i', (string) $field );
				if ( $secret && is_string( $v ) && strlen( $v ) >= 16 ) {
					$out[ $v ] = true;
				}
			}
		}
		return array_map( 'strval', array_keys( $out ) );
	}

	/* ── the parts every app shares ───────────────────────────────────────── */

	/** Zorderz' own list: the theme's tables and settings (zdz_, zorderz_). */
	private static function kernel(): array {
		$lock  = __( 'A lock held for a moment while something is saved.', 'zorderz' );
		$ver   = __( 'Which version of its tables this site has.', 'zorderz' );
		$key   = __( 'A key, or the record of one.', 'zorderz' );
		$again = __( 'When a service last failed, and how long it is left alone.', 'zorderz' );
		return array(
			'names'    => array( 'zdz_', 'zorderz_' ),
			'tables'   => array(
				'zdz_llm_holds'    => array( 'queue', __( 'Money set aside for Ai answers that were being written.', 'zorderz' ) ),
				'zdz_step_jobs'    => array( 'queue', __( 'Long tasks that were running here.', 'zorderz' ) ),
				'zdz_privacy_asks' => array( 'own', __( 'What an account in Privacy View asked to see, and what was allowed.', 'zorderz' ) ),
			),
			'columns'  => array(
				'zdz_sealed.sealed'          => array( 'sealed', __( 'The code itself. Where it belongs and who added it do go.', 'zorderz' ) ),
				'zdz_user_media.share_token' => array( 'key', __( 'The private part of a photo\'s address. The new site makes its own.', 'zorderz' ) ),
			),
			'settings' => array(
				'zdz_core_cred_*'                   => array( 'key', $key ),
				'zdz_keys_*'                        => array( 'key', $key ),
				'zdz_tok_*'                         => array( 'key', __( 'The sign-in to your billing system, and how it stands.', 'zorderz' ) ),
				'zdz_signin_log'                    => array( 'key', __( 'What happened on this site\'s sign-in page.', 'zorderz' ) ),
				'zdz_signin_events'                 => array( 'key', __( 'What happened on this site\'s sign-in page.', 'zorderz' ) ),
				'zdz_sealed_key_check'              => array( 'sealed', __( 'How this site knows its own key for gate codes.', 'zorderz' ) ),
				'zdz_sealed_scan_state'             => array( 'state', __( 'How far the search for codes in older words has come.', 'zorderz' ) ),
				'zdz_sealed_code_saved'             => array( 'sealed', __( 'That the recovery code of this site\'s key was written down.', 'zorderz' ) ),
				'zdz_core_gbp_status'               => array( 'link', __( 'How the connection to Google stands.', 'zorderz' ) ),
				'zdz_core_fb_consolidated'          => array( 'link', __( 'That this site tidied its billing sign-ins.', 'zorderz' ) ),
				'zdz_staging_pin'                   => array( 'link', __( 'Which address is the live site.', 'zorderz' ) ),
				'zdz_salt_fingerprints'             => array( 'state', __( 'How this site notices that its own secret keys changed.', 'zorderz' ) ),
				'zdz_kiosk_demo_store'              => array( 'state', __( 'The shared device\'s demo, while it is on.', 'zorderz' ) ),
				'zdz_kiosk_demo_store_at'           => array( 'state', __( 'The shared device\'s demo, while it is on.', 'zorderz' ) ),
				'zdz_privacy_view_declared'         => array( 'state', __( 'What the apps on this site say of themselves.', 'zorderz' ) ),
				'zdz_privacy_view_net'              => array( 'state', __( 'What the second reader of Privacy View found here.', 'zorderz' ) ),
				'zdz_privacy_view_second_reader'    => array( 'state', __( 'Whether the second reader is on. Switch it on again there.', 'zorderz' ) ),
				'zdz_privacy_view_gate_file'        => array( 'state', __( 'Whether the early gate\'s file is on this server.', 'zorderz' ) ),
				'zdz_team_files_state'              => array( 'state', __( 'How far this site is with making older photos private.', 'zorderz' ) ),
				'zdz_file_door'                     => array( 'state', __( 'Whether this server sends the addresses of stored files to Zorderz. The rule lies on the server: put it on the new one too, and press "Check the rule" there.', 'zorderz' ) ),
				'zdz_file_door_pace'                => array( 'state', __( 'When this site last looked for that rule.', 'zorderz' ) ),
				'zdz_file_door_busy'                => array( 'state', __( 'That somebody is writing that rule on this server right now.', 'zorderz' ) ),
				'zdz_*_schema'                      => array( 'state', $ver ),
				'zdz_*_db'                          => array( 'state', $ver ),
				'zdz_*_db_version'                  => array( 'state', $ver ),
				'zdz_apps_version'                  => array( 'state', $ver ),
				'zdz_audit_log_version'             => array( 'state', $ver ),
				'zdz_item_engine_version'           => array( 'state', $ver ),
				'zdz_rename_migration_*'            => array( 'state', $ver ),
				'zdz_migrated_*'                    => array( 'state', $ver ),
				'zdz_apps_autoinstall*'             => array( 'state', $ver ),
				'zdz_notifications_bell_seed'       => array( 'state', $ver ),
				'zdz_places_rekeyed'                => array( 'state', $ver ),
				'zdz_price_book_seen'               => array( 'state', __( 'Up to which change of the catalog the price list was looked at.', 'zorderz' ) ),
				'zdz_place_names'                   => array( 'state', __( 'Which list of place names lies on this server. Upload the list again on the new site.', 'zorderz' ) ),
				'zdz_team_files_*'                  => array( 'state', __( 'How far this site is with making older photos private. The new site looks at them all itself.', 'zorderz' ) ),
				'zdz_places_rekey_cursor'           => array( 'state', $ver ),
				'zdz_sample_loaded'                 => array( 'state', __( 'That the sample company was loaded here.', 'zorderz' ) ),
				'zdz_debug_*'                       => array( 'state', __( 'Whether this server writes a log for support.', 'zorderz' ) ),
				'zdz_audit_prune_last'              => array( 'state', __( 'When old log lines were last cleared.', 'zorderz' ) ),
				'zdz_llm_alerts_sent'               => array( 'state', __( 'Which spending notices went out.', 'zorderz' ) ),
				'zdz_llm_checks_last'               => array( 'state', __( 'What the last check of the Ai models said.', 'zorderz' ) ),
				'zdz_page_fetch_run_*'              => array( 'state', __( 'How many web pages the Ai has read today.', 'zorderz' ) ),
				'zdz_infer_*'                       => array( 'copy', __( 'The day of the work as it was read out of the paperwork. It is read again every hour.', 'zorderz' ) ),
				'zdz_breaker_*'                     => array( 'state', $again ),
				'zdz_guard_lock_*'                  => array( 'state', $lock ),
				'zdz_kd_lock_*'                     => array( 'state', $lock ),
				'zdz_pk_lock_*'                     => array( 'state', $lock ),
				'zdz_signin_lock_*'                 => array( 'state', $lock ),
				'zdz_apps_updating_lock'            => array( 'state', $lock ),
				'zdz_pv_ask_lock_*'                 => array( 'state', $lock ),
				'zdz_kpi_metrics_gen'               => array( 'state', __( 'A counter that tells screens to read again.', 'zorderz' ) ),
				'zdz_goal_version_counter'          => array( 'state', __( 'A counter that tells screens to read again.', 'zorderz' ) ),
				'zdz_field_prefs_version'           => array( 'state', __( 'A counter that tells screens to read again.', 'zorderz' ) ),
			),
			'people'   => array(
				'session_tokens'           => array( 'key', __( 'Where a person is signed in.', 'zorderz' ) ),
				'zdz_pk_*'                 => array( 'key', __( 'A person\'s passkeys, and whether they must use one.', 'zorderz' ) ),
				'zdz_signin_*'             => array( 'key', __( 'Sign-in codes and tries.', 'zorderz' ) ),
				'zdz_kiosk_demo'           => array( 'state', __( 'The shared device\'s demo, while it is on.', 'zorderz' ) ),
				'zdz_privacy_view_level'   => array( 'own', __( 'How much an account in Privacy View may see. An administrator chooses it again there. Until then it sees the least.', 'zorderz' ) ),
				'zdz_privacy_view_chat'    => array( 'own', __( 'Whether an account in Privacy View may use the chat. An administrator chooses it again there.', 'zorderz' ) ),
				'zdz_kpi_last_good_v2'     => array( 'copy', __( 'The numbers last shown on a person\'s Home Screen.', 'zorderz' ) ),
			),
			'goes'     => array(
				'zdz_core_fb_account_id'          => __( 'Which account at the billing system is yours. It opens nothing.', 'zorderz' ),
				'zdz_core_anthropic_workspace_id' => __( 'Which workspace is yours. It opens nothing.', 'zorderz' ),
				'zdz_core_ns_email'               => __( 'The address you use in the CRM. The key beside it stays.', 'zorderz' ),
				'zdz_core_review_bridge_url'      => __( 'Where your review bridge is. The key beside it stays.', 'zorderz' ),
				'zdz_price_book_version'          => __( 'Which price list is in use: your label for it, and when it came in.', 'zorderz' ),
				'zdz_project_code_seq_*'          => __( 'The last Project number given this year, so that no number is given twice.', 'zorderz' ),
				'zdz_contacts_started'            => __( 'Since when calls and visits are counted.', 'zorderz' ),
				'zdz_privacy_view'                => __( 'That an account sees less. It must hold on the new site from the first minute.', 'zorderz' ),
				'zdz_signin_managers'             => __( 'Who may hand out sign-in codes.', 'zorderz' ),
				'zdz_signin_issuer'               => __( 'Who may hand out sign-in codes.', 'zorderz' ),
				'zdz_signin_shared_outage_domains' => __( 'Which email companies share a fault. No sign-in is in it.', 'zorderz' ),
				'zdz_sealed'                      => __( 'Where a gate code is known, and who added it. The code itself stays.', 'zorderz' ),
				'zdz_sealed_code_words'           => __( 'The words your team uses for a gate code. No code is in it.', 'zorderz' ),
				'zdz_sealed_views'                => __( 'Who opened a gate code, and when.', 'zorderz' ),
				'zdz_llm_ledger.*_tokens'         => __( 'How long a question to the Ai and its answer were. That is what "tokens" are here: no key.', 'zorderz' ),
				'zdz_usage_daily'                 => __( 'How much each app was used, day by day.', 'zorderz' ),
				'zdz_party_code'                  => __( 'A person\'s letters on estimates and invoices. No key.', 'zorderz' ),
				'zdz_login_aliases'               => __( 'Other addresses of the same person.', 'zorderz' ),
				'zdz_consent_seen'                => __( 'That a person was asked how their chats may be used.', 'zorderz' ),
				'zdz_tour_state'                  => __( 'That a person has seen the guided tour.', 'zorderz' ),
				'zdz_tour_team_state'             => __( 'That a person has seen the guided tour.', 'zorderz' ),
				'zdz_last_login'                  => __( 'When a person last signed in, as the people page shows it.', 'zorderz' ),
			),
			'make'     => array(
				'zdz_media_shares'            => array( 'ZDZ_Media_Share', 'ensure_table' ),
				'zdz_price_book_entitlements' => array( 'ZDZ_Price_Book', 'ensure_tables' ),
				'zdz_price_book_versions'     => array( 'ZDZ_Price_Book_Versions', 'ensure_table' ),
			),
			'before'   => array(
				// The new site settles its own key while it has no codes yet: rows whose code stayed behind would read as locked.
				'zdz_sealed' => array( 'ZDZ_Sealed', 'can_keep' ),
			),
			'again'    => array(
				'zdz_places' => array( 'zdz_places_rekeyed', 'zdz_places_rekey_cursor' ),
			),
			'says'     => array(
				__( 'The links customers hold, to a receipt, a pay page or an agreement, go on working when the new site takes over this site\'s address, or when the old address leads to the new one.', 'zorderz' ),
				__( 'An account in Privacy View sees the least on the new site, and none of the apps are open to it, until an administrator there opens them again.', 'zorderz' ),
				__( 'Identity Packs and agreement templates that somebody added on this site or copied onto the server are not in the file. Copy their folders (wp-content/zorderz-identity and wp-content/zorderz-agreements) yourself.', 'zorderz' ),
			),
		);
	}
}
