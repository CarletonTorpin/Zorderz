<?php
/**
 * ZJOB_Order_Checks — "Check before you confirm": what whoever checks an order would otherwise have to ask the seller.
 *
 * Every open order carries its list, worked out each time it is shown, for both sides alike. Each item can be ticked, or
 * answered in words, and taken back. Nothing here changes a field, and nothing here holds an order up: a tick is kept
 * beside the order, never in what the two sides confirm, so it makes no confirmation stale.
 *
 * WHERE THE ITEMS COME FROM
 *   the form itself     a required field left blank; a line without its size; a line no stock size covers; a line of the
 *                       estimate that does not say whose it is, or names two makers (ZJOB_Order_Fill::place()); a line
 *                       that is on another order of the Project already
 *   the business        its own checks, as data (option zjob_order_checks; Settings, Zorderz Jobs; an Identity Pack's
 *                       rules.yml jobs.order_checks). Core has none. One check:
 *
 *     id        a short key (letters, digits, dashes)
 *     forms     the order forms it is for, by key; none: every form
 *     for       what the order is for: new, addon, warranty, stock; none: every order
 *     on        where to look: line (its fields), part (the same of the parts), order (the notes and the parts' words),
 *               sold (the words of the estimate's lines on this order), estimate (the words of any of its lines), names
 *               (only their names). Several: found in one of them is enough
 *     field     for line and part: the field, or a list of fields, looked at
 *     is        for line and part: blank, filled, one_of, not_one_of (with value), over, under (with value), says (with words)
 *     value     a value or a list; for over and under a number
 *     words     the words looked for; `with`: words that have to be there as well
 *     unless    the id of a check that says the same better: when that one is on the list, this one is not
 *     say       the sentence people read; say_many: the one for several lines, with {n} for how many
 *
 * A check is known by a key made of what it found, in no language: when it finds something else (two lines without a size
 * where there was one) it is a new check, so a tick never hides news.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zjob-order-fill.php';

class ZJOB_Order_Checks {

	const OPTION = 'zjob_order_checks';

	const MOST = 40;

	const ON = array( 'line', 'part', 'order', 'sold', 'estimate', 'names' );

	const IS = array( 'blank', 'filled', 'one_of', 'not_one_of', 'over', 'under', 'says' );

	/* =====================================================================================================================
	 * THE BUSINESS'S CHECKS
	 * ===================================================================================================================== */

	/** The business's checks, as they may be used. */
	public static function all(): array {
		$raw = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		$raw = function_exists( 'apply_filters' ) ? apply_filters( 'zjob_order_checks', is_array( $raw ) ? $raw : array() ) : $raw;
		return self::clean( $raw );
	}

	/** A list of checks as it is kept; one that cannot be used is left out and named in $bad (its id or its place => why). PURE. */
	public static function clean( $raw, array &$bad = array() ): array {
		$out = array();
		foreach ( is_array( $raw ) ? array_values( $raw ) : array() as $i => $c ) {
			$id = is_array( $c ) && is_scalar( $c['id'] ?? null ) ? strtolower( (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $c['id'] ) ) : '';
			$id = '' !== $id ? substr( $id, 0, 40 ) : 'c' . ( $i + 1 );
			if ( count( $out ) >= self::MOST ) {
				$bad[ $id ] = sprintf( /* translators: %d: how many */ __( 'at most %d checks', 'zorderz' ), self::MOST );
				continue;
			}
			$row = is_array( $c ) ? self::clean_one( $c ) : null;
			if ( null === $row || isset( $out[ $id ] ) ) {
				$bad[ $id ] = __( 'a check needs an id of its own, where to look (on), what to look for (is and value, or words) and the sentence to say', 'zorderz' );
				continue;
			}
			$out[ $id ] = array( 'id' => $id ) + $row;
		}
		return array_values( $out );
	}

	private static function clean_one( array $c ): ?array {
		$list = static function ( $v ): array {
			return array_values( array_filter( array_map( 'strval', array_filter( (array) $v, 'is_scalar' ) ), 'strlen' ) );
		};
		$slug = static function ( string $v ): string {
			return strtolower( (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', $v ) );
		};
		$say  = ZJOB_Project_Orders::clean_text( is_scalar( $c['say'] ?? null ) ? $c['say'] : '', 300 );
		$on   = array_values( array_intersect( self::ON, $list( $c['on'] ?? 'line' ) ) );
		if ( '' === $say || ! $on ) {
			return null;
		}
		$row = array(
			'forms'    => array_values( array_filter( array_map( $slug, $list( $c['forms'] ?? array() ) ), 'strlen' ) ),
			'for'      => array_values( array_intersect( array_merge( ZJOB_Project_Orders::KINDS, array( 'stock' ) ), $list( $c['for'] ?? array() ) ) ),
			'on'       => $on,
			'say'      => $say,
			'say_many' => ZJOB_Project_Orders::clean_text( is_scalar( $c['say_many'] ?? null ) ? $c['say_many'] : '', 300 ),
		);
		$words = ZJOB_Order_Fill::words( $c['words'] ?? array() );
		$with  = ZJOB_Order_Fill::words( $c['with'] ?? array() );
		if ( array_intersect( $on, array( 'line', 'part' ) ) ) {
			if ( 1 !== count( $on ) ) {
				return null; // a field is looked at in one place
			}
			$is    = in_array( $c['is'] ?? '', self::IS, true ) ? (string) $c['is'] : ( $words ? 'says' : '' );
			$field = array_values( array_filter( array_map( static function ( $f ) use ( $slug ) {
				return str_replace( '-', '', $slug( $f ) );
			}, $list( $c['field'] ?? array() ) ), 'strlen' ) );
			$value = $list( $c['value'] ?? array() );
			if ( '' === $is || ! $field || ( in_array( $is, array( 'one_of', 'not_one_of' ), true ) && ! $value )
				|| ( in_array( $is, array( 'over', 'under' ), true ) && ( 1 !== count( $value ) || null === self::number( $value[0] ) ) ) || ( 'says' === $is && ! $words ) ) {
				return null;
			}
			$row += array( 'field' => $field, 'is' => $is, 'value' => $value );
		} elseif ( ! $words ) {
			return null;
		}
		if ( $words ) {
			$row['words'] = $words;
		}
		if ( $with ) {
			$row['with'] = $with;
		}
		if ( is_scalar( $c['unless'] ?? null ) && '' !== $slug( (string) $c['unless'] ) ) {
			$row['unless'] = $slug( (string) $c['unless'] );
		}
		return $row;
	}

	/** "80 1/2" and "80.5" as a number; null for anything else. PURE. */
	public static function number( string $v ): ?float {
		$v = trim( str_replace( array( '"', "'", ',' ), array( '', '', '.' ), $v ) );
		if ( preg_match( '/\A(\d+(?:\.\d+)?)(?:[\s-]+(\d+)\/(\d+))?\z/', $v, $m ) ) {
			return (float) $m[1] + ( isset( $m[3] ) && (int) $m[3] > 0 ? (int) $m[2] / (int) $m[3] : 0.0 );
		}
		return preg_match( '/\A(\d+)\/(\d+)\z/', $v, $m ) && (int) $m[2] > 0 ? (int) $m[1] / (int) $m[2] : null;
	}

	/* =====================================================================================================================
	 * WHAT AN ORDER HAS TO BE CHECKED FOR
	 * ===================================================================================================================== */

	/**
	 * The items of one open order, in the order to read them. PURE over what it is given.
	 *
	 * @param array   $order  { form, status, body, project_id, id }
	 * @param array[] $lines  the estimate's lines (ZJOB_Order_Fill::lines_for()); none for shop stock
	 * @param array[] $forms  every form, by key
	 * @param array[] $others the Project's other orders
	 * @param array[]|null $own the business's checks; null reads them
	 * @return array<int,array{code:string,name:string,why:string,key:string}>
	 */
	public static function of( array $order, array $lines, array $forms, array $others = array(), ?array $own = null ): array {
		$key  = (string) ( $order['form'] ?? '' );
		$form = $forms[ $key ] ?? null;
		if ( ! $form || ZJOB_Project_Orders::ST_OPEN !== (string) ( $order['status'] ?? '' ) ) {
			return array();
		}
		$body  = (array) ( $order['body'] ?? array() );
		$units = array_values( array_filter( (array) ( $body['units'] ?? array() ), 'is_array' ) );
		$parts = array_values( array_filter( (array) ( $body['parts'] ?? array() ), 'is_array' ) );
		$out   = array();
		$add   = static function ( string $code, string $why, string $name = '' ) use ( &$out ) {
			$k = substr( md5( $code . '|' . $name ), 0, 12 );
			if ( ! isset( $out[ $k ] ) ) {
				$out[ $k ] = array( 'code' => $code, 'name' => $name, 'why' => $why, 'key' => $k );
			}
		};
		// The estimate may have changed since: a line is read only while it is still there.
		$sold = array();
		foreach ( $units as $u ) {
			$i = ZJOB_Order_Fill::line_of( $u, $lines );
			if ( $i >= 0 ) {
				$sold[ $i ] = $lines[ $i ];
			}
		}
		self::of_the_form( $form, $units, $lines, $add );
		foreach ( $sold as $line ) {
			$p = ZJOB_Order_Fill::place( $key, $line, $forms );
			if ( $p['on'] && '' !== $p['check'] ) {
				$add( $p['code'], $p['check'], ZJOB_Project_Orders::clean_text( $line['desc'], 80 ) );
			}
		}
		foreach ( $others as $o ) {
			if ( (int) ( $o['id'] ?? 0 ) === (int) ( $order['id'] ?? 0 ) ) {
				continue;
			}
			$ordered = ZJOB_Project_Orders::ST_ORDERED === (string) ( $o['status'] ?? '' );
			$short   = isset( $forms[ (string) $o['form'] ] ) ? ZJOB_Order_Fill::short( $forms[ (string) $o['form'] ] ) : (string) $o['form'];
			foreach ( array_intersect( array_keys( $sold ), ZJOB_Order_Fill::lines_on( $o, $lines ) ) as $i ) {
				$add( 'twice:' . (int) $o['id'] . ( $ordered ? ':ordered' : '' ), $ordered
					/* translators: %s: an order form's name */
					? sprintf( __( 'Ordered already, on the order "%s". Do not order it twice.', 'zorderz' ), $short )
					/* translators: %s: an order form's name */
					: sprintf( __( 'Also on the open order "%s". Do not order it twice.', 'zorderz' ), $short ), ZJOB_Project_Orders::clean_text( $sold[ $i ]['desc'], 80 ) );
			}
		}
		$kind = ZJOB_Project_Orders::STOCK_PROJECT === (string) ( $order['project_id'] ?? '' ) ? 'stock' : (string) ( $body['kind'] ?? 'new' );
		$hit  = array();
		foreach ( null === $own ? self::all() : $own as $c ) {
			if ( ( $c['forms'] && ! in_array( $key, $c['forms'], true ) ) || ( $c['for'] && ! in_array( $kind, $c['for'], true ) ) || isset( $hit[ $c['unless'] ?? '' ] ) ) {
				continue;
			}
			if ( self::run( $c, $form, $units, $parts, (string) ( $body['notes'] ?? '' ), $sold, $lines, $add ) ) {
				$hit[ $c['id'] ] = true;
			}
		}
		return array_values( $out );
	}

	/** What the form itself asks for. */
	private static function of_the_form( array $form, array $units, array $lines, callable $add ): void {
		$count = static function ( callable $is ) use ( $units ): int {
			return count( array_filter( $units, $is ) );
		};
		$blank = static function ( array $u, string $k ): bool {
			return '' === trim( (string) ( $u[ $k ] ?? '' ) );
		};
		$size  = array();
		$stock = array();
		foreach ( (array) $form['unit_fields'] as $fd ) {
			$from = ZJOB_Order_Fill::from( $fd );
			if ( 'stock_size' === $from ) {
				$stock[] = $fd['k'];
			} elseif ( in_array( $from, array( 'width', 'height' ), true ) || ( 'size' === $from && ! empty( $fd['required'] ) ) ) {
				$size[] = $fd['k'];
			}
		}
		// A size that was measured, though nothing in stock covers it, is not "no size".
		$too_big = static function ( array $u ) use ( $form, $lines, $stock, $blank ): bool {
			$i = ZJOB_Order_Fill::line_of( $u, $lines );
			$s = $i >= 0 ? ZJOB_Order_Fill::size_of( $form, $lines[ $i ] ) : array( 'w' => null, 'h' => null );
			foreach ( $stock as $k ) {
				if ( $blank( $u, $k ) && null !== $s['w'] && null !== $s['h'] && '' === ZJOB_Order_Fill::stock_size( (array) ( $form['sizes'] ?? array() ), $s['w'], $s['h'] ) ) {
					return true;
				}
			}
			return false;
		};
		$n = $count( static function ( $u ) use ( $size, $stock, $blank, $too_big ) {
			foreach ( $size as $k ) {
				if ( $blank( $u, $k ) ) {
					return true;
				}
			}
			foreach ( $stock as $k ) {
				if ( $blank( $u, $k ) && ! $too_big( $u ) ) {
					return true;
				}
			}
			return false;
		} );
		if ( $n ) {
			/* translators: %d: how many lines */
			$add( 'size:' . $n, sprintf( _n( '%d line has no size yet. Ask the seller for the measured size.', '%d lines have no size yet. Ask the seller for the measured sizes.', $n, 'zorderz' ), $n ) );
		}
		$n = $stock ? $count( $too_big ) : 0;
		if ( $n ) {
			/* translators: %d: how many lines */
			$add( 'stock:' . $n, sprintf( _n( '%d line is larger than every stock size. Check the size, or order it on another form.', '%d lines are larger than every stock size. Check the sizes, or order them on another form.', $n, 'zorderz' ), $n ) );
		}
		foreach ( (array) $form['unit_fields'] as $fd ) {
			if ( empty( $fd['required'] ) || in_array( $fd['k'], $size, true ) || in_array( $fd['k'], $stock, true ) ) {
				continue;
			}
			$n = $count( static function ( $u ) use ( $blank, $fd ) {
				return $blank( $u, $fd['k'] );
			} );
			if ( $n ) {
				/* translators: 1: how many lines, 2: a field's name such as "Color" */
				$add( 'blank:' . $fd['k'] . ':' . $n, sprintf( _n( '%1$d line has nothing under "%2$s".', '%1$d lines have nothing under "%2$s".', $n, 'zorderz' ), $n, $fd['label'] ) );
			}
		}
	}

	/** One of the business's checks. Did it find anything? */
	private static function run( array $c, array $form, array $units, array $parts, string $notes, array $sold, array $lines, callable $add ): bool {
		$text = static function ( array $l, bool $name_only = false ): string {
			return $l['desc'] . ( $name_only ? '' : ' ' . $l['sub'] . ' ' . $l['size'] );
		};
		$says = static function ( string $t ) use ( $c ): bool {
			return ZJOB_Order_Fill::says( $t, $c['words'] ) && ( empty( $c['with'] ) || ZJOB_Order_Fill::says( $t, $c['with'] ) );
		};
		if ( isset( $c['is'] ) ) {
			$n = count( array_filter( 'part' === $c['on'][0] ? $parts : $units, static function ( $r ) use ( $c, $form, $says ) {
				return self::row_is( $c, $r, $says );
			} ) );
			if ( $n ) {
				$add( $c['id'] . ':' . $n, strtr( 1 === $n || '' === $c['say_many'] ? $c['say'] . ( $n > 1 && false === strpos( $c['say'], '{n}' ) ? ' (' . $n . ')' : '' ) : $c['say_many'], array( '{n}' => (string) $n ) ) );
			}
			return $n > 0;
		}
		if ( ! $units ) {
			return false; // words are looked for once there is something on the order
		}
		$found = false;
		foreach ( $c['on'] as $on ) {
			if ( 'order' === $on ) {
				$t = $notes;
				foreach ( $parts as $p ) {
					unset( $p['src'], $p['k'], $p['sig'], $p['line'] );
					$t .= ' ' . implode( ' ', array_filter( $p, 'is_scalar' ) );
				}
				$found = $says( $t );
			} elseif ( 'sold' === $on && 1 === count( $c['on'] ) ) {
				foreach ( $sold as $l ) { // each by its name
					if ( $says( $text( $l ) ) ) {
						$found = true;
						$add( $c['id'], $c['say'], ZJOB_Project_Orders::clean_text( $l['desc'], 80 ) );
					}
				}
				return $found;
			} else {
				foreach ( 'sold' === $on ? $sold : $lines as $l ) {
					$found = $found || ( empty( $l['skip'] ) && $says( $text( $l, 'names' === $on ) ) );
				}
			}
			if ( $found ) {
				$add( $c['id'], $c['say'] );
				return true;
			}
		}
		return false;
	}

	/** Does a row have what the check looks for in one of its fields? */
	private static function row_is( array $c, array $r, callable $says ): bool {
		foreach ( $c['field'] as $k ) {
			$v   = trim( is_scalar( $r[ $k ] ?? '' ) ? (string) ( $r[ $k ] ?? '' ) : '' );
			$num = '' === $v ? null : self::number( $v );
			switch ( $c['is'] ) {
				case 'blank':
					$yes = '' === $v;
					break;
				case 'filled':
					$yes = '' !== $v;
					break;
				case 'one_of':
					$yes = in_array( $v, $c['value'], true );
					break;
				case 'not_one_of':
					$yes = '' !== $v && ! in_array( $v, $c['value'], true );
					break;
				case 'over':
					$yes = null !== $num && $num > self::number( $c['value'][0] );
					break;
				case 'under':
					$yes = null !== $num && $num < self::number( $c['value'][0] );
					break;
				default:
					$yes = '' !== $v && $says( $v );
			}
			if ( $yes ) {
				return true;
			}
		}
		return false;
	}

	/* =====================================================================================================================
	 * TICKS AND ANSWERS
	 * ===================================================================================================================== */

	/** The items with what was done about each: `done` { state, note, by, at } once somebody ticked or answered it. */
	public static function with_ticks( array $items, array $order, callable $who ): array {
		$done = is_array( $order['checks_done'] ?? null ) ? $order['checks_done'] : array();
		foreach ( $items as $i => $c ) {
			unset( $items[ $i ]['code'] );
			$d = $done[ $c['key'] ] ?? null;
			if ( is_array( $d ) && in_array( $d['state'] ?? '', array( 'done', 'answered' ), true ) ) {
				$items[ $i ]['done'] = array( 'state' => (string) $d['state'], 'note' => (string) ( $d['note'] ?? '' ), 'by' => (string) $who( (int) ( $d['by'] ?? 0 ) ), 'at' => (string) ( $d['at'] ?? '' ) );
			}
		}
		return $items;
	}

	/**
	 * Tick, answer or take back one item of an open order. Every step stays in the item's history: who, when, what, and an
	 * answer's words. Two people at two items at once: the second is written onto the first, never over it.
	 *
	 * @param array[] $items what the order shows now (of())
	 * @return string '' when it is done, else why not
	 */
	public static function tick( array $order, array $items, string $key, string $do, string $note, int $uid ): string {
		global $wpdb;
		$item = array_values( array_filter( $items, static function ( $c ) use ( $key ) {
			return $c['key'] === $key;
		} ) )[0] ?? null;
		if ( ! in_array( $do, array( 'done', 'answer', 'undo' ), true ) || ! $item ) {
			return __( 'That check has changed since the page was opened. Look at the list again.', 'zorderz' );
		}
		$note = 'answer' === $do ? ZJOB_Project_Orders::clean_text( $note, 300 ) : '';
		if ( '' !== $note && class_exists( 'Zjob_Project_Resolver' ) && method_exists( 'Zjob_Project_Resolver', 'without_amounts' ) ) {
			$note = ZJOB_Project_Orders::clean_text( Zjob_Project_Resolver::without_amounts( $note ), 300 ); // read by people who see no money
		}
		if ( '' !== $note && class_exists( 'ZJOB_Sealed' ) ) {
			$note = (string) ZJOB_Sealed::cut( $note );
		}
		if ( 'answer' === $do && mb_strlen( $note ) < 2 ) {
			return __( 'Write the answer first.', 'zorderz' );
		}
		$table = ZJOB_Project_Orders::table();
		$at    = current_time( 'mysql', true );
		$step  = array( 'state' => 'undo' === $do ? 'undone' : ( 'answer' === $do ? 'answered' : 'done' ), 'by' => $uid, 'at' => $at ) + ( '' !== $note ? array( 'note' => $note ) : array() );
		for ( $try = 0; $try < 3; $try++ ) {
			$cur = $wpdb->get_row( $wpdb->prepare( 'SELECT status, checks_done FROM ' . $table . ' WHERE id = %d', (int) $order['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; the id is a placeholder.
			if ( ! is_array( $cur ) || ZJOB_Project_Orders::ST_OPEN !== (string) $cur['status'] ) {
				return __( 'This order is not open.', 'zorderz' );
			}
			$was  = $cur['checks_done'];
			$done = json_decode( (string) $was, true );
			$done = is_array( $done ) ? $done : array();
			$hist = is_array( $done[ $key ]['history'] ?? null ) ? $done[ $key ]['history'] : array();
			$hist[] = $step;
			$done[ $key ] = array(
				'state'   => $step['state'],
				'note'    => $note,
				'by'      => $uid,
				'at'      => $at,
				'why'     => ZJOB_Project_Orders::clean_text( ( '' !== $item['name'] ? $item['name'] . ': ' : '' ) . $item['why'], 300 ), // what was checked, kept with it
				'history' => array_slice( $hist, -20 ),
			);
			$new = wp_json_encode( $done );
			$n   = null === $was
				? $wpdb->query( $wpdb->prepare( 'UPDATE ' . $table . ' SET checks_done = %s WHERE id = %d AND status = %s AND checks_done IS NULL', $new, (int) $order['id'], ZJOB_Project_Orders::ST_OPEN ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; values are placeholders.
				: $wpdb->query( $wpdb->prepare( 'UPDATE ' . $table . ' SET checks_done = %s WHERE id = %d AND status = %s AND checks_done = %s', $new, (int) $order['id'], ZJOB_Project_Orders::ST_OPEN, (string) $was ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; values are placeholders.
			if ( false === $n ) {
				return __( 'That could not be saved. Try again.', 'zorderz' );
			}
			if ( (int) $n > 0 ) {
				return '';
			}
		}
		return __( 'Somebody else is ticking these checks right now. Try again.', 'zorderz' );
	}
}
