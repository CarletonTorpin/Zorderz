<?php
/**
 * ZDZ_Sealed_Scan -- codes that were already typed: found in the apps' stored words, and sealed (Zorderz → Gate code key).
 *
 * Gate, lockbox, alarm, door, and keypad codes are sealed as they are typed. What was written before that, or while no code
 * could be kept, still stands in plain words in the apps' records. An administrator counts it first, which changes
 * nothing, and then seals it:
 *
 *   Sources   each app names its own columns on the filter `zdz_sealed_scan_sources`: key => {
 *               app, what     how the page names it
 *               table, key    the table, and its whole-number key
 *               cols          column => 'text' or 'json' (every string inside it is read by itself)
 *               also          further columns the callables below need
 *               only          optional callable( row ): bool, false for a row that is left alone
 *               scope         callable( row ) => the record a code is sealed under ([ 'job', '12' ]), or null: cut only }
 *   Sealing   a row is written only if it still holds what was read (somebody changing it meanwhile wins), and only then
 *             are its codes put in the vault, each once for the record. A row that was not written files nothing, and a
 *             written one has no code left to find, so nothing is ever filed twice.
 *   A press   works for BUDGET seconds at most and says so when more is left; the next one goes on from there.
 *
 * Whoever may manage the codes' key, and only while a code can be kept. No code is ever shown, returned, or logged. The
 * billing system's own copies are not touched: the page says so.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Sealed_Scan {

	const STATE  = 'zdz_sealed_scan_state';
	const BUDGET = 20;
	const BATCH  = 200;

	public static function boot() {
		add_action( 'zdz_sealed_admin_after', array( __CLASS__, 'section' ) );
	}

	/** The sources that can be read here: each with its table on this site. */
	public static function sources() {
		$out = array();
		foreach ( (array) apply_filters( 'zdz_sealed_scan_sources', array() ) as $k => $s ) {
			if ( is_array( $s ) && ! empty( $s['cols'] ) && is_array( $s['cols'] ) && ! empty( $s['table'] ) && self::there( (string) $s['table'] ) ) {
				$out[ (string) $k ] = $s + array( 'app' => '', 'what' => (string) $k, 'key' => 'id', 'also' => array(), 'only' => null, 'scope' => null );
			}
		}
		return $out;
	}

	private static function there( $t ) {
		global $wpdb;
		return 1 === preg_match( '/\A[A-Za-z0-9_]+\z/', $t ) && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t;
	}

	/* ------------------------------------------------------------------ finding and cutting */

	/**
	 * The codes in one text: [ [ start, length, kind, words ], ... ]. A "door" match counts only when its words say code,
	 * pin, combo, or key: a number after "door" is as likely its size.
	 */
	private static function spans( $text ) {
		$out = array();
		if ( ! is_string( $text ) || '' === $text || ! ZDZ_Sealed::might_have_code( $text ) ) {
			return $out;
		}
		foreach ( ZDZ_Sealed::find( $text ) as $h ) {
			$w = substr( $text, (int) $h[0], (int) $h[1] );
			if ( 'door' !== $h[2] || preg_match( '/code|pin|combo|key/i', $w ) ) {
				$out[] = array( (int) $h[0], (int) $h[1], (string) $h[2], $w );
			}
		}
		return $out;
	}

	/**
	 * A stored value with every code cut, nothing kept yet: [ the new value, the codes ]. A JSON value goes back as it was
	 * written apart from the words that held a code; one that cannot be read is taken as plain text.
	 */
	public static function cut_value( $v, $type ) {
		$v     = (string) $v;
		$codes = array();
		$one   = static function ( $s ) use ( &$codes ) {
			$sp    = self::spans( $s );
			$codes = array_merge( $codes, $sp );
			foreach ( array_reverse( $sp ) as $p ) {
				$s = substr( $s, 0, $p[0] ) . ZDZ_Sealed::label( $p[2] ) . substr( $s, $p[0] + $p[1] );
			}
			return $s;
		};
		$tree = 'json' === $type ? json_decode( $v ) : null;
		if ( ! is_array( $tree ) && ! is_object( $tree ) ) {
			$new = $one( $v );
			return array( $new, $codes );
		}
		$walk = static function ( $x ) use ( &$walk, $one ) {
			if ( is_string( $x ) ) {
				return $one( $x );
			}
			if ( is_array( $x ) ) {
				return array_map( $walk, $x );
			}
			if ( is_object( $x ) ) {
				foreach ( get_object_vars( $x ) as $k => $y ) {
					$x->{$k} = $walk( $y );
				}
			}
			return $x;
		};
		$tree = $walk( $tree );
		if ( ! $codes ) {
			return array( $v, array() );
		}
		$new = wp_json_encode( $tree, JSON_PRESERVE_ZERO_FRACTION | ( false === strpos( $v, '\\u' ) ? JSON_UNESCAPED_UNICODE : 0 ) | ( false === strpos( $v, '\\/' ) ? JSON_UNESCAPED_SLASHES : 0 ) );
		return is_string( $new ) ? array( $new, $codes ) : array( $v, array() );
	}

	/** One row: [ column => its new words ], and the codes that were in them. */
	private static function read_row( array $src, array $r ) {
		$set   = array();
		$codes = array();
		if ( is_callable( $src['only'] ) && ! call_user_func( $src['only'], $r ) ) {
			return array( $set, $codes );
		}
		foreach ( $src['cols'] as $c => $type ) {
			list( $new, $found ) = self::cut_value( $r[ $c ] ?? '', $type );
			if ( $found && $new !== (string) $r[ $c ] ) {
				$set[ $c ] = $new;
				$codes     = array_merge( $codes, $found );
			}
		}
		return array( $set, $codes );
	}

	/** One code into the vault: by itself, else the words around it. */
	private static function keep( array $code, array $scope ) {
		return (int) ZDZ_Sealed::seal( $code[2], $code[3], $scope ) > 0 || (int) ZDZ_Sealed::cut_ids( $code[3], $scope )['kept'] > 0;
	}

	/** Written only if the row still holds what was read. */
	private static function write_row( array $src, array $r, array $set ) {
		global $wpdb;
		$put  = array();
		$same = array();
		$args = array();
		foreach ( $set as $c => $new ) {
			$put[]  = "`{$c}` = %s";
			$args[] = $new;
		}
		$args[] = (int) $r[ $src['key'] ];
		foreach ( array_keys( $set ) as $c ) {
			$same[] = "`{$c}` = %s";
			$args[] = (string) $r[ $c ];
		}
		$sql = "UPDATE `{$src['table']}` SET " . implode( ', ', $put ) . " WHERE `{$src['key']}` = %d AND " . implode( ' AND ', $same );
		return 1 === (int) $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table and columns are the ones the app that owns them named; every value is a placeholder.
	}

	/* ------------------------------------------------------------------ a press */

	/**
	 * Work on one source from row $after on, until $until: { rows, codes, kept, lost, skipped, after, done }. With $seal
	 * false only counted. `skipped`: rows somebody changed meanwhile, read again by the next run.
	 */
	public static function work( array $src, $after, $until, $seal ) {
		global $wpdb;
		$out  = array( 'rows' => 0, 'codes' => 0, 'kept' => 0, 'lost' => 0, 'skipped' => 0, 'after' => (int) $after, 'done' => false );
		$cols = array_values( array_unique( array_merge( array( $src['key'] ), array_keys( $src['cols'] ), (array) $src['also'] ) ) );
		foreach ( $cols as $c ) {
			if ( 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/', (string) $c ) ) {
				return $out;
			}
		}
		$sql = 'SELECT `' . implode( '`, `', $cols ) . "` FROM `{$src['table']}` WHERE `{$src['key']}` > %d ORDER BY `{$src['key']}` ASC LIMIT %d";
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $out['after'], self::BATCH ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- as in write_row().
			if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				return $out; // not read is not finished
			}
			foreach ( $rows as $r ) {
				list( $set, $codes ) = self::read_row( $src, $r );
				if ( $set && $seal && ! self::write_row( $src, $r, $set ) ) {
					$out['skipped']++;
				} elseif ( $set ) {
					$out['rows']++;
					$scope = $seal && is_callable( $src['scope'] ) ? call_user_func( $src['scope'], $r ) : null;
					$seen  = array();
					foreach ( $codes as $code ) {
						$k = $code[2] . '|' . strtolower( (string) preg_replace( '/\s+/', ' ', $code[3] ) );
						if ( isset( $seen[ $k ] ) ) {
							continue; // the same code in two fields of one record
						}
						$seen[ $k ] = true;
						$out['codes']++;
						if ( is_array( $scope ) ) {
							$out[ self::keep( $code, $scope ) ? 'kept' : 'lost' ]++;
						}
					}
				}
				$out['after'] = (int) $r[ $src['key'] ];
				if ( microtime( true ) > $until ) {
					return $out;
				}
			}
		} while ( count( $rows ) === self::BATCH );
		$out['done'] = true;
		return $out;
	}

	/** One press: every source in turn, on from where the last press of the same kind stopped. Returns the state. */
	public static function press( $seal, $budget = self::BUDGET ) {
		$mode  = $seal ? 'seal' : 'count';
		$state = get_option( self::STATE, array() );
		if ( ! is_array( $state ) || $mode !== ( $state['mode'] ?? '' ) || ! empty( $state['finished'] ) ) {
			$state = array( 'mode' => $mode, 'src' => array() );
		}
		$until             = microtime( true ) + $budget;
		$state['finished'] = true;
		foreach ( self::sources() as $k => $src ) {
			$st = (array) ( $state['src'][ $k ] ?? array() ) + array( 'rows' => 0, 'codes' => 0, 'kept' => 0, 'lost' => 0, 'skipped' => 0, 'after' => 0, 'done' => false );
			if ( ! $st['done'] && microtime( true ) <= $until ) {
				$r = self::work( $src, $st['after'], $until, $seal );
				foreach ( array( 'rows', 'codes', 'kept', 'lost', 'skipped' ) as $n ) {
					$st[ $n ] += $r[ $n ];
				}
				$st['after'] = $r['after'];
				$st['done']  = $r['done'];
			}
			$state['src'][ $k ] = $st;
			$state['finished']  = $state['finished'] && $st['done'];
		}
		update_option( self::STATE, $state, false );
		return $state;
	}

	/* ------------------------------------------------------------------ the page */

	/** The part of Zorderz → Gate code key about codes already typed, and who opened a code lately. */
	public static function section() {
		$uid = (int) get_current_user_id();
		if ( ! ZDZ_Sealed::may_manage_key( $uid ) ) {
			return;
		}
		echo '<h2 id="zdz-sealed-scan">' . esc_html__( 'Codes already typed', 'zorderz' ) . '</h2>';
		if ( ! ZDZ_Sealed::can_keep() ) {
			echo '<p>' . esc_html__( 'Codes that stand in older words can be sealed once a code can be kept again (see above).', 'zorderz' ) . '</p>';
		} else {
			$state = null;
			if ( isset( $_POST['zdz_sealed_scan'] ) ) {
				check_admin_referer( 'zdz_sealed_scan' );
				$do = sanitize_key( wp_unslash( $_POST['zdz_sealed_scan'] ) );
				if ( in_array( $do, array( 'count', 'seal' ), true ) ) {
					if ( function_exists( 'set_time_limit' ) ) {
						@set_time_limit( 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- some hosts refuse it, and the work stops by itself after BUDGET.
					}
					$state = self::press( 'seal' === $do );
				} elseif ( 'restart' === $do ) {
					delete_option( self::STATE );
					echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Started over: the next press reads everything from the beginning.', 'zorderz' ) . '</p></div>';
				}
			}
			self::form( $state );
		}
		self::openings();
	}

	private static function form( $state ) {
		$src = self::sources();
		echo '<p style="max-width:860px">' . esc_html__( 'A code somebody typed before codes were sealed still stands in the words of its job, note, or estimate. Count shows how many there are and changes nothing. Seal them moves each into its record and leaves "[gate code sealed]" in the words: from then on it opens with Show code, for whoever may open it. No code is shown on this page.', 'zorderz' ) . '</p>'
			. '<p style="max-width:860px">' . esc_html__( 'Your billing system and your CRM keep their own copies, and so do documents and emails that were sent. Those are not changed from here.', 'zorderz' ) . '</p>';
		if ( ! is_array( $state ) ) {
			echo '<ul style="list-style:disc;margin-left:20px">';
			foreach ( $src as $s ) {
				echo '<li>' . esc_html( $s['app'] . ': ' . $s['what'] ) . '</li>';
			}
			echo '</ul>';
		} else {
			$seal = 'seal' === $state['mode'];
			echo '<table class="widefat striped" style="max-width:980px"><thead><tr><th>' . esc_html__( 'App', 'zorderz' ) . '</th><th>' . esc_html__( 'Where', 'zorderz' ) . '</th><th>' . esc_html__( 'Records with a code', 'zorderz' ) . '</th><th>' . esc_html__( 'Codes', 'zorderz' ) . '</th>'
				. ( $seal ? '<th>' . esc_html__( 'Kept', 'zorderz' ) . '</th><th>' . esc_html__( 'Could not be kept', 'zorderz' ) . '</th><th>' . esc_html__( 'Changed meanwhile', 'zorderz' ) . '</th>' : '' ) . '</tr></thead><tbody>';
			foreach ( $src as $k => $s ) {
				$st = $state['src'][ $k ] ?? array();
				echo '<tr><td>' . esc_html( $s['app'] ) . '</td><td>' . esc_html( $s['what'] ) . ( empty( $st['done'] ) ? ' <em>' . esc_html__( '(not finished)', 'zorderz' ) . '</em>' : '' ) . '</td>';
				foreach ( $seal ? array( 'rows', 'codes', 'kept', 'lost', 'skipped' ) : array( 'rows', 'codes' ) as $n ) {
					echo '<td>' . (int) ( $st[ $n ] ?? 0 ) . '</td>';
				}
				echo '</tr>';
			}
			echo '</tbody></table>';
			if ( empty( $state['finished'] ) ) {
				echo '<p><strong>' . esc_html__( 'Not finished in one go. Press the same button again to go on from where it stopped.', 'zorderz' ) . '</strong></p>';
			} elseif ( ! $seal ) {
				echo '<p>' . esc_html__( 'Counted. Nothing was changed.', 'zorderz' ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'Done. A code that could not be kept is out of the words all the same. A record somebody changed meanwhile was left as it is: seal again to read it. Where the page says "cut only", the code is kept with the record it belongs to, not here.', 'zorderz' ) . '</p>';
			}
		}
		$ask = esc_js( __( 'Seal every code that is found, and change the words? Count first if you have not.', 'zorderz' ) );
		echo '<form method="post" action="' . esc_url( ZDZ_Sealed_Admin::page_url() ) . '#zdz-sealed-scan">';
		wp_nonce_field( 'zdz_sealed_scan' );
		echo '<button class="button" name="zdz_sealed_scan" value="count">' . esc_html__( 'Count', 'zorderz' ) . '</button> '
			. '<button class="button button-primary" name="zdz_sealed_scan" value="seal" onclick="return confirm(\'' . $ask . '\')">' . esc_html__( 'Seal them', 'zorderz' ) . '</button> ' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_js() above.
			. '<button class="button button-link" name="zdz_sealed_scan" value="restart">' . esc_html__( 'Start over', 'zorderz' ) . '</button></form>';
	}

	/** Who opened a code lately, or was refused. Never a code. */
	private static function openings() {
		$log = ZDZ_Sealed::log( 0, 50 );
		echo '<h2>' . esc_html__( 'Opened lately', 'zorderz' ) . '</h2>';
		if ( ! $log ) {
			echo '<p>' . esc_html__( 'No code has been opened or refused yet.', 'zorderz' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped" style="max-width:860px"><thead><tr><th>' . esc_html__( 'When', 'zorderz' ) . '</th><th>' . esc_html__( 'Who', 'zorderz' ) . '</th><th>' . esc_html__( 'Code no.', 'zorderz' ) . '</th><th>' . esc_html__( 'On what basis', 'zorderz' ) . '</th></tr></thead><tbody>';
		foreach ( $log as $l ) {
			$u = get_userdata( (int) $l['who'] );
			echo '<tr><td>' . esc_html( get_date_from_gmt( (string) $l['at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) . '</td><td>' . esc_html( $u ? $u->display_name : '#' . (int) $l['who'] ) . '</td><td>' . (int) $l['sealed_id'] . '</td><td>' . esc_html( (string) $l['basis'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
