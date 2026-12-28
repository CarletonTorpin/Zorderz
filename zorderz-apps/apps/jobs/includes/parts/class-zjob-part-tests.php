<?php
/**
 * ZJOB_Part_Tests — test work kept out of the lists, where the business wants it so.
 *
 * Off by default: a test Project stands in the lists like any other. With the rule `hide_tests` on (Settings → Zorderz Jobs,
 * or rules.yml `jobs.rules.hide_tests`), tests are left out of the Projects list, of its search, and of My next for
 * everybody; an administrator finds them in a section of their own at the end of the list, and in the search. Nothing is
 * deleted, and whoever may open a test still opens it from its job.
 *
 * A test is a Project whose customer or business has the word "test" in its name (ZJOB_Jobs::is_test_name()), or one an
 * administrator said is a test. A real customer with that word in the name is put back by saying "Not a test". An account
 * in Privacy View sees its own tests as before, and never says what a test is.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Part_Tests {

	public static function init(): void {
		ZJOB_Project_Parts::add( 'tests', array( 'detail' => array( __CLASS__, 'detail' ) ) );
		add_filter( 'zjob_projects_words', array( __CLASS__, 'words' ) );
		add_action( 'wp_ajax_zjob_project_say_test', array( __CLASS__, 'ajax' ) );
		// No _nopriv variant.
	}

	/** Are tests kept out of the lists here? */
	public static function on(): bool {
		return class_exists( 'ZJOB_Rules' ) && ZJOB_Rules::hide_tests();
	}

	/** May this person say what is a test? An administrator; never the shared device or an account in Privacy View. */
	public static function may_say( int $uid ): bool {
		return $uid > 0 && ZJOB_Project_Marks::ready() && ! ZJOB_Privacy_View::on() && class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_admin( $uid ) && ! ZDZ_Hierarchy::is_kiosk( $uid )
			&& ! ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) );
	}

	/** What a list does with tests for this person: 'as_ever' | 'apart' (a section at its end) | 'out'. */
	public static function in_lists( int $uid ): string {
		if ( ! self::on() || ZJOB_Privacy_View::on() ) {
			return 'as_ever'; // an account in Privacy View has only its own tests to work with
		}
		return self::may_say( $uid ) ? 'apart' : 'out';
	}

	public static function words( $words ): array {
		return array(
			'testsOn'   => __( 'This is a test', 'zorderz' ),
			'testsReal' => __( 'Not a test', 'zorderz' ),
			'testsAuto' => __( 'Go by the name again', 'zorderz' ),
		) + (array) $words;
	}

	/** What an administrator reads on an opened Project: { line, say: what can be said } or null. */
	public static function detail( array $project, array $jobs, int $uid, array $visible ): ?array {
		unset( $jobs, $visible );
		return self::on() && self::may_say( $uid ) ? self::view( (string) ( $project['id'] ?? '' ) ) : null;
	}

	/** { line, say: 'test' | 'real', auto: may what was said be taken back? } */
	private static function view( string $pid ): array {
		$said = ZJOB_Project_Marks::test_mark( $pid );
		$row  = ( ZJOB_Part_Stage::rows( array( $pid ) ) ?? array() )[ $pid ] ?? array();
		$test = ! empty( $row['is_test'] );
		if ( 'test' === $said ) {
			$line = __( 'An administrator said that this is a test. It is kept out of everybody\'s list.', 'zorderz' );
		} elseif ( $test ) {
			$line = __( 'This looks like a test by its customer\'s name. It is kept out of everybody\'s list.', 'zorderz' );
		} elseif ( 'real' === $said ) {
			$line = __( 'An administrator said that this is not a test.', 'zorderz' );
		} else {
			$line = '';
		}
		return array( 'line' => $line, 'say' => $test ? 'real' : 'test', 'auto' => '' !== $said );
	}

	/**
	 * Say that a Project is a test, or is none, or that its name decides again.
	 *
	 * @param string $say 'test' | 'real' | 'auto'
	 * @return true|array{0:string,1:int} true, or the words and the status of the refusal
	 */
	public static function say( string $pid, string $say, int $uid ) {
		if ( ! self::on() || ! self::may_say( $uid ) ) {
			return array( __( 'Only an administrator can say what is a test.', 'zorderz' ), 403 );
		}
		$p = in_array( $say, array( 'test', 'real', 'auto' ), true ) && ZJOB_Project_Locate::is_id( $pid ) ? Zjob_Project::get( $pid ) : null;
		if ( ! $p || ! Zjob_Project_Visibility::may_view_project( $uid, $p ) ) {
			return array( __( 'That project is not available.', 'zorderz' ), 404 );
		}
		if ( ! ZJOB_Project_Marks::say_test( $pid, 'auto' === $say ? '' : $say, $uid ) ) {
			return array( __( 'That could not be saved. Try again.', 'zorderz' ), 500 );
		}
		ZJOB_Project_Locate::refresh( $pid ); // the address index keeps whether it is a test
		ZJOB_Part_Stage::refresh( array( $pid ) );
		return true;
	}

	/** POST zjob_project_say_test { nonce, project_id, say } -> { tests }. */
	public static function ajax(): void {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		$pid = isset( $_POST['project_id'] ) ? sanitize_text_field( wp_unslash( $_POST['project_id'] ) ) : '';
		$r   = self::say( $pid, isset( $_POST['say'] ) ? sanitize_key( wp_unslash( $_POST['say'] ) ) : '', $uid );
		if ( true !== $r ) {
			wp_send_json_error( array( 'message' => $r[0] ), $r[1] );
		}
		wp_send_json_success( array( 'tests' => self::view( $pid ) ) );
	}
}
