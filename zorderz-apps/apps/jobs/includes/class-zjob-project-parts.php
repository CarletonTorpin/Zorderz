<?php
/**
 * ZJOB_Project_Parts — the parts of an opened Project and of its card in the list.
 *
 * A part is one subject ("people", "sold", "billing"): what the server knows about it, and the script that draws it.
 * Each has a class of its own (includes/parts/class-zjob-part-<name>.php, loaded where it exists) and a script of its own
 * (assets/js/part-<name>.js, put on the page where it exists, as is assets/css/part-<name>.css), and adds itself here:
 *
 *   ZJOB_Project_Parts::add( 'people', array(
 *       'detail' => callable( array $project, array $jobs, int $user_id, array $visible_jobs ): ?array   what the opened Project gets
 *       'cards'  => callable( string[] $project_ids, int $user_id ): array                               project id => what its card gets
 *       'pv'     => false   true: its answer may be shown, coded, in Privacy View (the default is no: the part is left out)
 *   ) );
 *
 * The answers are in the replies under `parts`, by name. A part that fails, or has nothing to say (null), is left out and
 * the rest is shown. Whoever may open the Project was asked before any part is; a part decides for itself who may see
 * money, and what else only some may see. Its own requests check the person and the Project again.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Project_Parts {

	/** The parts, in the order they are asked. A name without a class or a script is simply not there. */
	const NAMES = array( 'stage', 'progress', 'codes', 'search', 'install', 'closeout', 'sold', 'billing', 'agreement', 'people', 'teams', 'homes', 'repair', 'marks', 'activity', 'history', 'reach', 'paper', 'tests' );

	/** @var array name => array */
	private static $parts = array();

	public static function add( string $name, array $part ): void {
		self::$parts[ $name ] = $part + array( 'detail' => null, 'cards' => null, 'pv' => false );
	}

	public static function has( string $name ): bool {
		return isset( self::$parts[ $name ] );
	}

	/** Load the classes that are there; each adds itself when its init() runs. */
	public static function boot(): void {
		foreach ( self::NAMES as $n ) {
			$f = __DIR__ . '/parts/class-zjob-part-' . $n . '.php';
			if ( is_file( $f ) ) {
				require_once $f;
				$c = 'ZJOB_Part_' . ucfirst( $n );
				if ( is_callable( array( $c, 'init' ) ) ) {
					$c::init();
				}
			}
		}
	}

	/** The scripts that are there: handles, on the page before the hub's own. */
	public static function scripts(): array {
		$out = array();
		foreach ( self::NAMES as $n ) {
			$f = 'assets/js/part-' . $n . '.js';
			if ( is_file( ZJOB_DIR . $f ) ) {
				wp_enqueue_script( 'zjob-part-' . $n, ZJOB_URL . $f, array(), zjob_asset_ver( $f ), true );
				$out[] = 'zjob-part-' . $n;
			}
			$c = 'assets/css/part-' . $n . '.css'; // its own styles, where it has any
			if ( is_file( ZJOB_DIR . $c ) ) {
				wp_enqueue_style( 'zjob-part-' . $n, ZJOB_URL . $c, array( 'zjob-projects' ), zjob_asset_ver( $c ) );
			}
		}
		return $out;
	}

	private static function open( array $part ): bool {
		return ! empty( $part['pv'] ) || ! ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() );
	}

	/** What the parts say of an opened Project: name => array. */
	public static function detail( array $project, array $jobs, int $uid, array $visible ): array {
		$out = array();
		foreach ( self::$parts as $n => $part ) {
			if ( ! is_callable( $part['detail'] ) || ! self::open( $part ) ) {
				continue;
			}
			try {
				$v = call_user_func( $part['detail'], $project, $jobs, $uid, $visible );
			} catch ( \Throwable $e ) {
				error_log( 'Zorderz Jobs: the part "' . $n . '" of a Project could not be read (' . get_class( $e ) . ').' );
				continue;
			}
			if ( is_array( $v ) ) {
				$out[ $n ] = $v;
			}
		}
		return $out;
	}

	/** What the parts say on the cards of a list: project id => name => array. */
	public static function cards( array $ids, int $uid ): array {
		$out = array();
		foreach ( $ids ? self::$parts : array() as $n => $part ) {
			if ( ! is_callable( $part['cards'] ) || ! self::open( $part ) ) {
				continue;
			}
			try {
				$all = (array) call_user_func( $part['cards'], array_map( 'strval', $ids ), $uid );
			} catch ( \Throwable $e ) {
				error_log( 'Zorderz Jobs: the part "' . $n . '" of the Projects list could not be read (' . get_class( $e ) . ').' );
				continue;
			}
			foreach ( $all as $id => $v ) {
				if ( is_array( $v ) ) {
					$out[ (string) $id ][ $n ] = $v;
				}
			}
		}
		return $out;
	}

	/** Tests: forget every part. */
	public static function reset(): void {
		self::$parts = array();
	}
}
