<?php
/**
 * ZDZ_Price_Book_Versions: every state the price book has been in, what changed from one to the next, and "Bring this one
 * back".
 *
 * A copy is kept whenever the book is no longer the one last kept, whoever changed it and wherever: an Identity Pack
 * applied or taken back, or an item changed in the Item Engine. It is looked at once, at the end of a request in which the
 * catalog changed; a request that leaves the book as it was keeps nothing. The first copy is the book as it was when this began.
 *
 *   keep( $how, $note )   keeps the live book if it differs from the last copy; the new copy's number, or 0
 *   rows()                the copies, newest first, without what is in them
 *   changes( $from, $to ) what differs between two of them, by item: prices, items that came or went, costs, rules
 *   bring_back( $id )     puts one back, whole, and keeps it as the newest copy, so that can be taken back as well
 *
 * One administrator does it, on Zorderz → Price Book. Costs lie in the copies as they lie in the site's settings, and are
 * shown to nobody who may not see them (ZDZ_Price_Book::may_see_costs()). An estimate that was made keeps its prices.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Price_Book_Versions {

	const TABLE      = 'zdz_price_book_versions';
	const SCHEMA_OPT = 'zdz_price_book_versions_schema';
	const SCHEMA     = 1;

	/** The catalog's version number when the book was last looked at. */
	const SEEN_OPT = 'zdz_price_book_seen';

	/** Copies kept; the oldest go first. */
	const KEEP = 100;

	/** @var bool Something outside the catalog that belongs to the book changed in this request. */
	private static $touched = false;
	/** @var string[] How this request changed the book, when it said so: [ how, note ]. */
	private static $mark = array( '', '' );

	public static function boot(): void {
		add_action( 'shutdown', array( __CLASS__, 'look' ), 5 );
		foreach ( self::options() as $opt ) {
			add_action( 'update_option_' . $opt, array( __CLASS__, 'touched' ) );
			add_action( 'add_option_' . $opt, array( __CLASS__, 'touched' ) );
			add_action( 'delete_option_' . $opt, array( __CLASS__, 'touched' ) );
		}
		add_action( 'admin_post_zdz_pb_bring_back', array( __CLASS__, 'handle_bring_back' ) );
		add_action( 'zdz_price_book_page', array( __CLASS__, 'render' ) );
	}

	/** Settings that belong to the book beside its families and costs: the jobs sold at one price. */
	private static function options(): array {
		return class_exists( 'ZDZ_Price_Book_Packages' ) ? array( ZDZ_Price_Book_Packages::OPTION ) : array( 'zdz_price_book_packages' );
	}

	public static function touched(): void {
		self::$touched = true;
	}

	/** Somebody who changes the book in one go says so; the copy at the end of the request carries it. */
	public static function mark( string $how, string $note = '' ): void {
		self::$mark = array( $how, $note );
	}

	/* ------------------------------------------------------------------ keeping */

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/** Makes the table on first use; stamped only after a clean run. */
	public static function ensure_table(): bool {
		if ( (int) get_option( self::SCHEMA_OPT, 0 ) >= self::SCHEMA ) {
			return true;
		}
		global $wpdb;
		$t = self::table();
		$wpdb->query(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is $wpdb->prefix plus the class constant TABLE
			"CREATE TABLE IF NOT EXISTS `{$t}` (
				`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				`made_at` datetime NOT NULL,
				`made_by` bigint(20) unsigned NOT NULL DEFAULT 0,
				`how` varchar(20) NOT NULL DEFAULT '',
				`note` varchar(190) NOT NULL DEFAULT '',
				`label` varchar(64) NOT NULL DEFAULT '',
				`item_count` int(10) unsigned NOT NULL DEFAULT 0,
				`changed` varchar(190) NOT NULL DEFAULT '',
				`sha` char(64) NOT NULL DEFAULT '',
				`body` longtext NOT NULL,
				PRIMARY KEY (`id`)
			) " . $wpdb->get_charset_collate()
		);
		if ( '' !== (string) $wpdb->last_error ) {
			error_log( 'ZDZ_Price_Book_Versions: the table could not be made (' . $wpdb->last_error . ').' );
			return false;
		}
		update_option( self::SCHEMA_OPT, self::SCHEMA, true );
		return true;
	}

	/** The live book, as a copy holds it. Times are left out: the same prices are the same book. */
	private static function live(): array {
		$snap = ZDZ_Price_Book::snapshot();
		ksort( $snap['families'] );
		foreach ( $snap['families'] as $k => $f ) {
			foreach ( array( 'item', 'scheme' ) as $part ) {
				if ( is_array( $f[ $part ] ?? null ) ) {
					unset( $snap['families'][ $k ][ $part ]['created_at'], $snap['families'][ $k ][ $part ]['updated_at'] );
				}
			}
		}
		$snap['options'] = array();
		foreach ( self::options() as $opt ) {
			$snap['options'][ $opt ] = get_option( $opt, null );
		}
		return $snap;
	}

	/** Tells one state of the book from another. The version's own label and date are no part of it. PURE. */
	public static function sha( array $book ): string {
		unset( $book['version'] );
		$book['costs'] = is_array( $book['costs'] ?? null ) ? array( 'items' => (array) ( $book['costs']['items'] ?? array() ) ) : array( 'items' => array() );
		$book['options'] = array_filter( (array) ( $book['options'] ?? array() ) );
		$sort = static function ( $v ) use ( &$sort ) {
			if ( ! is_array( $v ) ) {
				return is_numeric( $v ) && ! is_string( $v ) ? (string) ( 0 + round( (float) $v, 6 ) ) : $v;
			}
			$v = array_map( $sort, $v );
			if ( array_keys( $v ) !== range( 0, count( $v ) - 1 ) ) {
				ksort( $v );
			}
			return $v;
		};
		return hash( 'sha256', (string) wp_json_encode( $sort( json_decode( (string) wp_json_encode( $book ), true ) ) ) );
	}

	/** At the end of a request: has the catalog changed since the book was last looked at? */
	public static function look(): void {
		if ( ! class_exists( 'ZDZ_Item_Engine' ) || ( function_exists( 'wp_installing' ) && wp_installing() ) ) {
			return;
		}
		$now = (int) ZDZ_Item_Engine::version();
		if ( ! self::$touched && (string) $now === (string) get_option( self::SEEN_OPT, '' ) ) {
			return;
		}
		self::$touched = false;
		$lock          = null;
		try {
			$lock = self::lock( 0 );
			if ( '' === $lock ) {
				return;   // another request keeps it, or is bringing one back
			}
			self::keep( ...self::$mark );
		} catch ( \Throwable $e ) {
			error_log( 'ZDZ_Price_Book_Versions: the price book could not be kept (' . get_class( $e ) . ').' );
		} finally {
			self::unlock( (string) $lock );
		}
	}

	/** The one lock of the copies: its name, or '' when somebody else holds it. A database without locks answers null: go on. */
	private static function lock( int $wait ): string {
		global $wpdb;
		$name = 'zdz_price_book_' . substr( md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . $wpdb->prefix ), 0, 16 );
		$got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $wait ) );
		return null === $got || 1 === (int) $got ? $name : '';
	}

	private static function unlock( string $name ): void {
		global $wpdb;
		if ( '' !== $name ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/** Keeps the live book if it is not the one last kept: the new copy's number, or 0. Before a change in one go, call it first. */
	public static function keep( string $how = '', string $note = '' ): int {
		if ( ! self::ensure_table() ) {
			return 0;
		}
		global $wpdb;
		$seen = (int) ZDZ_Item_Engine::version();
		$book = self::live();
		$sha  = self::sha( $book );
		$t    = self::table();
		$last = $wpdb->get_row( "SELECT id, sha, body FROM `{$t}` ORDER BY id DESC LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is self::table(): $wpdb->prefix plus the class constant TABLE
		if ( is_array( $last ) ? hash_equals( (string) $last['sha'], $sha ) : ( ! $book['families'] && ! array_filter( $book['options'] ) ) ) {
			update_option( self::SEEN_OPT, $seen, true );
			return 0;   // the same book, or none has ever been there
		}
		$before = is_array( $last ) ? json_decode( (string) $last['body'], true ) : null;
		$d      = is_array( $before ) ? self::changes( $before, $book )['counts'] : array();
		$body   = wp_json_encode( $book, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $body ) ) {
			return 0;
		}
		$ok = $wpdb->insert( $t, array(
			'made_at'    => current_time( 'mysql' ),
			'made_by'    => (int) get_current_user_id(),
			'how'        => '' !== $how ? $how : ( is_array( $last ) ? 'items' : 'first' ),
			'note'       => mb_substr( $note, 0, 190 ),
			'label'      => mb_substr( (string) ( $book['version']['label'] ?? '' ), 0, 64 ),
			'item_count' => count( self::items( $book ) ),
			'changed'    => mb_substr( (string) wp_json_encode( $d ), 0, 190 ),
			'sha'        => $sha,
			'body'       => $body,
		) );
		if ( ! $ok ) {
			error_log( 'ZDZ_Price_Book_Versions: a copy was refused (' . $wpdb->last_error . ').' );
			return 0;   // not seen: the next request tries again
		}
		$id = (int) $wpdb->insert_id;
		update_option( self::SEEN_OPT, $seen, true );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$t}` WHERE id <= %d", $id - self::KEEP ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$t} is self::table(): $wpdb->prefix plus the class constant TABLE
		return $id;
	}

	/* ------------------------------------------------------------------ reading */

	/** The copies, newest first, without what is in them. */
	public static function rows( int $limit = 100 ): array {
		if ( ! self::ensure_table() ) {
			return array();
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, made_at, made_by, how, note, label, item_count, changed FROM `' . self::table() . '` ORDER BY id DESC LIMIT %d', max( 1, min( 500, $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- self::table() is $wpdb->prefix plus the class constant TABLE
		return is_array( $rows ) ? $rows : array();
	}

	/** One copy, checked against its own mark: { row, book }, or null when it is not there or not whole. */
	public static function one( int $id ): ?array {
		if ( $id <= 0 || ! self::ensure_table() ) {
			return null;
		}
		global $wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM `' . self::table() . '` WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- self::table() is $wpdb->prefix plus the class constant TABLE
		$book = is_array( $row ) ? json_decode( (string) $row['body'], true ) : null;
		return is_array( $book ) && is_array( $book['families'] ?? null ) && hash_equals( (string) $row['sha'], self::sha( $book ) ) ? array( 'row' => $row, 'book' => $book ) : null;
	}

	/** A copy's items with their costs: sku => item. PURE. */
	private static function items( array $book ): array {
		$out = array();
		foreach ( (array) ( $book['families'] ?? array() ) as $f ) {
			foreach ( (array) ( $f['scheme']['params']['variants'] ?? array() ) as $v ) {
				if ( is_array( $v ) && isset( $v['sku'] ) ) {
					$v['cost']                   = $book['costs']['items'][ $v['sku'] ]['cost'] ?? null;
					$out[ (string) $v['sku'] ] = $v;
				}
			}
		}
		return $out;
	}

	/**
	 * What differs from one copy to another: ZDZ_Price_Book::diff() on their items, and `families`, the names of those
	 * that came, went, or have other words or rules. PURE.
	 */
	public static function changes( array $from, array $to ): array {
		$d    = ZDZ_Price_Book::diff( array( 'items' => self::items( $from ) ), array( 'items' => self::items( $to ) ) );
		$rest = static function ( array $book ): array {
			$out = array();
			foreach ( (array) ( $book['families'] ?? array() ) as $k => $f ) {
				unset( $f['scheme']['params']['variants'] );
				$out[ (string) ( $f['item']['display_name'] ?? $k ) ] = wp_json_encode( $f );
			}
			return $out;
		};
		$a = $rest( $from );
		$b = $rest( $to );
		$d['families'] = array_values( array_filter( array_unique( array_merge( array_keys( $a ), array_keys( $b ) ) ), static function ( $k ) use ( $a, $b ) { return ( $a[ $k ] ?? '' ) !== ( $b[ $k ] ?? '' ); } ) );
		$d['whole']    = wp_json_encode( array_filter( (array) ( $from['options'] ?? array() ) ) ) !== wp_json_encode( array_filter( (array) ( $to['options'] ?? array() ) ) );
		$d['counts']   = array_filter( array( 'price' => count( $d['price'] ), 'added' => count( $d['added'] ), 'removed' => count( $d['removed'] ), 'cost' => count( $d['cost'] ), 'families' => count( $d['families'] ), 'whole' => $d['whole'] ? 1 : 0 ) );
		return $d;
	}

	/* ------------------------------------------------------------------ bringing one back */

	/**
	 * Puts one copy back, whole. What stands now is kept first, so this can be taken back like any change. Returns '' or
	 * why it could not be done.
	 */
	public static function bring_back( int $id ): string {
		$lock = self::lock( 5 );
		if ( '' === $lock ) {
			return __( 'Somebody else is changing the price list just now. Try again in a minute.', 'zorderz' );
		}
		try {
			$v = self::one( $id );
			if ( ! $v ) {
				return __( 'That price list is not there any more, or its copy is damaged. Nothing was changed.', 'zorderz' );
			}
			self::keep();
			if ( hash_equals( (string) $v['row']['sha'], self::sha( self::live() ) ) ) {
				return __( 'That price list is the one in use.', 'zorderz' );
			}
			$wrong = ZDZ_Price_Book::put_back( $v['book'] );
			foreach ( self::options() as $opt ) {
				$was = $v['book']['options'][ $opt ] ?? null;
				if ( null === $was ) {
					delete_option( $opt );
				} else {
					update_option( $opt, $was, true );
				}
			}
			ZDZ_Item_Engine::flush();
			ZDZ_Price_Book::flush();
			$whole = ! $wrong && hash_equals( (string) $v['row']['sha'], self::sha( self::live() ) );
			/* translators: 1: a version's number, 2: a date */
			self::keep( 'back', sprintf( __( 'no. %1$d of %2$s', 'zorderz' ), $id, substr( (string) $v['row']['made_at'], 0, 10 ) ) );
			if ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
				ZDZ_Admin_Dashboard::log_action( (int) get_current_user_id(), 'price_book_back', 'Price list no. ' . $id . ( $whole ? ' brought back.' : ' brought back in part.' ), 'zorderz' );
			}
			return $whole ? '' : __( 'Not all of it could be brought back. Look at the prices below. The list from before is the one above it in the versions, and can be brought back.', 'zorderz' ) . ( $wrong ? ' ' . implode( ' ', array_slice( $wrong, 0, 3 ) ) : '' );
		} finally {
			self::unlock( $lock );
		}
	}

	/* ------------------------------------------------------------------ the page */

	private static function allowed(): bool {
		return current_user_can( ZDZ_Price_Book::CAP ) && ! ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on() );
	}

	public static function handle_bring_back(): void {
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), 403 );
		}
		$id = absint( wp_unslash( $_POST['id'] ?? 0 ) );   // phpcs:ignore WordPress.Security.NonceVerification.Missing -- part of the nonce's name, checked next
		check_admin_referer( 'zdz_pb_bring_back_' . $id );
		$why = self::bring_back( $id );
		set_transient( 'zdz_pb_msg_' . (int) get_current_user_id(), array( '' === $why ? __( 'Done. That price list is in use again. Estimates that were made keep their prices.', 'zorderz' ) : $why, '' === $why ), 300 );
		wp_safe_redirect( add_query_arg( array( 'page' => ZDZ_Price_Book_Admin::PAGE, 'zdz_pb_done' => '' === $why ? '1' : '0' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/** "3 prices, 1 new", from the counts of changes(). PURE. */
	public static function in_words( array $counts, bool $costs ): string {
		$n   = static function ( string $k ) use ( $counts ): int { return (int) ( $counts[ $k ] ?? 0 ); };
		$out = array();
		/* translators: %d: how many prices changed */
		$n( 'price' ) && $out[] = sprintf( _n( '%d price', '%d prices', $n( 'price' ), 'zorderz' ), $n( 'price' ) );
		/* translators: %d: how many items are new */
		$n( 'added' ) && $out[] = sprintf( __( '%d new', 'zorderz' ), $n( 'added' ) );
		/* translators: %d: how many items are gone */
		$n( 'removed' ) && $out[] = sprintf( __( '%d gone', 'zorderz' ), $n( 'removed' ) );
		/* translators: %d: how many costs changed */
		$costs && $n( 'cost' ) && $out[] = sprintf( _n( '%d cost', '%d costs', $n( 'cost' ), 'zorderz' ), $n( 'cost' ) );
		$n( 'families' ) && $out[] = __( 'rules or words', 'zorderz' );
		$n( 'whole' ) && $out[] = __( 'jobs at one price', 'zorderz' );
		return implode( ', ', $out );
	}

	private static function how( array $r ): string {
		$words = array(
			'first' => __( 'as it was when versions began', 'zorderz' ),
			'items' => __( 'changed in the catalog', 'zorderz' ),
			'pack'  => __( 'from an Identity Pack', 'zorderz' ),
			'undo'  => __( 'an Identity Pack taken back', 'zorderz' ),
			'back'  => __( 'brought back', 'zorderz' ),
		);
		return ( $words[ $r['how'] ] ?? (string) $r['how'] ) . ( '' !== (string) $r['note'] ? ': ' . $r['note'] : '' );
	}

	private static function who( int $uid ): string {
		$u = $uid > 0 ? get_userdata( $uid ) : null;
		return $u ? (string) $u->display_name : '';
	}

	/** The card on Zorderz → Price Book (action zdz_price_book_page). */
	public static function render(): void {
		if ( ! self::allowed() ) {
			return;
		}
		$costs = ZDZ_Price_Book::may_see_costs( (int) get_current_user_id() );
		$rows  = self::rows();
		echo '<div class="zdz-pb-card" id="zdz-pb-versions"><h2 style="margin-top:0">' . esc_html__( 'Versions of the price list', 'zorderz' ) . '</h2>';
		if ( ! $rows ) {
			echo '<p class="zdz-pb-muted">' . esc_html__( 'None yet. From the first price list on, each change is kept here, and any earlier list can be brought back.', 'zorderz' ) . '</p></div>';
			return;
		}
		$view = absint( wp_unslash( $_GET['version'] ?? 0 ) );   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which one is shown; nothing is changed by it
		if ( $view > 0 ) {
			self::render_one( $view, (int) $rows[0]['id'], $costs );
		}
		echo '<div class="zdz-pb-scroll"><table><thead><tr><th>' . esc_html__( 'No.', 'zorderz' ) . '</th><th></th><th>' . esc_html__( 'When', 'zorderz' ) . '</th><th>' . esc_html__( 'How', 'zorderz' ) . '</th><th>' . esc_html__( 'Changed', 'zorderz' ) . '</th><th class="n">' . esc_html__( 'Items', 'zorderz' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $i => $r ) {
			$who = self::who( (int) $r['made_by'] );
			$url = add_query_arg( array( 'page' => ZDZ_Price_Book_Admin::PAGE, 'version' => (int) $r['id'] ), admin_url( 'admin.php' ) ) . '#zdz-pb-versions';
			echo '<tr><td>' . (int) $r['id'] . '</td><td>' . ( 0 === $i ? '<strong>' . esc_html__( 'In use', 'zorderz' ) . '</strong><br>' : '' ) . '<a href="' . esc_url( $url ) . '">' . ( 0 === $i ? esc_html__( 'What changed', 'zorderz' ) : esc_html__( 'Look at it', 'zorderz' ) ) . '</a></td><td>' . esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (string) $r['made_at'] ) . ( '' !== $who ? ', ' . $who : '' ) ) . '</td>'
				. '<td>' . esc_html( self::how( $r ) ) . '</td><td>' . esc_html( self::in_words( (array) json_decode( (string) $r['changed'], true ), $costs ) ) . '</td><td class="n">' . (int) $r['item_count'] . '</td></tr>';
		}
		echo '</tbody></table></div></div>';
	}

	/** One copy: what it changed when it came, and, unless it is the one in use, what bringing it back would change now. */
	private static function render_one( int $id, int $newest, bool $costs ): void {
		$v = self::one( $id );
		if ( ! $v ) {
			echo '<p class="zdz-pb-warn">' . esc_html__( 'That price list is not there any more, or its copy is damaged.', 'zorderz' ) . '</p>';
			return;
		}
		$live = self::live();
		$same = hash_equals( (string) $v['row']['sha'], self::sha( $live ) );
		echo '<div style="border:1px solid #dcdcde;border-radius:6px;padding:8px 14px;margin:0 0 14px">';
		/* translators: 1: a version's number, 2: a date */
		echo '<h3>' . esc_html( sprintf( __( 'No. %1$d of %2$s', 'zorderz' ), $id, mysql2date( get_option( 'date_format' ), (string) $v['row']['made_at'] ) ) ) . '</h3>';
		if ( $same ) {
			global $wpdb;
			$prev = self::one( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM `' . self::table() . '` WHERE id < %d ORDER BY id DESC LIMIT 1', $id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- self::table() is $wpdb->prefix plus the class constant TABLE
			echo '<p>' . esc_html__( 'This price list is in use.', 'zorderz' ) . '</p>';
			$prev ? self::render_changes( self::changes( $prev['book'], $v['book'] ), __( 'Against the one before:', 'zorderz' ), $costs ) : null;
		} else {
			self::render_changes( self::changes( $live, $v['book'] ), __( 'If you bring it back, this changes:', 'zorderz' ), $costs );
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'zdz_pb_bring_back_' . $id );
			echo '<input type="hidden" name="action" value="zdz_pb_bring_back"><input type="hidden" name="id" value="' . (int) $id . '"><p><button class="button button-primary">' . esc_html__( 'Bring this one back', 'zorderz' ) . '</button> <span class="description">'
				. esc_html__( 'New estimates are priced from it at once. Estimates that were made keep their prices. The list in use now stays in the versions.', 'zorderz' ) . '</span></p></form>';
		}
		echo '</div>';
	}

	private static function render_changes( array $d, string $head, bool $costs ): void {
		$words = self::in_words( $d['counts'], $costs );
		echo '<p><strong>' . esc_html( $head ) . '</strong> ' . esc_html( '' !== $words ? $words : __( 'nothing a price depends on', 'zorderz' ) ) . '.</p>';
		$money = static function ( $v ): string { return null === $v ? __( 'none', 'zorderz' ) : (string) ZDZ_Business_Profile::money( (float) $v ); };
		$list  = array();
		foreach ( $d['price'] as $c ) {
			$pair   = $money( $c['old'] ) === $money( $c['new'] );   // the price of one is the same: that of two together changed
			$list[] = array( $pair ? array( 'label' => $c['label'] . ' ' . __( '(the price of a pair)', 'zorderz' ) ) + $c : $c, $pair ? '' : $money( $c['old'] ), $pair ? __( 'changed', 'zorderz' ) : $money( $c['new'] ) );
		}
		foreach ( $d['added'] as $c ) {
			$list[] = array( $c, __( 'not there', 'zorderz' ), $money( $c['new_price'] ) );
		}
		foreach ( $d['removed'] as $c ) {
			$list[] = array( $c, $money( $c['old_price'] ), __( 'gone', 'zorderz' ) );
		}
		if ( $list ) {
			echo '<div class="zdz-pb-scroll"><table><thead><tr><th>' . esc_html__( 'Item', 'zorderz' ) . '</th><th class="n">' . esc_html__( 'Before', 'zorderz' ) . '</th><th class="n">' . esc_html__( 'After', 'zorderz' ) . '</th></tr></thead><tbody>';
			foreach ( array_slice( $list, 0, 400 ) as $r ) {
				echo '<tr><td>' . esc_html( (string) $r[0]['label'] ) . ' <span class="zdz-pb-muted">' . esc_html( (string) $r[0]['sku'] ) . '</span></td><td class="n">' . esc_html( $r[1] ) . '</td><td class="n">' . esc_html( $r[2] ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
			if ( count( $list ) > 400 ) {
				/* translators: %d: how many more items */
				echo '<p class="zdz-pb-muted">' . esc_html( sprintf( __( 'and %d more', 'zorderz' ), count( $list ) - 400 ) ) . '</p>';
			}
		}
		if ( $d['families'] ) {
			echo '<p>' . esc_html__( 'Rules or words of:', 'zorderz' ) . ' ' . esc_html( implode( ', ', $d['families'] ) ) . '</p>';
		}
	}
}
