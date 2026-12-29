<?php
/**
 * ZL_Progress: how far a running search has come, for the page that waits for it.
 *
 * One transient a search. Every request that works on it writes the time of its last sign of life (stage(), heartbeat()): a
 * search that has been silent for STALL_THRESHOLD_S is taken as stuck, and the page says so while it goes on watching.
 *
 *   batch_id, stage (words for a person), stage_key (the step, in one word), started_at, updated_at, done, failed,
 *   error_message; get() adds elapsed_s, stalled and stall_threshold_s.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Progress {

	/** How long the record is kept: a search that stopped can still be read hours later. */
	const TTL_SECONDS = 6 * HOUR_IN_SECONDS;

	/** Silent for this many seconds: stuck, for the page that watches. */
	const STALL_THRESHOLD_S = 120;


	/**
	 * A search starts.
	 *
	 * @param int    $batch_id
	 * @param string $initial_stage
	 * @return void
	 */
	public static function start( $batch_id, $initial_stage = 'Starting…' ) {
		$batch_id = (int) $batch_id;
		if ( $batch_id <= 0 ) {
			return;
		}
		$payload = array(
			'batch_id'      => $batch_id,
			'stage'         => (string) $initial_stage,
			'stage_key'     => 'start',
			'elapsed_s'     => 0,
			'started_at'    => time(),
			'updated_at'    => time(),
			'done'          => false,
			'failed'        => false,
			'error_message' => '',
		);
		set_transient( self::key( $batch_id ), $payload, self::TTL_SECONDS );
	}

	/**
	 * The next step.
	 *
	 * @param int    $batch_id
	 * @param string $stage     words for a person
	 * @param string $stage_key the step, in one word
	 * @return void
	 */
	public static function stage( $batch_id, $stage, $stage_key = '' ) {
		self::patch( $batch_id, array(
			'stage'     => (string) $stage,
			'stage_key' => (string) $stage_key,
		) );
	}

	/**
	 * Still working, nothing new to say.
	 *
	 * @param int $batch_id
	 * @return void
	 */
	public static function heartbeat( $batch_id ) {
		self::patch( $batch_id, array() );
	}

	/**
	 * It ended well.
	 *
	 * @param int $batch_id
	 * @return void
	 */
	public static function complete( $batch_id ) {
		self::patch( $batch_id, array(
			'done'      => true,
			'failed'    => false,
			'stage'     => 'Complete',
			'stage_key' => 'complete',
		) );
	}

	/**
	 * It failed.
	 *
	 * @param int    $batch_id
	 * @param string $message
	 * @return void
	 */
	public static function fail( $batch_id, $message ) {
		self::patch( $batch_id, array(
			'done'          => true,
			'failed'        => true,
			'error_message' => (string) $message,
			'stage'         => 'Failed',
			'stage_key'     => 'failed',
		) );
	}

	/**
	 * The record as it is now, or null.
	 *
	 * @param int $batch_id
	 * @return array|null
	 */
	public static function get( $batch_id ) {
		$batch_id = (int) $batch_id;
		if ( $batch_id <= 0 ) {
			return null;
		}
		$raw = get_transient( self::key( $batch_id ) );
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$started = (int) ( $raw['started_at'] ?? time() );
		$raw['elapsed_s']        = max( 0, time() - $started );
		$raw['stalled']          = ! ( $raw['done'] ?? false )
			&& ( time() - (int) ( $raw['updated_at'] ?? time() ) ) > self::STALL_THRESHOLD_S;
		$raw['stall_threshold_s'] = self::STALL_THRESHOLD_S;
		return $raw;
	}

	/**
	 * Change these fields, and say that the search is alive.
	 *
	 * @param int   $batch_id
	 * @param array $patch
	 * @return void
	 */
	private static function patch( $batch_id, array $patch ) {
		$batch_id = (int) $batch_id;
		if ( $batch_id <= 0 ) {
			return;
		}
		$cur = self::get( $batch_id );
		if ( ! is_array( $cur ) ) {
			self::start( $batch_id );
			$cur = self::get( $batch_id );
			if ( ! is_array( $cur ) ) {
				return;
			}
		}
		$merged = array_merge( $cur, $patch );
		$merged['updated_at'] = time();
		set_transient( self::key( $batch_id ), $merged, self::TTL_SECONDS );
	}

	private static function key( $batch_id ) {
		return 'zlg_batch_progress_' . (int) $batch_id;
	}
}
