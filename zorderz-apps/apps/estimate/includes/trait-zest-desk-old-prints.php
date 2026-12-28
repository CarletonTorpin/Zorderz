<?php
/**
 * ZEST_Desk_Old_Prints - what a customer saw of an estimate, kept and compared as a fingerprint.
 *
 * A customer approves the version their page shows. Before that approval is recorded on Estimates' row, or on the billing
 * system's own copy, each is asked whether it still holds that very version: same total, same lines, same notes. The same
 * estimate must therefore give the same fingerprint wherever it is read: the desk's sealed body, Estimates' row, the
 * billing system's answer. So the lines and notes this app writes itself are left out, access codes are cut, spaces and
 * the way a number is written do not count, and everything else does: one word more is another version.
 *
 * Only hashes are kept, never a word of the estimate, in one options row per desk record, written once.
 *
 * A comparison answers yes, no, or null: not known, because something could not be read. Null is "later" for whoever asked,
 * never a yes and never a no.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Old_Prints {

	/** The warranty lines this app adds to notes, and their addresses (once a request). */
	private static $warranty = null;

	/* ================================================================== the fingerprint */

	/**
	 * { ln: hash of the lines (name, description, quantity, rate) and the notes, tm: hash of the terms }. $lines in the
	 * desk's shape. Left out: a $0 location line, this business's own $0 leading and closing lines, an empty line; a
	 * description that only repeats its name; in the notes what own_note_line() knows and the payment schedule's block.
	 */
	public static function seen_print( array $lines, string $notes, string $terms ): array {
		$ls = array();
		foreach ( $lines as $l ) {
			$name = is_array( $l ) ? self::print_text( (string) ( $l['name'] ?? '' ) ) : '';
			$desc = is_array( $l ) ? self::print_text( (string) ( $l['description'] ?? '' ) ) : '';
			$rate = is_array( $l ) ? (int) ( $l['rate_cents'] ?? 0 ) : 0;
			$desc = $desc === $name ? '' : $desc;
			if ( 0 === $rate && ( self::own_line( $name ) || '' === $name . $desc ) ) {
				continue;
			}
			$ls[] = array( $name, $desc, self::print_qty( $l['qty'] ?? '1' ), $rate );
		}
		return array(
			'ln' => self::print_hash( array( $ls, self::print_notes( $notes ) ) ),
			'tm' => self::print_hash( self::print_text( $terms ) ),
		);
	}

	private static function print_hash( $v ): string {
		return hash( 'sha256', 'v' . self::PRINT_V . '|' . wp_json_encode( $v ) );
	}

	/** Words as the fingerprint reads them: codes cut, the desk's one line of plain text, accents composed. */
	private static function print_text( string $s ): string {
		return '' === $s ? '' : ZEST_Desk::plain( ZEST_Desk::cut_text( $s ), true );
	}

	/** A quantity as a number ("4", "4.0" and 4 are the same), else its words. */
	private static function print_qty( $q ): string {
		if ( ! is_numeric( $q ) ) {
			return self::print_text( is_scalar( $q ) ? (string) $q : '' );
		}
		$t = rtrim( rtrim( sprintf( '%.4F', (float) $q ), '0' ), '.' );
		return '' === $t || '-0' === $t ? '0' : $t;
	}

	/** Is this the name of a $0 line this app writes itself: the location line, or one of the document conventions' own? */
	private static function own_line( string $name ): bool {
		if ( 1 === preg_match( '/^(?:property\s+)?location\b/i', $name ) ) {
			return true;
		}
		if ( class_exists( 'ZEST_Desk_Paper' ) && method_exists( 'ZEST_Desk_Paper', 'is_tax_line' ) && ZEST_Desk_Paper::is_tax_line( array( 'name' => $name ) ) ) {
			return true;
		}
		$own = array();
		if ( '' !== $name && class_exists( 'ZDZ_Doc_Conventions' ) ) {
			foreach ( (array) ZDZ_Doc_Conventions::get( 'estimate.leading', array() ) as $spec ) {
				$own = array_merge( $own, array( $spec['description'] ?? '' ), (array) ( $spec['description_synonyms'] ?? array() ) );
			}
			$own = array_merge( $own, array_column( (array) ZDZ_Doc_Conventions::get( 'estimate.trailing', array() ), 'text' ) );
		}
		foreach ( $own as $o ) {
			if ( is_scalar( $o ) && 0 === strcasecmp( self::print_text( (string) $o ), $name ) ) {
				return true;
			}
		}
		return false;
	}

	/** Notes without what this app adds to them itself. */
	private static function print_notes( string $notes ): string {
		$notes = class_exists( 'ZEST_Terms_Note' ) ? (string) ZEST_Terms_Note::take_out( $notes ) : $notes;
		$keep  = array();
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $notes ) as $line ) {
			$line = trim( str_replace( "\xC2\xA0", ' ', (string) $line ) );
			if ( '' !== $line && ! self::own_note_line( $line ) ) {
				$keep[] = $line;
			}
		}
		return self::print_text( implode( "\n", $keep ) );
	}

	/**
	 * Is this one trimmed line one that this app writes into an estimate's notes? Each is known by its writer's own test,
	 * never by a looser one, so a person's words that only start like it still count: the provenance line, the desk's
	 * "Earlier number:" line, a warranty line, a follow-up's line.
	 */
	private static function own_note_line( string $line ): bool {
		if ( class_exists( 'ZDZ_Doc_Conventions' ) && ZDZ_Doc_Conventions::is_provenance_line( $line ) ) {
			return true;
		}
		if ( class_exists( 'ZEST_Desk_Catchup' ) && method_exists( 'ZEST_Desk_Catchup', 'is_own_note_line' ) ? ZEST_Desk_Catchup::is_own_note_line( $line ) : 1 === preg_match( '/^earlier\s+number\s*:/i', $line ) ) {
			return true;
		}
		foreach ( self::warranty_marks() as $mark ) {
			if ( false !== stripos( $line, $mark ) ) {
				return true;
			}
		}
		return class_exists( 'ZEST_Followup' ) && ZEST_Followup::line_ok( $line );
	}

	/** What a warranty line of this app is known by: its page's address (without its scheme), for each product family that has one. */
	private static function warranty_marks(): array {
		if ( null === self::$warranty ) {
			self::$warranty = array();
			foreach ( class_exists( 'ZEST_Warranty_Note' ) && class_exists( 'ZEST_Price_Book_Lines' ) ? ZEST_Price_Book_Lines::families() : array() as $f ) { // phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.famRemoved -- ZEST_Price_Book_Lines::families() is a method of this app, not the removed fam extension
				if ( 1 === preg_match( '#https://(\S+)#', ZEST_Warranty_Note::line_for( $f ), $m ) ) {
					self::$warranty[] = rtrim( $m[1], '/.' );
				}
			}
		}
		return self::$warranty;
	}

	/* ------------------------------------------------------------------ terms */

	/** The terms a document gets when none are typed, now (the desk's setting). */
	private static function default_terms(): string {
		$plain = 'Due upon completion';
		$t     = trim( (string) get_option( 'zest_default_terms', $plain ) );
		return '' !== $t ? $t : $plain;
	}

	/** Their hash, kept with an approval: a business that changes its default later has not changed what was approved. */
	public static function default_terms_hash(): string {
		return self::print_hash( self::print_text( self::default_terms() ) );
	}

	/**
	 * Do the terms a customer would read now ($now: a fingerprint) say what they read when they approved ($seen: its tm, and
	 * dh, the default in force then)? The same words do. An approved version that showed none also goes with the default
	 * that was in force then, or the plain one the app writes for "none". Anything else is another text.
	 */
	public static function terms_same( array $seen, array $now ): bool {
		$was = (string) ( $seen['tm'] ?? '' );
		$is  = (string) ( $now['tm'] ?? '' );
		if ( '' !== $was && $was === $is ) {
			return true;
		}
		$none = self::print_hash( '' );
		return $was === $none && in_array( $is, array_filter( array( $none, self::print_hash( self::print_text( 'Due upon completion' ) ), (string) ( $seen['dh'] ?? '' ) ), 'strlen' ), true );
	}

	/**
	 * terms_same() for a document sent again: terms its page did not show (its copy here had none) are not compared. One from the
	 * sealed history (`h`) shows the billing system's own, so there "none" is compared too.
	 */
	private static function terms_still( array $seen, array $now, bool $linked ): bool {
		return ( $linked && empty( $seen['h'] ) && (string) ( $seen['tm'] ?? '' ) === self::print_hash( '' ) ) || self::terms_same( $seen, $now );
	}

	/** The currency an answer of the billing system's names (three letters), or '' when it names none. */
	private static function fb_currency( array $doc ): string {
		foreach ( array( $doc['currency_code'] ?? null, is_array( $doc['amount'] ?? null ) ? ( $doc['amount']['code'] ?? null ) : null ) as $c ) {
			$c = is_string( $c ) ? strtoupper( trim( $c ) ) : '';
			if ( 1 === preg_match( '/^[A-Z]{3}\z/', $c ) ) {
				return $c;
			}
		}
		return '';
	}

	/* ================================================================== reading each copy */

	/** The version a desk record's customer sees, from its sealed body. */
	public static function seen_of_body( array $body ): array {
		$b     = self::view_body( $body );
		$words = static function ( string $k ) use ( $b ): string {
			return is_scalar( $b[ $k ] ?? null ) ? (string) $b[ $k ] : '';
		};
		return self::seen_print( array_filter( (array) ( $b['lines'] ?? array() ), 'is_array' ), $words( 'notes' ), $words( 'terms' ) );
	}

	/** The total that customer sees, in minor units: an older document's own, else the lines' sum. */
	public static function seen_cents( array $body ): int {
		$old = self::old_of_body( $body );
		if ( null !== $old ) {
			return (int) ( $old['amount_cents'] ?? -1 );
		}
		$sum = 0;
		foreach ( (array) ( $body['lines'] ?? array() ) as $l ) {
			$sum += is_array( $l ) ? (int) ZEST_Docs_Gate::line_cents( (string) ( $l['qty'] ?? '1' ), (int) ( $l['rate_cents'] ?? 0 ) ) : 0;
		}
		return $sum + ( class_exists( 'ZEST_Tax' ) ? ZEST_Tax::added( (array) ( $body['lines'] ?? array() ) ) : 0 );
	}

	/** The billing system's total of one of its estimates, in minor units; null when it gave none. */
	public static function fb_amount_cents( $doc ): ?int {
		$a = is_array( $doc ) ? ( $doc['amount'] ?? null ) : null;
		$a = is_array( $a ) ? ( $a['amount'] ?? null ) : $a;
		return is_numeric( $a ) ? self::minor( $a ) : null;
	}

	/**
	 * The billing system's own estimate, as it just answered (with its lines); null when that is not a whole answer: no
	 * lines at all, or an empty list beside a total that is not nothing.
	 */
	public static function fb_print( array $est ): ?array {
		if ( ! is_array( $est['lines'] ?? null ) || ( array() === $est['lines'] && 0 !== self::fb_amount_cents( $est ) ) ) {
			return null;
		}
		$lines = array();
		foreach ( array_filter( $est['lines'], 'is_array' ) as $l ) {
			$lines[] = array( 'name' => (string) ( $l['name'] ?? '' ), 'description' => (string) ( $l['description'] ?? '' ), 'qty' => $l['qty'] ?? ( $l['quantity'] ?? '1' ), 'rate_cents' => self::minor( $l['unit_cost'] ?? 0 ) );
		}
		return self::seen_print( $lines, is_scalar( $est['notes'] ?? null ) ? (string) $est['notes'] : '', is_scalar( $est['terms'] ?? null ) ? (string) $est['terms'] : '' );
	}

	/** A row's lines as its items hold them, in either of the shapes this app has stored them in. */
	private static function row_items_lines( array $row ): array {
		$items = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		$out   = array();
		foreach ( array_filter( is_array( $items ) ? $items : array(), 'is_array' ) as $it ) {
			$own  = array_key_exists( 'sub_description', $it ) || ! isset( $it['name'] );   // this app's own shape names the thing in `description`
			$name = (string) ( $own ? ( $it['description'] ?? '' ) : $it['name'] );
			$desc = (string) ( $own ? ( $it['sub_description'] ?? '' ) : ( $it['full_description'] ?? ( $it['description'] ?? '' ) ) );
			$note = $own && is_scalar( $it['notes'] ?? null ) ? trim( (string) $it['notes'] ) : '';
			$desc = '' !== $note ? ( '' !== trim( $desc ) ? $desc : $name ) . ' - ' . $note : $desc;
			$out[] = array( 'name' => $name, 'description' => $desc, 'qty' => $it['quantity'] ?? ( $it['qty'] ?? '1' ), 'rate_cents' => self::minor( $it['unit_price'] ?? ( $it['unit_cost'] ?? 0 ) ) );
		}
		return $out;
	}

	/**
	 * A row's fingerprints: ln its whole text as Open reads it, lc the same cut to what the desk keeps of a line (what a
	 * record made from it now would hold), lr its lines as the items hold them, tm its terms.
	 */
	private static function row_prints( array $row ): array {
		$notes = ZEST_Desk::cut_text( (string) ( $row['notes'] ?? '' ) );
		$whole = self::seen_print( self::row_doc_lines( $row, true )[0], $notes, (string) ( $row['terms'] ?? '' ) );
		return array(
			'ln' => $whole['ln'],
			'lc' => self::seen_print( self::row_doc_lines( $row )[0], $notes, '' )['ln'],
			'lr' => self::seen_print( self::row_items_lines( $row ), $notes, '' )['ln'],
			'tm' => $whole['tm'],
		);
	}

	/**
	 * What each of these billing estimates holds now, read as Open and a re-send read it: id => { amount (its row's total),
	 * ledger (the ledger's, or null), ln lc lr tm (row_prints()), fst (the billing system's own status, 1-6), id (the very
	 * row read) }. An estimate with no row is left out; null when a read failed.
	 */
	public static function est_now( array $ids ): ?array {
		$newest = class_exists( 'ZEST_Desk' ) ? self::newest_rows( $ids ) : null;
		$led    = $newest ? self::ledger_estimates( array_map( 'strval', array_keys( $newest ) ) ) : array();
		if ( null === $newest || false === $led ) {
			return null;
		}
		$out = array();
		foreach ( $newest as $id => $r ) {
			$l                   = is_array( $led ) ? ( $led[ $id ] ?? null ) : null;
			$sum                 = self::row_doc_lines( $r )[1];
			list( , , $t, $own ) = self::est_status( $r, $l );
			$out[ $id ]          = array( 'amount' => $sum + self::row_adjust( $r, $sum ), 'ledger' => $t, 'fst' => $own, 'id' => (int) $r['id'] ) + self::row_prints( $r );
		}
		return $out;
	}

	/* ================================================================== the comparisons */

	/**
	 * Has a document changed since it came onto the desk with $was (an estimate's total; what an invoice owed)? $now:
	 * est_now()'s or inv_now()'s entry; not read is "not changed". An estimate: its row says another total, or the ledger
	 * does by more than one minor unit. An invoice: it owes more, or less than $was without the desk's own payments.
	 */
	public static function changed_since( string $kind, int $was, ?array $now, int $paid_here = 0 ): bool {
		if ( null === $now ) {
			return false;
		}
		if ( 'invoice' === $kind ) {
			$owed = (int) ( $now['owed'] ?? $was );
			return $owed > $was || $owed < $was - max( 0, $paid_here );
		}
		return (int) ( $now['amount'] ?? $was ) !== $was || ( isset( $now['ledger'] ) && abs( (int) $now['ledger'] - $was ) > 1 );
	}

	/**
	 * Does Estimates' estimate still hold the version its customer approved: its total exactly $approved minor units, and
	 * ($seen) the same lines, notes and terms? $linked false: a row the desk wrote itself, read as its items hold it. true
	 * when Estimates has no row of it (nothing to compare, nothing to stamp); null when it could not be read. $row_id
	 * answers the very row compared (0: none): that one is stamped, never another.
	 */
	public static function row_still( string $id, int $approved, ?array $seen = null, bool $linked = true, ?int &$row_id = null ): ?bool {
		$row_id = 0;
		$now    = $approved < 0 ? null : self::est_now( array( $id ) );
		if ( null === $now ) {
			return null;
		}
		if ( ! isset( $now[ $id ] ) ) {
			return true;
		}
		$row_id = $now[ $id ]['id'];
		if ( $now[ $id ]['amount'] !== $approved ) {
			return false;
		}
		return null === $seen || ( $now[ $id ][ $linked ? 'ln' : 'lr' ] === (string) ( $seen['ln'] ?? '' ) && ( ! $linked || self::terms_still( $seen, $now[ $id ], true ) ) );
	}

	/**
	 * Does the billing system's own estimate, just read ($live: its answer, with its lines), hold the approved version: its
	 * total within one minor unit, the same lines, notes and terms, and one from the sealed history still in the business's own
	 * currency, as its page said? null when its answer is not a whole one.
	 */
	public static function fb_still( int $approved, array $seen, array $live, bool $linked ): ?bool {
		$now = self::fb_print( $live );
		if ( null === $now ) {
			return null;
		}
		$total = self::fb_amount_cents( $live );
		if ( null !== $total && abs( $total - $approved ) > 1 ) {
			return false;
		}
		if ( ! empty( $seen['h'] ) && ! in_array( self::fb_currency( $live ), array( '', ZEST_History_Body::currency() ), true ) ) {
			return false;
		}
		return $now['ln'] === (string) ( $seen['ln'] ?? '' ) && self::terms_still( $seen, $now, $linked );
	}

	/** Does this row, as the desk wrote it for one of its own estimates, still hold the approved lines, notes and total? */
	public static function row_holds( array $row, int $cents, array $seen ): bool {
		$lines = self::row_items_lines( $row );
		$sum   = 0;
		foreach ( $lines as $l ) {
			$sum += (int) ZEST_Docs_Gate::line_cents( self::print_qty( $l['qty'] ), (int) $l['rate_cents'] );
		}
		$notes = ZEST_Desk::cut_text( (string) ( $row['notes'] ?? '' ) );
		return abs( $sum + self::row_adjust( $row, $sum ) - $cents ) <= 1 && self::seen_print( $lines, $notes, '' )['ln'] === (string) ( $seen['ln'] ?? '' );
	}

	/* ================================================================== what is kept */

	private static function doc_id_ok( string $doc_id ): bool {
		return 1 === preg_match( '/^d_[a-z0-9]{20}\z/', $doc_id );
	}

	/** One options row, written once and never over: true when it was written now. */
	private static function keep_once( string $name, array $value ): bool {
		$db  = self::db();
		$val = (string) wp_json_encode( array( 'n' => self::PRINT_V ) + $value );
		if ( null === $db || '' === $val ) {
			return false;
		}
		if ( 1 === (int) $db->query( $db->prepare( "INSERT IGNORE INTO {$db->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $val ) ) ) {
			return true;
		}
		// there already: replaced only when it was kept by other rules, and only over that very value
		$was = $db->get_var( $db->prepare( "SELECT option_value FROM {$db->options} WHERE option_name = %s LIMIT 1", $name ) );
		return is_string( $was ) && null === self::kept_value( $was )
			&& 1 === (int) $db->query( $db->prepare( "UPDATE {$db->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $val, $name, $was ) );
	}

	/** A kept value read back ({ ln, tm?, dh? }), or null: none, or kept by other rules. */
	private static function kept_value( $raw ): ?array {
		$k = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $k ) || self::PRINT_V !== (int) ( $k['n'] ?? 0 ) || ! self::is_hash( $k['ln'] ?? '' ) ) {
			return null;
		}
		return array( 'ln' => (string) $k['ln'], 'tm' => self::is_hash( $k['tm'] ?? '' ) ? (string) $k['tm'] : '', 'dh' => self::is_hash( $k['dh'] ?? '' ) ? (string) $k['dh'] : '' );
	}

	private static function is_hash( $v ): bool {
		return is_string( $v ) && 1 === preg_match( '/^[0-9a-f]{64}\z/', $v );
	}

	/**
	 * These options rows in one read of the table itself (never a cached "not there" from before they were written): name =>
	 * value; null when it could not be read.
	 */
	private static function kept_rows( array $names ): ?array {
		$db  = self::db();
		$out = array();
		foreach ( null === $db ? array() : array_chunk( array_values( array_unique( $names ) ), self::CHUNK ) as $part ) {
			$rows = self::read( $db->prepare( "SELECT option_name, option_value FROM {$db->options} WHERE option_name IN ( " . self::places( $part ) . ' )', $part ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- the options table and one %s per name
			if ( null === $rows ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$out[ (string) $r['option_name'] ] = (string) $r['option_value'];
			}
		}
		return $out;
	}

	private static function kept( string $prefix, string $doc_id ): ?array {
		$rows = self::doc_id_ok( $doc_id ) ? self::kept_rows( array( $prefix . $doc_id ) ) : null;
		return self::kept_value( $rows[ $prefix . $doc_id ] ?? null );
	}

	/** The whole text a document came onto the desk with (keep_print()), as its hash; null when none is kept. */
	public static function kept_print( string $doc_id ): ?string {
		return self::kept( self::PRINT_PREFIX, $doc_id )['ln'] ?? null;
	}

	/** The fingerprint kept at a record's approval (keep_seen()): { ln, tm, dh }; null when none is kept. */
	public static function kept_seen( string $doc_id ): ?array {
		$k = self::kept( self::SEEN_PREFIX, $doc_id );
		return null !== $k && '' !== $k['tm'] ? $k : null;
	}

	/**
	 * When an estimate is sent again: the fingerprint it came onto the desk with, kept once. The desk keeps a long name or
	 * description cut, so what is kept is the whole text of the row it was made from ($row: the one just read; none: its
	 * newest), as long as that row, cut the same way, is what the record holds; else the record's own text, which then reads
	 * as changed. true when kept now; a row that could not be read keeps nothing (a later look does).
	 */
	public static function keep_print( string $doc_id, array $body, ?array $row = null ): bool {
		$old = self::old_of_body( $body );
		if ( ! self::doc_id_ok( $doc_id ) || null === $old || 'estimate' !== $old['kind'] || ! class_exists( 'ZEST_Desk' ) ) {
			return false;
		}
		$id = (string) $old['id'];
		if ( ! is_array( $row ) || (string) ( $row['billing_doc_id'] ?? '' ) !== $id ) {
			$newest = self::newest_rows( array( $id ) );
			if ( null === $newest ) {
				return false;
			}
			$row = $newest[ $id ] ?? null;
		}
		$held = self::seen_of_body( $body )['ln'];
		$now  = null !== $row ? self::row_prints( $row ) : null;
		return self::keep_once( self::PRINT_PREFIX . $doc_id, array( 'ln' => null !== $now && $now['lc'] === $held ? $now['ln'] : $held ) );
	}

	/**
	 * At the first approval of a desk estimate ($body: the version its page showed): that version's fingerprint, kept once.
	 * For one sent again it is the whole text it came onto the desk with, kept now if it was not yet, so a copy kept later
	 * can never stand in for what the customer approved. true when kept now.
	 */
	public static function keep_seen( string $doc_id, int $version, array $body ): bool {
		if ( ! self::doc_id_ok( $doc_id ) || ! class_exists( 'ZEST_Desk' ) ) {
			return false;
		}
		$seen = self::seen_of_body( $body );
		if ( null !== self::old_of_body( $body ) ) {
			$whole = self::kept_print( $doc_id );
			if ( null === $whole ) {
				self::keep_print( $doc_id, $body );
				$whole = self::kept_print( $doc_id );   // still none: the record's own text, which fails safe
			}
			$seen['ln'] = $whole ?? $seen['ln'];
		}
		return self::keep_once( self::SEEN_PREFIX . $doc_id, array( 'v' => $version, 'ln' => $seen['ln'], 'tm' => $seen['tm'], 'dh' => self::default_terms_hash(), 'c' => self::seen_cents( $body ) ) );
	}

	/**
	 * What a customer approved: the fingerprint kept at that approval decides; with none kept, the record's own body (an
	 * approved record never changes in the store), with the whole text it came with when that is kept. `h`: it came from the sealed
	 * history, so its page showed the billing system's own terms.
	 */
	public static function approved_seen( string $doc_id, array $body ): array {
		$from = self::from_history( $body ) ? array( 'h' => true ) : array();
		$kept = self::kept_seen( $doc_id );
		if ( null !== $kept ) {
			return $kept + $from;
		}
		$seen  = self::seen_of_body( $body ) + $from;
		$whole = null !== self::old_of_body( $body ) ? self::kept_print( $doc_id ) : null;
		return null !== $whole ? array( 'ln' => $whole ) + $seen : $seen;
	}
}
