<?php
/**
 * ZJOB_Project_Follow — where a quote stands with its customer, and whose move that is, asked of the Estimates app.
 *
 * WHO KNOWS WHAT. Estimates owns the rhythm, the record of what was tried and who may press a button. This class knows
 * which estimates a Project holds (the `estimate` references, whose ids are Estimates' own row ids) and asks:
 *
 *   zdz_estimate_followups( array(), int $viewer, int[] $row_ids, bool $with_tap )
 *       { rows: { row id: { stage, due, on_list, line, back_on, number, tap } }, reach }
 *   zdz_estimate_followups_due( null, int $viewer, bool $mine )
 *       the row ids due now ($mine: only this person's to follow up), or null when it has nothing to say
 *
 * It keeps no copy. With Estimates gone, its rhythm switched off, or an answer that throws, every answer here is
 * "nothing": no line, no filter, no button and no step, and the list is what it is without them.
 *
 * WHAT GOES TO THE PAGE: the stage, whether somebody has to act, the line (Estimates' own words: no name, no address and
 * no amount) and, on an opened Project only, what the three buttons need to post to Estimates themselves. Never the
 * estimate's number. The shared device is told nothing; an account in Privacy View gets the words and no button.
 *
 * WHOSE MOVE: when a Project holds several open estimates, the line shown is the most pressing one's (RANK).
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Project_Follow {

	/** The stages, the most pressing first. A stage that is not here (declined, closed, a draft) has nothing to say. */
	const RANK = array( 'replied' => 0, 'last_check' => 1, 'due' => 2, 'unopened' => 3, 'waiting' => 4, 'last_done' => 5, 'resting' => 6, 'older' => 7 );

	/** Follow-ups one person's My next lists; the rest are under the list's own Follow up filter. */
	const STEPS_MAX = 20;

	/** Does Estimates say where its open estimates stand? */
	public static function available(): bool {
		return function_exists( 'has_filter' ) && false !== has_filter( 'zdz_estimate_followups' );
	}

	/** A person, never the shared device. */
	private static function may_ask( int $uid ): bool {
		return $uid > 0 && ( ! class_exists( 'ZJOB_My_Next' ) || ZJOB_My_Next::is_person( $uid ) );
	}

	private static function privacy_view( int $uid ): bool {
		return class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid );
	}

	/** Which estimates each of these Projects holds (Zjob_Project::estimates_of()). @param string[] $pids */
	public static function estimates_of( array $pids ): ?array {
		return Zjob_Project::estimates_of( $pids );
	}

	/** Estimates' answer about these rows, or null when it says nothing. */
	private static function ask( int $uid, array $row_ids, bool $with_tap ): ?array {
		$ans = apply_filters( 'zdz_estimate_followups', array(), $uid, array_values( array_unique( array_map( 'intval', $row_ids ) ) ), $with_tap );
		return is_array( $ans ) && is_array( $ans['rows'] ?? null ) ? $ans : null;
	}

	/** The most pressing line among a Project's estimates: [ estimate row id, its row ], or null. PURE. */
	public static function most_pressing( array $row_ids, array $rows ): ?array {
		$best = null;
		foreach ( $row_ids as $id ) {
			$l = $rows[ $id ] ?? null;
			if ( ! is_array( $l ) || ! is_string( $l['line'] ?? null ) || '' === $l['line'] || ! isset( self::RANK[ (string) ( $l['stage'] ?? '' ) ] ) ) {
				continue;
			}
			if ( null === $best || self::RANK[ $l['stage'] ] < self::RANK[ $best[1]['stage'] ] ) {
				$best = array( (int) $id, $l );
			}
		}
		return $best;
	}

	/** Of several Projects' lines (lines()), the most pressing; null for none. PURE. */
	public static function first_of( array $lines ): ?array {
		uasort( $lines, static function ( $a, $b ) {
			return self::RANK[ $a['stage'] ] <=> self::RANK[ $b['stage'] ];
		} );
		return $lines ? reset( $lines ) : null;
	}

	/** What of a line may go to a page. PURE. */
	private static function shown( array $l ): array {
		return array(
			'stage'   => (string) $l['stage'],
			'due'     => ! empty( $l['due'] ),
			'on_list' => ! empty( $l['on_list'] ),
			'line'    => (string) $l['line'],
			'back_on' => is_string( $l['back_on'] ?? null ) ? $l['back_on'] : '',
		);
	}

	/**
	 * The line of each Project that has one: [ project id => { stage, due, on_list, line, back_on } ].
	 *
	 * @param string[] $pids Projects this person has already been found to be able to open
	 */
	public static function lines( array $pids, int $uid ): array {
		if ( ! self::may_ask( $uid ) || ! self::available() ) {
			return array();
		}
		try {
			$of  = self::estimates_of( $pids );
			$ans = $of ? self::ask( $uid, array_merge( ...array_values( $of ) ), false ) : null;
			$out = array();
			foreach ( $ans ? $of : array() as $pid => $ids ) {
				$best = self::most_pressing( $ids, $ans['rows'] );
				if ( $best ) {
					$out[ (string) $pid ] = self::shown( $best[1] );
				}
			}
			return $out;
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: where the quotes stand could not be read (' . get_class( $e ) . ').' );
			return array();
		}
	}

	/**
	 * One opened Project's line, with what the three buttons need when this person may press them:
	 * { line: { stage, due, on_list, line, back_on, tap? }, reach: … or null }, or null when there is no line.
	 */
	public static function of_project( string $pid, int $uid ): ?array {
		if ( ! self::may_ask( $uid ) || ! self::available() ) {
			return null;
		}
		try {
			$ids  = self::estimates_of( array( $pid ) )[ $pid ] ?? array();
			$ans  = $ids ? self::ask( $uid, $ids, true ) : null;
			$best = $ans ? self::most_pressing( $ids, $ans['rows'] ) : null;
			if ( ! $best ) {
				return null;
			}
			$line  = self::shown( $best[1] );
			$tap   = is_array( $best[1]['tap'] ?? null ) && ! self::privacy_view( $uid ) ? $best[1]['tap'] : array();
			$reach = $tap ? self::reach( $ans['reach'] ?? null ) : null;
			if ( $tap && $reach && (int) ( $tap['id'] ?? 0 ) === $best[0] ) {
				$line['tap'] = array(
					'id'          => $best[0],
					'expect'      => is_scalar( $tap['expect'] ?? null ) ? (string) $tap['expect'] : '',
					'nonce'       => is_scalar( $tap['nonce'] ?? null ) ? (string) $tap['nonce'] : '',
					'reach_nonce' => is_scalar( $tap['reach_nonce'] ?? null ) ? (string) $tap['reach_nonce'] : '',
				);
			}
			return array( 'line' => $line, 'reach' => isset( $line['tap'] ) ? $reach : null );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: where a quote stands could not be read (' . get_class( $e ) . ').' );
			return null;
		}
	}

	/**
	 * What Estimates says its three buttons are, kept to its words: { v, actions: [ { kind, label } ], how: { email, text,
	 * call: [ { code, label } ] }, outcomes: [ { code, label, declined } ], max_note }. Null without a button. PURE apart from
	 * the key cleaner.
	 */
	public static function reach( $r ): ?array {
		$kinds = array( 'email', 'text', 'call' );
		$list  = static function ( $v, string $key ): array {
			$out = array();
			foreach ( is_array( $v ) ? $v : array() as $x ) {
				$k = is_array( $x ) && is_scalar( $x[ $key ] ?? null ) ? sanitize_key( (string) $x[ $key ] ) : '';
				if ( '' !== $k ) {
					$out[] = array( $key => $k, 'label' => is_scalar( $x['label'] ?? null ) ? (string) $x['label'] : '' ) + ( isset( $x['declined'] ) ? array( 'declined' => ! empty( $x['declined'] ) ) : array() );
				}
			}
			return $out;
		};
		$acts = array_values( array_filter( $list( is_array( $r ) ? ( $r['actions'] ?? null ) : null, 'kind' ), static function ( $a ) use ( $kinds ) {
			return in_array( $a['kind'], $kinds, true );
		} ) );
		if ( ! $acts ) {
			return null;
		}
		$how = array();
		foreach ( $kinds as $k ) {
			$how[ $k ] = $list( $r['how'][ $k ] ?? null, 'code' );
		}
		return array( 'v' => 1, 'actions' => $acts, 'how' => $how, 'outcomes' => $list( $r['outcomes'] ?? null, 'code' ), 'max_note' => max( 1, min( 5000, (int) ( $r['max_note'] ?? 1000 ) ) ) );
	}

	/* ── what is due ─────────────────────────────────────────────────────────────────────────────────── */

	/** The estimate rows due now, or null when Estimates has nothing to say. */
	private static function due_rows( int $uid, bool $mine ): ?array {
		if ( ! self::may_ask( $uid ) || ! function_exists( 'has_filter' ) || ! has_filter( 'zdz_estimate_followups_due' ) ) {
			return null;
		}
		$ids = apply_filters( 'zdz_estimate_followups_due', null, $uid, $mine );
		return is_array( $ids ) ? array_values( array_unique( array_filter( array_map( 'intval', array_filter( $ids, 'is_scalar' ) ), static function ( $i ) {
			return $i > 0;
		} ) ) ) : null;
	}

	/**
	 * The Projects whose quotes somebody has to follow up now, for the list's Follow up filter. Null: the filter is not
	 * offered. These ids only ever narrow a list: which of them this person sees is still the list's own rule.
	 *
	 * @return string[]|null
	 */
	public static function due_project_ids( int $uid ): ?array {
		try {
			$rows = self::due_rows( $uid, false );
			if ( ! $rows ) {
				return $rows;
			}
			$of = Zjob_Project::ref_owners( 'estimate', $rows );
			return null === $of ? null : array_values( array_unique( array_map( 'strval', $of ) ) );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: which quotes are due could not be read (' . get_class( $e ) . ').' );
			return null;
		}
	}

	/**
	 * This person's own follow-ups as My next steps, the most pressing first. One on a Project they may open opens it at
	 * its next step; any other opens Estimates, which has already found the quote to be theirs.
	 */
	public static function my_steps( int $uid ): array {
		try {
			$rows = self::due_rows( $uid, true );
			$ans  = $rows ? self::ask( $uid, $rows, false ) : null;
			$of   = $ans ? Zjob_Project::ref_owners( 'estimate', $rows ) : array();
			if ( ! $ans || null === $of ) {
				return array();
			}
			$facts = $of ? Zjob_Project::brief( array_values( $of ) ) : array();
			$out   = array();
			foreach ( $rows as $id ) {
				$best = self::most_pressing( array( $id ), $ans['rows'] );
				if ( ! $best || empty( $best[1]['due'] ) ) {
					continue;
				}
				$pid = (string) ( $of[ $id ] ?? '' );
				$p   = '' !== $pid ? ( $facts[ $pid ] ?? null ) : null;
				if ( $p && ! Zjob_Project_Visibility::may_view_project( $uid, $p ) ) {
					$p = null;
				}
				$out[] = array( 'rank' => self::RANK[ $best[1]['stage'] ], 'id' => $id, 'pid' => $p ? $pid : '', 'project' => $p, 'row' => $best[1] );
			}
			usort( $out, static function ( $a, $b ) {
				return array( $a['rank'], $a['id'] ) <=> array( $b['rank'], $b['id'] );
			} );
			$items = array();
			foreach ( $out as $x ) {
				$key = 'follow:' . ( '' !== $x['pid'] ? $x['pid'] : 'estimate-' . $x['id'] );
				if ( ! isset( $items[ $key ] ) && count( $items ) < self::STEPS_MAX ) { // a Project's quotes are one step, its most pressing one's
					$items[ $key ] = self::step( $key, $x );
				}
			}
			return array_values( $items );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: the quotes to follow up could not be read (' . get_class( $e ) . ').' );
			return array();
		}
	}

	private static function step( string $key, array $x ): array {
		$number = trim( (string) ( $x['row']['number'] ?? '' ) );
		$f      = '' !== $x['pid'] ? Zjob_Project::customer_facts( $x['pid'] ) : array( 'name' => '', 'business' => '', 'address' => '' );
		return array(
			'key'     => $key,
			'step'    => 'follow',
			'label'   => ZJOB_My_Next::labels()['follow'],
			'why'     => (string) $x['row']['line'],
			'when'    => '',
			'project' => array(
				'id'       => $x['pid'],
				/* translators: %s: estimate number */
				'code'     => '' !== $x['pid'] ? (string) $x['project']['human_code'] : ( '' !== $number ? sprintf( __( 'Estimate %s', 'zorderz' ), $number ) : __( 'An estimate', 'zorderz' ) ),
				'customer' => '' !== $f['name'] ? $f['name'] : $f['business'],
				'city'     => '' !== $f['address'] ? ZJOB_My_Next::city_of( $f['address'] ) : '',
			),
			'cut_by'  => '',
			'start'   => '' !== $x['pid']
				? array( 'app' => 'projects', 'options' => array( 'project_id' => $x['pid'], 'at' => 'next' ), 'label' => __( 'Open the project', 'zorderz' ) )
				: array( 'app' => 'estimate-creator', 'options' => array( 'estimate_id' => $x['id'] ), 'label' => __( 'Open Estimates', 'zorderz' ) ),
		);
	}
}
