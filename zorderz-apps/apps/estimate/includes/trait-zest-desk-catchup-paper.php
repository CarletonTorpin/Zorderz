<?php
/**
 * ZEST_Desk_Catchup_Paper - what goes on a document in the billing system: whose it is, its lines and notes as this business
 * writes them, its customer's fields; and the preview of all that ("What will be sent").
 *
 * The customer already has this document from the desk, so nothing they read is worded again or rounded here. Only the lines
 * the business's document conventions ask for are added (ZDZ_Doc_Conventions; by default none): the location line with the
 * salesperson's code, the "Prepared by" line, the closing line and the warranty line (ZEST_Desk_Paper), and the desk's
 * temporary number ("Earlier number: ..."), so the two papers can be matched. Where no such line names the salesperson, their
 * code stands behind that number: Commission and every count by person go by it.
 *
 * A document must name its own salesperson and nobody else, because Estimates and everything that pays by it read that from
 * the document's own words. One that names another person is corrected; when that does not work out, a person looks.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Catchup_Paper {

	/* ─────────────────────────── whose it is ─────────────────────────── */

	/**
	 * The document's salesperson: { uid, name, initials, paren, how }, or null when nobody can be credited. The first of
	 * these decides, with no falling through: an administrator's choice; the person it is for; its maker, only when the
	 * document has no `for` at all. That person must be on the desk's For list; where nobody in the business has a code there
	 * is no list, and whoever it is counts by name (`initials` '').
	 */
	public static function salesperson( array $body, array $row = array() ): ?array {
		$id   = (string) ( $row['id'] ?? '' );
		$all  = '' !== $id ? get_option( self::OVERRIDE, array() ) : array();
		$over = is_array( $all ) && is_numeric( $all[ $id ] ?? null ) ? (int) $all[ $id ] : 0;
		if ( $over > 0 ) {
			list( $uid, $how ) = array( $over, 'override' );
		} elseif ( isset( $body['for'] ) ) {
			list( $uid, $how ) = array( is_array( $body['for'] ) ? (int) ( $body['for']['uid'] ?? 0 ) : 0, 'for' );
		} else {
			list( $uid, $how ) = array( is_array( $body['made_by'] ?? null ) ? (int) ( $body['made_by']['id'] ?? 0 ) : 0, 'maker' );
		}
		$p = $uid > 0 ? ( self::for_list()[ $uid ] ?? self::by_name( $uid ) ) : null;
		return null !== $p ? $p + array( 'how' => $how ) : null;
	}

	/** This person by name, where the desk says that nobody has a code; else null. */
	private static function by_name( int $uid ): ?array {
		$desk = self::coded() ? '' : self::part( 'desk', 'without_code' );
		return '' !== $desk ? $desk::without_code( $uid ) : null;
	}

	/** Has anybody in the business a code? Only the desk's own plain no is one: a list that could not be read is not. */
	private static function coded(): bool {
		$desk = self::part( 'desk', 'uses_codes' );
		try {
			return '' === $desk || $desk::uses_codes();
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	/** The desk's For list, by user id. Empty when it could not be read: then nobody can be told to have no salesperson. */
	private static function for_list(): array {
		if ( null === self::$people ) {
			self::$people = array();
			$desk         = self::part( 'desk', 'people_for' );
			try {
				foreach ( '' !== $desk ? (array) $desk::people_for() : array() as $p ) {
					$uid = is_array( $p ) ? (int) ( $p['uid'] ?? 0 ) : 0;
					$ini = is_array( $p ) ? strtoupper( trim( (string) ( $p['initials'] ?? '' ) ) ) : '';
					if ( $uid > 0 && '' !== $ini ) {
						self::$people[ $uid ] = array( 'uid' => $uid, 'name' => (string) ( $p['name'] ?? '' ), 'initials' => $ini, 'paren' => trim( (string) ( $p['paren'] ?? '' ) ) );
					}
				}
			} catch ( \Throwable $e ) {
				self::$people = array();
			}
			if ( ! self::$people && self::coded() ) {
				self::$people_bad = true;
				self::log( 'the For list could not be read (or is empty); nothing is moved for want of a salesperson.' );
			}
		}
		return self::$people;
	}

	private static function people_unreadable(): bool {
		self::for_list();
		return self::$people_bad;
	}

	/** Every code in use: CODE => the user ids that hold it. */
	private static function codes(): array {
		if ( null === self::$codes ) {
			self::$codes = array();
			foreach ( (array) get_users( array( 'meta_key' => 'zdz_user_initials', 'meta_compare' => 'EXISTS', 'fields' => 'ID', 'number' => 500 ) ) as $u ) {
				$uid = (int) ( is_object( $u ) ? ( $u->ID ?? 0 ) : $u );
				$ini = $uid > 0 ? strtoupper( trim( (string) get_user_meta( $uid, 'zdz_user_initials', true ) ) ) : '';
				if ( 1 === preg_match( '/\A[A-Z]' . self::code_length() . '\z/', $ini ) ) {
					self::$codes[ $ini ][] = $uid;
				}
			}
		}
		return self::$codes;
	}

	/**
	 * Whom the business's territory rules would give a document without a salesperson, for the card that asks: { uid, name,
	 * initials } or null. Territories is told the postcode (or the town, where territories are places) and the reference only, and answers administrators only.
	 */
	private static function territory_suggest( array $body ): ?array {
		$key = class_exists( 'ZTER_Area' ) && ZTER_Area::by_place() ? 'city' : 'zip';   // where the business's territories are places
		$at  = is_array( $body['customer'] ?? null ) ? trim( (string) ( $body['customer'][ $key ] ?? '' ) ) : '';
		if ( '' === $at || ! class_exists( 'ZDZ_Capabilities' ) ) {
			return null;
		}
		try {
			if ( ! ZDZ_Capabilities::get( 'territories.preview_route' ) ) {
				return null;
			}
			$a = ZDZ_Capabilities::invoke( 'territories.preview_route', array( 'stubs' => array( array( 'ref' => 'desk', $key => $at, 'reference' => (string) ( $body['reference'] ?? '' ), 'lines' => array() ) ) ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		$r    = is_array( $a['rows'][0] ?? null ) ? $a['rows'][0] : array();
		$ini  = ! empty( $r['change'] ) ? strtoupper( trim( (string) ( $r['initials'] ?? '' ) ) ) : '';
		$hits = array_values( array_filter( self::for_list(), static function ( $p ) use ( $ini ) {
			return '' !== $ini && $ini === $p['initials'];
		} ) );
		return 1 === count( $hits ) ? array( 'uid' => $hits[0]['uid'], 'name' => $hits[0]['name'], 'initials' => $ini ) : null;
	}

	/* ─────────────────────────── its lines and notes ─────────────────────────── */

	/** One value of the business's document conventions. */
	private static function convention( string $path, $else ) {
		return class_exists( 'ZDZ_Doc_Conventions' ) ? ZDZ_Doc_Conventions::get( $path, $else ) : $else;
	}

	/**
	 * The document as it goes: { lines [ { name, description, quantity, unit_price, and the tax on it } ], notes, tail (the last lines of the
	 * notes, for the preview), location (the location line, '' when there is none), added (that line was added), mixed (it
	 * names somebody else and could not be corrected), shared (two people have this code), desk_lines (its lines with the
	 * closing line, in the desk's shape) }.
	 */
	private static function outgoing( array $body, ?array $sp, string $num, array $customer, string $kind ): array {
		$desk  = array_values( array_filter( (array) ( $body['lines'] ?? array() ), 'is_array' ) );
		$typed = (string) ( $body['notes'] ?? '' );
		if ( self::of_estimates( $body ) ) {
			return self::as_estimates_wrote( $body, $desk, $num );
		}
		$paper = in_array( $kind, array( 'estimate', 'invoice' ), true ) ? self::part( 'paper' ) : '';
		$shown = $desk;
		if ( '' !== $paper ) {
			$shown = $paper::tax_line( $desk );
			$typed = $paper::warranty( $typed, $desk );
		}
		$out          = array( 'lines' => self::lines( $shown ), 'location' => '', 'added' => false, 'mixed' => false, 'shared' => false, 'desk_lines' => $shown );
		$sp           = '' !== (string) ( $sp['initials'] ?? '' ) ? $sp : null;   // without a code there is nobody to name on it
		$name         = null !== $sp ? self::location_name() : '';
		if ( '' !== $name ) {
			$out = self::with_location( $out, $name, $sp, $customer['city'] );
		}
		$n = self::notes_out( $typed, $sp, $num );
		if ( null !== $sp && ! self::names_only( $out['lines'], $n['notes'], $sp, '' !== $name ) ) {
			list( $out['lines'], $n ) = self::corrected( $out['lines'], $typed, $sp, $num );
			$out['mixed']             = ! self::names_only( $out['lines'], $n['notes'], $sp, '' !== $name );
			$out['shared']            = $out['mixed'] && count( self::codes()[ $sp['initials'] ] ?? array() ) > 1;
		}
		return $out + $n;
	}

	/** The desk's lines in the shape the billing system takes. */
	private static function lines( array $lines ): array {
		$out = array();
		foreach ( $lines as $l ) {
			if ( is_array( $l ) ) {
				$out[] = array(
					'name'        => (string) ( $l['name'] ?? '' ),
					'description' => (string) ( $l['description'] ?? '' ),
					'quantity'    => (string) ( $l['qty'] ?? '1' ),
					'unit_price'  => number_format( (int) ( $l['rate_cents'] ?? 0 ) / 100, 2, '.', '' ),
				) + ( class_exists( 'ZEST_Tax' ) ? ZEST_Tax::marks( $l ) : array() );
			}
		}
		return $out;
	}

	/** Those lines as Estimates keeps them on its row. */
	private static function items_of( array $lines ): array {
		return array_map( static function ( $l ) {
			return array( 'description' => $l['name'], 'sub_description' => $l['description'], 'quantity' => is_numeric( $l['quantity'] ) ? $l['quantity'] + 0 : 1, 'unit_price' => $l['unit_price'] ) + ( class_exists( 'ZEST_Tax' ) ? ZEST_Tax::marks( $l ) : array() );
		}, array_values( $lines ) );
	}

	/** Gate and lockbox codes cut, as from everything that leaves the site. It throws when that cannot be told. */
	private static function cut_codes( string $s ): string {
		$seal = self::part( 'seal', 'cut' );
		return '' !== $seal ? (string) $seal::cut( $s ) : $s;
	}

	/** What this business calls the line that says where a job is and whose it is, or '' when it writes none. */
	private static function location_name(): string {
		foreach ( (array) self::convention( 'estimate.leading', array() ) as $spec ) {
			$name = is_array( $spec ) ? trim( (string) ( $spec['description'] ?? '' ) ) : '';
			if ( '' !== $name && ( 'location' === ( $spec['id'] ?? '' ) || 1 === preg_match( '/\blocation\b/i', $name ) ) ) {
				return $name;
			}
		}
		return '';
	}

	/** Is this the location line, by its name, as Estimates reads one? $exact: its name is nothing but that. */
	private static function is_location( array $l, bool $exact = false ): bool {
		return 1 === preg_match( $exact ? '/\A\s*(?:property\s+)?location\s*\z/i' : '/\A\s*(?:property\s+)?location\b/i', (string) $l['name'] );
	}

	/** The document's first line is the location line, with this salesperson's code and nobody else's: corrected, or added. */
	private static function with_location( array $out, string $name, array $sp, string $city ): array {
		$std   = '' !== $city && class_exists( 'ZDZ_Doc_Conventions' ) ? ZDZ_Doc_Conventions::build_location_line( $city, array( $sp['initials'] ) ) : self::code_group( $sp );
		$first = $out['lines'][0] ?? null;
		$ours  = null !== $first && ( self::is_location( $first, true ) || 0 === strcasecmp( trim( $first['name'] ), $name ) );
		if ( null !== $first && ! $ours && self::is_location( $first ) && abs( (float) $first['unit_price'] ) < 0.005 ) {
			// "Location - Springfield (AB)", all in the name: its words go where the billing system and Estimates look for them.
			if ( '' === trim( $first['description'] ) ) {
				$out['lines'][0]['description'] = trim( (string) preg_replace( '/\A\s*(?:property\s+)?location\b\s*(?:[-:\x{2013}\x{2014}]\s*)?/iu', '', $first['name'] ) );
			}
			$out['lines'][0]['name'] = $name;
			$ours                    = true;
		}
		if ( $ours ) {
			$out['lines'][0]['description'] = self::location_words( $out['lines'][0]['description'], $sp, $std, true );
		} else {
			$out['added'] = true;
			array_unshift( $out['lines'], array( 'name' => $name, 'description' => $std, 'quantity' => '1', 'unit_price' => '0.00' ) );
		}
		$out['location'] = $out['lines'][0]['description'];
		return $out;
	}

	/** The brackets this business writes round a code: [ open, close ]. */
	private static function brackets(): array {
		$open  = (string) self::convention( 'initials.open', '(' );
		$close = (string) self::convention( 'initials.close', ')' );
		return '' !== $open && '' !== $close ? array( $open, $close ) : array( '(', ')' );
	}

	/** How long its codes are, as a pattern's count. */
	private static function code_length(): string {
		$min = max( 1, (int) self::convention( 'initials.token_len.min', 2 ) );
		return '{' . $min . ',' . max( $min, (int) self::convention( 'initials.token_len.max', 4 ) ) . '}';
	}

	/** A group of codes on a line: "(AB)", "( ab )", "(AB & CD)", "(AB/CD)", "(AB, CD)", "(AB and CD)". */
	private static function code_groups(): string {
		list( $open, $close ) = array_map( static function ( $b ) {
			return preg_quote( $b, '/' );
		}, self::brackets() );
		$code = '[A-Za-z]' . self::code_length();
		return '/' . $open . '\s*(' . $code . '(?:\s*(?:\/|&|,|\+|\band\b)\s*' . $code . ')*)\s*' . $close . '/i';
	}

	/** "(AB)", with the business's own brackets. */
	private static function code_group( array $sp ): string {
		return class_exists( 'ZDZ_Doc_Conventions' ) ? ZDZ_Doc_Conventions::format_initials( array( $sp['initials'] ) ) : '(' . $sp['initials'] . ')';
	}

	/**
	 * A location line's words with this salesperson's code in place of any other person's. $add: a line without a code gets
	 * it at its end. What does not read as only this person's in the end becomes $std.
	 */
	private static function location_words( string $d, array $sp, string $std, bool $add ): string {
		if ( '' === trim( $d ) ) {
			return $add ? $std : $d;
		}
		$group = self::code_group( $sp );
		$known = self::codes();
		$found = false;
		$out   = (string) preg_replace_callback( self::code_groups(), static function ( $m ) use ( $known, $sp, $group, &$found ) {
			foreach ( (array) preg_split( '/\s*(?:\/|&|,|\+|\bAND\b)\s*/', strtoupper( $m[1] ) ) as $code ) {
				if ( '' !== $code && ( $code === $sp['initials'] || isset( $known[ $code ] ) ) ) {
					$again = $found;
					$found = true;
					return $again ? '' : $group;   // one code, once
				}
			}
			return $m[0];
		}, $d );
		if ( ! $found && ! $add ) {
			return $d;
		}
		$out  = trim( (string) preg_replace( '/[ \t]{2,}/', ' ', $found ? $out : rtrim( $d ) . ' - ' . $group ) );
		$fits = static function ( string $words ) use ( $sp ): bool {
			return self::names_only( array( array( 'name' => 'Location', 'description' => $words, 'quantity' => '1', 'unit_price' => '0.00' ) ), '', $sp, true );
		};
		if ( $fits( $out ) ) {
			return $out;
		}
		// A bracket before the code ("(rear gate) - (AB)") would be read as the code: its words stay, its brackets go.
		$words = trim( (string) preg_replace( array( '/[()\[\]]+/', '/\s{2,}/' ), array( ' ', ' ' ), str_replace( array_merge( array( $group ), self::brackets() ), ' ', $out ) ), " \t-" );
		$out   = '' !== $words ? $words . ' - ' . $group : $group;
		return $fits( $out ) ? $out : $std;
	}

	/**
	 * Does the document name this salesperson and nobody else, as Estimates reads one? $must: this business writes the code
	 * on its documents, so it has to be there, and to be this one person's alone. Else it may name nobody.
	 */
	private static function names_only( array $lines, string $notes, array $sp, bool $must ): bool {
		$who = self::part( 'who', 'for_row' );
		if ( '' === $who ) {
			return true;
		}
		try {
			$named = array_values( (array) ( $who::for_row( array( 'items_json' => (string) wp_json_encode( self::items_of( $lines ) ), 'notes' => $notes, 'created_by' => 0 ) )['salesperson_initials'] ?? array() ) );
		} catch ( \Throwable $e ) {
			return false;
		}
		$map  = self::codes();
		$own  = array( (int) $sp['uid'] ) === array_map( 'intval', $map[ $sp['initials'] ] ?? array() );
		if ( $must ) {
			return array( $sp['initials'] ) === $named && $own;
		}
		foreach ( $named as $code ) {
			if ( $code === $sp['initials'] ? ! $own : isset( $map[ $code ] ) ) {
				return false;
			}
		}
		return true;
	}

	/** The same lines and notes with other people's codes taken out of the places Estimates reads: [ lines, notes_out() ]. */
	private static function corrected( array $lines, string $notes, array $sp, string $num ): array {
		foreach ( $lines as $i => $l ) {
			if ( ! self::is_location( $l ) ) {
				continue;
			}
			$at               = '' !== trim( $l['description'] ) ? 'description' : 'name';
			$lines[ $i ][ $at ] = self::location_words( $l[ $at ], $sp, $l[ $at ], false );
			break;   // only the first one is read
		}
		$kept = array_filter( (array) preg_split( '/\r\n|\r|\n/', $notes ), static function ( $line ) {
			return ! self::is_provenance( (string) $line );
		} );
		return array( $lines, self::notes_out( implode( "\n", $kept ), $sp, $num ) );
	}

	/** "Prepared by: ..." as this business words it. */
	private static function is_provenance( string $line ): bool {
		return class_exists( 'ZDZ_Doc_Conventions' ) && ZDZ_Doc_Conventions::is_provenance_line( $line );
	}

	/**
	 * The notes, ending in the desk's own number ("Earlier number: ...", as the business words it; '' writes none) and the
	 * salesperson's line when the business writes one. One that is there already is kept, once. { notes, tail }.
	 */
	private static function notes_out( string $notes, ?array $sp, string $num ): array {
		$earlier = trim( str_replace( '{number}', $num, self::earlier_words() ) );
		$mine    = null !== $sp && class_exists( 'ZDZ_Doc_Conventions' ) ? ZDZ_Doc_Conventions::provenance_line( $sp['initials'], $sp['paren'] ) : '';
		$bare    = $earlier;
		$signed  = array_filter( (array) preg_split( '/\r\n|\r|\n/', $notes ), static function ( $line ) {
			return self::is_provenance( trim( (string) $line ) );
		} );
		if ( '' !== $earlier && null !== $sp && '' === $mine && ! $signed && '' === self::location_name() ) {
			$earlier .= ' ' . self::code_group( $sp );
		}
		$out     = array();
		$at      = null;
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $notes ) as $line ) {
			$t = trim( (string) $line );
			if ( self::is_provenance( $t ) ) {
				if ( null !== $at ) {
					continue;
				}
				$at = count( $out );
			} elseif ( '' !== $earlier && ( 0 === strcasecmp( $t, $earlier ) || 0 === strcasecmp( $t, $bare ) ) ) {
				continue;
			}
			$out[] = $line;
		}
		if ( null !== $at ) {
			$tail = array_filter( array( $earlier, trim( $out[ $at ] ) ), 'strlen' );
			array_splice( $out, $at, 0, '' !== $earlier ? array( $earlier ) : array() );
		} else {
			while ( $out && '' === trim( (string) end( $out ) ) ) {
				array_pop( $out );
			}
			$tail = array_filter( array( $earlier, $mine ), 'strlen' );
			$out  = array_merge( $out, $tail );
		}
		return array( 'notes' => trim( (string) preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $out ) ) ), 'tail' => implode( "\n", $tail ) );
	}

	/** "Earlier number: {number}", as this business words it; '' when it writes none. */
	private static function earlier_words(): string {
		$own = self::convention( 'estimate.earlier_number_line', null );
		return is_string( $own ) ? $own : __( 'Earlier number: {number}', 'zorderz' );
	}

	/**
	 * Did the line write this line of a document's notes itself (the desk's own number, as the business words it now or as
	 * it is by default)? Whoever compares a document with what its customer approved leaves it out.
	 */
	public static function is_own_note_line( string $line ): bool {
		$line = trim( $line );
		$no   = trim( self::TEMP, '/' );
		$no   = str_replace( array( '\A', '\z' ), '', $no );
		foreach ( array_unique( array( trim( self::earlier_words() ), __( 'Earlier number: {number}', 'zorderz' ) ) ) as $words ) {
			if ( '' !== $words && 1 === preg_match( '/\A' . str_replace( preg_quote( '{number}', '/' ), $no, preg_quote( $words, '/' ) ) . '(?:\s*' . substr( self::code_groups(), 1, -2 ) . ')?\z/iu', $line ) ) {
				return true;
			}
		}
		return false;
	}

	/** Why a document that names somebody else waits for a person. */
	private static function mixed_words( array $out, array $sp ): string {
		return $out['shared']
			/* translators: %s: initials */
			? 'initials_shared: ' . sprintf( __( 'two people have the initials %s. Give one of them different initials in their profile, then Send again.', 'zorderz' ), $sp['initials'] )
			: 'salesperson_mixed: ' . __( 'the document names more than one salesperson and could not be corrected.', 'zorderz' ) . ' ' . self::words( 'HAND' );
	}

	/* ─────────────────────────── its customer's fields ─────────────────────────── */

	/** The customer as typed on the desk, in one shape; every value text, trimmed. */
	private static function customer( array $c ): array {
		$s = static function ( string $k ) use ( $c ): string {
			return is_scalar( $c[ $k ] ?? null ) ? trim( (string) $c[ $k ] ) : '';
		};
		$first   = $s( 'first' );
		$last    = $s( 'last' );
		$company = $s( 'company' );
		if ( '' === $first . $last . $company && '' !== $s( 'name' ) ) {
			$words = (array) preg_split( '/\s+/', $s( 'name' ) );
			$first = (string) array_shift( $words );
			$last  = implode( ' ', $words );
		}
		$name = trim( $first . ' ' . $last );
		$out  = array(
			'first_name' => $first,
			'last_name'  => $last,
			'name'       => '' !== $name ? $name : ( '' !== $company ? $company : $s( 'name' ) ),
			'company'    => $company,
			'email'      => ZEST_FreshBooks::clean_email( $s( 'email' ) ),
			'street'     => implode( ', ', array_filter( array( $s( 'street' ), $s( 'street2' ) ), 'strlen' ) ),
		);
		foreach ( array( 'phone', 'phone_home', 'phone_work', 'fax', 'city', 'state', 'zip', 'country', 'ship_street', 'ship_street2', 'ship_city', 'ship_state', 'ship_zip', 'ship_country', 'tax_no', 'note' ) as $k ) {
			$out[ $k ] = $s( $k );
		}
		return $out;
	}

	private static function phone_like( string $v ): bool {
		$digits = strlen( (string) preg_replace( '/\D/', '', $v ) );
		return $digits >= 7 && $digits <= 15 && 1 === preg_match( '/\A[\d\s().+\-\/]+\z/', $v );
	}

	/** A new customer's fields as ZEST_Desk_Billing::create_client() takes them; empty ones left out but for the usual ones. */
	private static function new_client( array $c ): array {
		$city = class_exists( 'ZEST_Contract_Address' ) ? ZEST_Contract_Address::city( $c['city'], $c['zip'] ) : $c['city'];
		$city = in_array( strtolower( $city ), array( 'unknown', '-' ), true ) ? '' : $city;
		$land = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'locale.country', 'US' ) : 'US';
		$f    = array(
			'fname'      => $c['first_name'],
			'lname'      => $c['last_name'],
			'email'      => $c['email'],
			'mob_phone'  => $c['phone'],
			'p_street'   => self::cut( $c['street'], 200 ),
			// Some businesses also keep the phone on the address's second line, where their field staff look for it.
			'p_street2'  => self::convention( 'estimate.client_phone_second_line', false ) && self::phone_like( $c['phone'] ) ? $c['phone'] : '',
			'p_city'     => $city,
			'p_province' => $c['state'],
			'p_code'     => $c['zip'],
			'p_country'  => '' !== $c['country'] ? $c['country'] : $land,
		);
		try {
			$c['note'] = self::cut_codes( $c['note'] );
		} catch ( \Throwable $e ) {
			$c['note'] = '';   // it could not be checked for gate codes: the customer is made without it
		}
		foreach ( array( 'organization' => 'company', 'home_phone' => 'phone_home', 'bus_phone' => 'phone_work', 'fax' => 'fax', 'vat_number' => 'tax_no', 's_street' => 'ship_street', 's_street2' => 'ship_street2', 's_city' => 'ship_city', 's_province' => 'ship_state', 's_code' => 'ship_zip', 's_country' => 'ship_country', 'note' => 'note' ) as $there => $here ) {
			if ( '' !== $c[ $here ] ) {
				$f[ $there ] = $c[ $here ];
			}
		}
		return $f;
	}

	private static function cut( string $s, int $n ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $n, 'UTF-8' ) : substr( $s, 0, $n );
	}

	/** A desk document's customer as the CRM lead worker takes one: { first_name, last_name, street, city, state, zip, phone, email }. */
	public static function lead_customer( array $body ): array {
		$c    = self::customer( (array) ( $body['customer'] ?? array() ) );
		$none = '' === $c['first_name'] . $c['last_name'];
		return array(
			'first_name' => $none ? $c['name'] : $c['first_name'],
			'last_name'  => $c['last_name'],
			'street'     => $c['street'],
			'city'       => $c['city'],
			'state'      => $c['state'],
			'zip'        => $c['zip'],
			'phone'      => '' !== $c['phone'] ? $c['phone'] : ( '' !== $c['phone_home'] ? $c['phone_home'] : $c['phone_work'] ),
			'email'      => $c['email'],
		);
	}

	/* ─────────────────────────── what will be sent ─────────────────────────── */

	/**
	 * What a waiting document will go with, for "What will be sent": worked out as the line itself does it, from this site
	 * and the store only (the billing system is not asked). `problems` holds codes: what would keep it from going, or what a
	 * person should look at first.
	 */
	public static function plan_for( array $row, array $body ): array {
		$id   = (string) ( $row['id'] ?? '' );
		$kind = (string) ( $row['kind'] ?? '' );
		$num  = (string) ( $row['number'] ?? '' );
		if ( self::is_linked( $num, $body ) ) {
			return self::linked_plan( $row, $body );
		}
		$known    = self::is_desk( $kind, $num );
		$sp       = self::salesperson( $body, $row );
		$customer = self::customer( (array) ( $body['customer'] ?? array() ) );
		$out      = self::outgoing( $body, $sp, $num, $customer, $kind );
		$src      = 'invoice' === $kind ? self::source( $row, $body, $customer ) : self::no_source();
		$problems = array();
		if ( ! $known ) {
			$problems[] = 'not_a_desk_document';
		}
		if ( null === $sp && ! self::nobodys( $body ) ) {
			$problems[] = 'no_salesperson';
		}
		if ( $out['mixed'] ) {
			$problems[] = $out['shared'] ? 'initials_shared' : 'salesperson_mixed';
		}
		if ( $known && self::deposit_over( $kind, $num, $body, $src ) ) {
			$problems[] = 'deposit_over';
		}
		$pick = self::picked( $body );
		if ( '' !== $pick ) {
			$client = array( 'how' => 'picked', 'id' => $pick );
			if ( self::picked_email_differs( $pick, $customer['email'] ) ) {
				$problems[] = 'picked_email_differs';
			}
		} elseif ( '' !== $src['client'] ) {
			$client = array( 'how' => 'from_estimate', 'id' => $src['client'] );
		} elseif ( $src['wait'] ) {
			$client = array( 'how' => 'from_estimate' );
		} elseif ( '' !== $customer['email'] ) {
			$client = array( 'how' => 'by_email' );
		} else {
			$client   = array( 'how' => 'none' );
			$problems = self::of_estimates( $body ) ? $problems : array_merge( $problems, array( 'no_email_no_client' ) );   // Estimates takes a customer without one
		}
		$link = array( 'how' => 'none' );
		if ( 'store_down' === $src['state'] || $src['wait'] ) {
			$link = array( 'how' => 'waits' );
			if ( 'estimate_unreadable' === $src['state'] ) {
				$problems[] = 'estimate_unreadable';
			} elseif ( $src['wait'] ) {
				$problems[] = 'estimate_not_sent_yet';
			}
		} elseif ( '' !== $src['link'] && '' !== $src['link_client'] && $src['link_client'] === ( $client['id'] ?? '' ) ) {
			$link = array( 'how' => $src['how'], 'fb_id' => $src['link'] );
		}
		$gate  = self::part( 'gate', 'line_cents' );
		$lines = $out['added'] ? array( array( 'name' => $out['lines'][0]['name'], 'qty' => '1', 'rate_cents' => 0 ) ) : array();
		$total = 0;
		foreach ( $out['desk_lines'] as $l ) {
			$qty     = (string) ( $l['qty'] ?? '1' );
			$rate    = (int) ( $l['rate_cents'] ?? 0 );
			$lines[] = array( 'name' => (string) ( $l['name'] ?? '' ), 'qty' => $qty, 'rate_cents' => $rate );
			$total  += '' !== $gate ? (int) $gate::line_cents( $qty, $rate ) : 0;
		}
		$total += class_exists( 'ZEST_Tax' ) ? ZEST_Tax::added( $out['desk_lines'] ) : 0;
		$ref = trim( (string) ( $body['reference'] ?? '' ) );
		return array(
			'id'                  => $id,
			'kind'                => $kind,
			'number'              => $num,
			'total_cents'         => $lines ? $total : (int) ( $row['total_cents'] ?? 0 ),
			'salesperson'         => null !== $sp ? array_intersect_key( $sp, array_flip( array( 'uid', 'name', 'initials', 'how' ) ) ) : null,
			'salesperson_suggest' => null === $sp ? self::territory_suggest( $body ) : null,
			'location_line'       => $out['location'],
			'notes_tail'          => $out['tail'],
			'po_create'           => $num,
			'po_final'            => self::temp_like( $ref ) ? '' : $ref,
			'client'              => $client,
			'estimate_link'       => $link,
			'lines'               => $lines,
			'payments'            => 'invoice' === $kind ? self::plan_pays( $id, $row ) : array(),
			'problems'            => array_values( array_unique( $problems ) ),
			'customer_new'        => 'by_email' === $client['how'] ? array_filter( self::new_client( $customer ), 'strlen' ) : null,
			'due_offset_days'     => self::due_days( $kind, $body ),
		);
	}

	/** A document that began in the billing system: only its payments and its approval go. */
	private static function linked_plan( array $row, array $body ): array {
		$kind = (string) ( $row['kind'] ?? '' );
		$old  = self::part( 'old' );
		$is   = '' !== $old ? $old::old_of_body( $body ) : null;
		$fno  = null !== $is ? self::bill_no( $is['number'] ?? '' ) : '';
		return array(
			'id'                  => (string) ( $row['id'] ?? '' ),
			'kind'                => $kind,
			'number'              => (string) ( $row['number'] ?? '' ),
			'total_cents'         => (int) ( $row['total_cents'] ?? 0 ),
			'salesperson'         => null,
			'salesperson_suggest' => null,
			'location_line'       => '',
			'notes_tail'          => '',
			'po_create'           => '',
			'po_final'            => '',
			'client'              => array( 'how' => 'none' ),
			'estimate_link'       => array( 'how' => 'none' ),
			'lines'               => array(),
			'payments'            => 'invoice' === $kind ? self::plan_pays( (string) ( $row['id'] ?? '' ), $row ) : array(),
			'problems'            => null === $is ? array( 'linked_mismatch' ) : array(),
			'customer_new'        => null,
			'due_offset_days'     => null,
			'old'                 => null === $is ? null : array( 'kind' => (string) $is['kind'], 'fb_number' => $fno ),
			/* translators: %s: a document number in the billing system */
			'linked_note'         => sprintf( __( 'Already in the billing system as #%s: only its payments and approval go.', 'zorderz' ), '' !== $fno ? $fno : '?' ),
		);
	}

	private static function plan_pays( string $id, array $row ): array {
		$pays = $row['pays'] ?? null;
		if ( ! is_array( $pays ) && '' !== $id ) {
			$g    = self::gate( 'doc.get', array( 'id' => $id ) );
			$pays = ! empty( $g['ok'] ) ? ( $g['result']['pays'] ?? null ) : null;
		}
		$out = array();
		foreach ( is_array( $pays ) ? $pays : array() as $p ) {
			if ( is_array( $p ) && 0 === (int) ( $p['void'] ?? 0 ) ) {
				$way   = self::pay_way( (string) ( $p['method'] ?? '' ) );
				$out[] = array( 'amount_cents' => (int) ( $p['amount_cents'] ?? 0 ), 'date' => (string) ( $p['paid_on'] ?? '' ), 'type' => '' !== $way['billing'] ? $way['billing'] : (string) ( $p['method'] ?? '' ) );
			}
		}
		return $out;
	}

	/** Does the document plainly ask for a deposit over the limit? A warning: it does not keep the document from going. */
	private static function deposit_over( string $kind, string $num, array $body, array $src ): bool {
		$paper = self::part( 'paper', 'findings' );
		if ( '' === $paper ) {
			return false;
		}
		try {
			$job = 'invoice' === $kind && is_array( $src['src_body'] ?? null ) ? max( 0, (int) $paper::job_pretax( 'estimate', $src['src_body'] ) ) : 0;
			$b   = $paper::findings( $kind, $num, $body, $job )['blocking'] ?? array();
			return is_array( $b ) ? count( $b ) > 0 : (int) $b > 0;
		} catch ( \Throwable $e ) {
			self::log( 'the deposit check of ' . $num . ' could not be worked out (' . get_class( $e ) . ').' );
			return false;
		}
	}
}
