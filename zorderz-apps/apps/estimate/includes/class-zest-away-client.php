<?php
/**
 * ZEST_Away_Client - a customer's details, corrected in Estimates while the billing system did not answer, reach their record
 * there afterwards, and the later word stays.
 *
 * On any day a person's correction on an estimate goes on the customer's record in the billing system too
 * (ZEST_Sheet_Customer::save()), and the last press wins because it is the last. After an outage an older press arrives last,
 * so it is asked first whose word is the later one. Name, company, email, phone and address are five questions; for each:
 *
 *   what the record says now                                         then
 *   ---------------------------------------------------------------  -----------------------------------------------------
 *   (somebody corrected it again in this app since)                  the newer one took the waiting one's place: it is told
 *   what was corrected to                                            nothing to write
 *   nothing                                                          written
 *   what it said when the person pressed, or what they corrected     written
 *   what this app itself put there                                   written
 *   the same address, number or name, written another way            left
 *   anything else                                                    left: an administrator is told, once
 *
 * The same when only this one request fails on an ordinary day. An emptied box is never written, and a document typed on the
 * Document desk itself never changes a customer.
 *
 * What waits is kept sealed (option zest_later_c, by the customer's id there): { at, n: tries, f: the unix time an estimate
 * first waited for it, mail: a keyed hash of the email it brings, of: the same of the email the record has, s: sealed { group => { to: box => value, was: box => value,
 * had, mine: marks, at, num } } }. Of what this app wrote only marks (keyed hashes) are kept, 90 days (option
 * zest_away_clients). Nothing here sends anything to a customer.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Away_Client {

	const WAITS = 'zest_later_c';
	const LOG   = 'zest_away_clients';
	const KEEP  = 500;
	const DAYS  = 90;
	/** Seconds one request about a customer may take, and all of them together in one run. */
	const ASK_S = 8;
	const RUN_S = 8;

	/** One question each: a street and its town are one. */
	const GROUPS = array(
		'name'    => array( 'name' ),
		'org'     => array( 'org' ),
		'email'   => array( 'email' ),
		'phone'   => array( 'phone' ),
		'address' => array( 'street', 'city', 'state', 'zip' ),
	);

	/** Seconds that went on customers in this run, and the customers an estimate waits for in it. */
	private static $spent = 0.0;
	private static $held  = array();

	/** Tests, and a new run. */
	public static function flush(): void {
		self::$spent = 0.0;
		self::$held  = array();
	}

	/* ------------------------------------------------------------------ values */

	/** The boxes of a group, as this record of the billing system has them. */
	private static function there( string $g, array $client ): array {
		$out = array();
		foreach ( self::GROUPS[ $g ] as $box ) {
			$out[ $box ] = ZEST_Sheet_Customer::theirs( $client, $box );
		}
		return $out;
	}

	/** A keyed hash of a group's values: '' when it has none. */
	private static function mark( string $g, array $v ): string {
		$v = array_map( static function ( $box ) use ( $v ) {
			return trim( (string) ( $v[ $box ] ?? '' ) );
		}, self::GROUPS[ $g ] );
		return '' === implode( '', $v ) ? '' : substr( hash_hmac( 'sha256', $g . '|' . (string) wp_json_encode( $v ), wp_salt( 'auth' ) ), 0, 16 );
	}

	private static function email_mark( string $email ): string {
		$email = ZEST_FreshBooks::clean_email( $email );
		return '' === $email ? '' : self::mark( 'email', array( 'email' => strtolower( $email ) ) );
	}

	/** The same values, spacing and capitals aside? */
	private static function same( string $g, array $a, array $b ): bool {
		foreach ( self::GROUPS[ $g ] as $box ) {
			if ( ! ZEST_Sheet_Customer::same( $box, (string) ( $a[ $box ] ?? '' ), (string) ( $b[ $box ] ?? '' ) ) ) {
				return false;
			}
		}
		return true;
	}

	/** The same thing written another way: a number with or without its country code, "Street" or "St", a full stop or none. */
	public static function alike( string $g, array $a, array $b ): bool {
		$plain = static function ( string $v ): string {
			$v = preg_replace_callback( '/\b(street|avenue|road|drive|lane|court|boulevard|place|circle|terrace|parkway|highway|apartment|unit|suite|north|south|east|west)\b/', static function ( $m ) {
				return array( 'street' => 'st', 'avenue' => 'ave', 'road' => 'rd', 'drive' => 'dr', 'lane' => 'ln', 'court' => 'ct', 'boulevard' => 'blvd', 'place' => 'pl', 'circle' => 'cir', 'terrace' => 'ter', 'parkway' => 'pkwy', 'highway' => 'hwy', 'apartment' => 'apt', 'unit' => 'apt', 'suite' => 'ste', 'north' => 'n', 'south' => 's', 'east' => 'e', 'west' => 'w' )[ $m[1] ];
			}, mb_strtolower( $v, 'UTF-8' ) );
			return (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', (string) $v );
		};
		if ( 'phone' === $g ) {
			$n = static function ( array $v ): string { return substr( (string) preg_replace( '/\D/', '', (string) ( $v['phone'] ?? '' ) ), -10 ); };
			return '' !== $n( $a ) && $n( $a ) === $n( $b );
		}
		if ( 'address' === $g ) {   // one street and one postcode: how the town and the state are written is no other address
			$z = static function ( array $v ): string { return substr( (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', mb_strtolower( (string) ( $v['zip'] ?? '' ), 'UTF-8' ) ), 0, 5 ); };
			return '' !== $z( $a ) && $z( $a ) === $z( $b ) && $plain( (string) ( $a['street'] ?? '' ) ) === $plain( (string) ( $b['street'] ?? '' ) );
		}
		$box = self::GROUPS[ $g ][0];
		return 'email' !== $g && $plain( (string) ( $a[ $box ] ?? '' ) ) === $plain( (string) ( $b[ $box ] ?? '' ) );
	}

	/* ------------------------------------------------------------------ what waits */

	private static function read( string $option ): array {
		ZEST_Desk_Catchup::fresh_option( $option );
		$a = get_option( $option, array() );
		return is_array( $a ) ? array_filter( $a, 'is_array' ) : array();
	}

	/** Change one customer's entry: $do( entry or null ) gives the new one, null for none. */
	private static function change( string $option, string $cid, callable $do ): void {
		ZEST_Desk_Catchup::locked( 'zest_later_w_lock', static function () use ( $option, $cid, $do ) {
			$all = self::read( $option );
			$new = $do( $all[ $cid ] ?? null );
			unset( $all[ $cid ] );
			if ( null !== $new ) {
				$all[ $cid ] = $new;   // the newest last
			}
			if ( self::LOG === $option ) {
				$old = time() - self::DAYS * 86400;
				$all = array_slice( array_filter( $all, static function ( $e ) use ( $old ) { return (int) ( $e['at'] ?? 0 ) > $old; } ), -self::KEEP, null, true );
			}
			$all ? update_option( $option, $all, false ) : delete_option( $option );
		} );
	}

	/** What waits for this customer: group => { to, was, had, mine, at, num }; null when nothing does. */
	private static function says( ?array $e ): ?array {
		$s = null !== $e ? ZEST_Docs_Gate::unseal( (string) ( $e['s'] ?? '' ) ) : null;
		return $s ? array_intersect_key( $s, self::GROUPS ) : null;
	}

	private static function entry( ?array $was, array $says ): ?array {
		if ( ! $says ) {
			return null;
		}
		$s = ZEST_Docs_Gate::seal( $says );
		return '' === $s ? $was : array( 's' => $s, 'mail' => self::email_mark( (string) ( $says['email']['to']['email'] ?? '' ) ) ) + ( $was ?? array() ) + array( 'at' => time(), 'n' => 0 );
	}

	/** The groups these boxes belong to: group => its boxes with a value. */
	private static function by_group( array $boxes ): array {
		$out = array();
		foreach ( self::GROUPS as $g => $keys ) {
			$in = array_filter( array_intersect_key( $boxes, array_flip( $keys ) ), static function ( $v ) { return '' !== (string) $v; } );
			if ( $in ) {
				$out[ $g ] = $in;
			}
		}
		return $out;
	}

	public static function any(): bool {
		return array() !== self::read( self::WAITS );
	}

	/**
	 * The customer in the billing system this app is about to give this email address; '' when it is nobody. $has: the one whose
	 * record has it, while something else of theirs waits (one whose address itself changes is not found by the old one afterwards).
	 */
	public static function for_email( string $email, bool $has = false ): string {
		$m = self::email_mark( $email );
		foreach ( '' !== $m ? self::read( self::WAITS ) : array() as $cid => $e ) {
			if ( $m === (string) ( $e[ $has ? 'of' : 'mail' ] ?? '' ) && ( ! $has || '' === (string) ( $e['mail'] ?? '' ) ) ) {
				return (string) $cid;
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------ a person corrects a customer */

	/** A customer's record as it is now, or as this site has it with what waits for it when the billing system does not answer; null: it has none such. False: not known. */
	public static function record( string $cid, array $row, int $uid ) {
		if ( ! self::applies( $row, $uid ) || ! ZEST_Away::is_silent( $uid ) ) {
			$c = ZEST_Billing_Doc::client( $cid );
			if ( false !== $c || ! self::applies( $row, $uid ) ) {
				return is_array( $c ) ? self::with_waiting( $cid, $c ) : $c;
			}
		}
		$c = ZEST_Client_Index::kept( $cid );
		if ( ! $c ) {
			return false;
		}
		return self::with_waiting( $cid, $c );
	}

	/** This record of a customer, with the corrections that are still on their way to it. */
	public static function with_waiting( string $cid, array $client ): array {
		foreach ( self::says( self::read( self::WAITS )[ $cid ] ?? null ) ?? array() as $w ) {
			$client = ZEST_Sheet_Customer::fields( (array) $w['to'] ) + $client;
		}
		return $client;
	}

	private static function applies( array $row, int $uid ): bool {
		return class_exists( 'ZEST_Away' ) && ZEST_Away::active( $uid, (string) ( $row['customer_name'] ?? '' ), (string) ( $row['customer_org'] ?? '' ) ) && ZEST_Away::connected()
			&& ! ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::writes_nothing_outside() );
	}

	/**
	 * These boxes of the customer were corrected on this estimate ($row: as it was before): onto their record. '' when this is
	 * not the way (the switch is off), else saved, not_saved (it refused), or later (it did not answer; it follows by itself).
	 * $fields: the same as the record's own fields, for a caller who knows them better than the boxes say (a first name of two words).
	 */
	public static function save( string $cid, array $boxes, array $row, int $uid, array $fields = array() ): string {
		$groups = self::by_group( $boxes );
		if ( ! $groups || ! self::applies( $row, $uid ) ) {
			return '';
		}
		return (string) ZEST_Desk_Catchup::locked( 'zest_later_' . $cid . '_lock', static function () use ( $cid, $boxes, $groups, $row, $uid, $fields ) {
			$silence = ZEST_Away::is_silent( $uid );
			if ( ! $silence ) {
				$got = ZEST_Billing_Doc::put_client_there( $cid, $fields + ZEST_Sheet_Customer::fields( $boxes ), ZEST_Away::ASK_S, $silence );
				if ( null !== $got ) {
					self::forget( $cid, $groups );
					self::wrote( $cid, $groups, $got );
					return 'saved';
				}
				if ( ! $silence ) {
					return 'not_saved';
				}
				ZEST_Away::silent();
			}
			self::keep( $cid, $groups, $row );
			return 'later';
		}, 30 );
	}

	/** Kept until the billing system takes it. A newer word in a group takes the older one's place; what the record had at the first of them stays. */
	private static function keep( string $cid, array $groups, array $row ): void {
		$copy = ZEST_Client_Index::kept( $cid );
		$had  = ZEST_Sheet_Customer::boxes( $row );
		self::change( self::WAITS, $cid, static function ( ?array $e ) use ( $groups, $row, $copy, $had ) {
			$says = self::says( $e ) ?? array();
			foreach ( $groups as $g => $to ) {
				$old        = $says[ $g ] ?? null;
				$says[ $g ] = array(
					'to'   => $to + ( $old['to'] ?? array() ),
					'was'  => $old['was'] ?? array_intersect_key( $had, array_flip( self::GROUPS[ $g ] ) ),
					'had'  => null !== $old ? $old['had'] : ( $copy ? self::mark( $g, self::there( $g, $copy ) ) : null ),
					'mine' => array_slice( array_unique( array_merge( $old['mine'] ?? array(), $copy ? array( self::mark( $g, $to + ( $old['to'] ?? array() ) + self::there( $g, $copy ) ) ) : array() ) ), -6 ),   // (its answer may have been lost)
					'at'   => time(),
					'num'  => (string) ( $row['billing_doc_num'] ?? '' ),
				);
			}
			$new = self::entry( null !== $e ? array( 'n' => 0, 'at' => time() ) + $e : null, $says );
			return null === $new ? null : array( 'of' => self::email_mark( (string) ( $copy['email'] ?? '' ) ) ) + $new;
		} );
		ZEST_Away::soon();
	}

	/** These boxes were said anew, and the billing system has them: what waited of them is out of date. */
	private static function forget( string $cid, array $groups ): void {
		if ( ! isset( self::read( self::WAITS )[ $cid ] ) ) {
			return;
		}
		self::change( self::WAITS, $cid, static function ( ?array $e ) use ( $groups ) {
			$says = self::says( $e ) ?? array();
			foreach ( $groups as $g => $to ) {
				if ( isset( $says[ $g ] ) ) {
					$says[ $g ]['to'] = array_diff_key( (array) $says[ $g ]['to'], $to );
					if ( ! $says[ $g ]['to'] ) {
						unset( $says[ $g ] );
					}
				}
			}
			return self::entry( $e, $says );
		} );
	}

	/** This app wrote these groups, and the record reads so now: in this site's copy too, which may be asked before it is read again. */
	private static function wrote( string $cid, array $groups, array $client ): void {
		$copy = ZEST_Client_Index::kept( $cid );
		if ( $copy ) {
			ZEST_Client_Index::upsert_many( array( array( 'id' => (int) $cid ) + $client + $copy ) );
		}
		self::change( self::LOG, $cid, static function ( ?array $e ) use ( $groups, $client ) {
			$e       = $e ?? array();
			$e['at'] = time();
			foreach ( array_keys( $groups ) as $g ) {
				$e[ $g ] = self::mark( $g, self::there( $g, $client ) );
			}
			return $e;
		} );
	}

	/* ------------------------------------------------------------------ bringing it there */

	/** What of these words is written now, by the table above: { put: box => value, done: groups, left: group => mark of the difference }. */
	private static function plan( array $says, array $client, array $log ): array {
		$out = array( 'put' => array(), 'done' => array(), 'left' => array() );
		foreach ( $says as $g => $w ) {
			$now  = self::there( $g, $client );
			$to   = array_intersect_key( (array) $w['to'], array_flip( self::GROUPS[ $g ] ) );
			$want = $to + $now;
			$m    = self::mark( $g, $now );
			if ( self::same( $g, $want, $now ) ) {
				$out['done'][] = $g;
			} elseif ( '' === $m || in_array( $m, (array) $w['mine'], true ) || $m === ( $log[ $g ] ?? null ) || $m === ( $w['had'] ?? null ) || self::same( $g, (array) $w['was'], $now ) ) {
				$out['put']   += $to;
				$out['done'][] = $g;
			} elseif ( self::alike( $g, $want, $now ) || ( 'phone' === $g && self::has_number( $client, (string) ( $to['phone'] ?? '' ) ) ) ) {
				$out['done'][] = $g;
			} else {
				$out['left'][ $g ] = self::mark( $g, $want ) . $m;
			}
		}
		return $out;
	}

	/** Is this number on the record already, in another of its phone boxes? */
	public static function has_number( array $client, string $phone ): bool {
		$n = static function ( $v ): string { return substr( (string) preg_replace( '/\D/', '', is_scalar( $v ) ? (string) $v : '' ), -10 ); };
		foreach ( array( 'mob_phone', 'bus_phone', 'home_phone', 'p_street2' ) as $k ) {
			if ( '' !== $n( $phone ) && $n( $client[ $k ] ?? '' ) === $n( $phone ) ) {
				return true;
			}
		}
		return false;
	}

	/** One customer's details, onto the record: done | quiet (no answer: it stays) | refused. One at a time for each customer. */
	private static function bring( string $cid ): string {
		return (string) ZEST_Desk_Catchup::locked( 'zest_later_' . $cid . '_lock', static function () use ( $cid ) {
			$from = microtime( true );
			try {
				return self::brought( $cid );
			} finally {
				self::$spent += microtime( true ) - $from;
			}
		}, 30, 0.0, true ) ?: 'quiet';
	}

	private static function brought( string $cid ): string {
		$e    = self::read( self::WAITS )[ $cid ] ?? null;
		$says = self::says( $e );
		if ( null === $says ) {
			self::change( self::WAITS, $cid, static function () { return null; } );
			return 'done';
		}
		$silence = false;
		$client  = ZEST_Billing_Doc::client_there( $cid, self::ASK_S, $silence );
		if ( $silence ) {
			return 'quiet';
		}
		if ( null === $client || 1 === (int) ( $client['vis_state'] ?? 0 ) ) {   // deleted there since
			self::change( self::WAITS, $cid, static function () { return null; } );
			return 'done';
		}
		$log = self::read( self::LOG )[ $cid ] ?? array();
		$p   = self::plan( $says, $client, $log );
		$to  = 'done';
		if ( $p['put'] ) {
			$groups = self::by_group( $p['put'] );
			self::change( self::WAITS, $cid, static function ( ?array $e ) use ( $groups, $client ) {   // its answer may be lost: what the record says then is this app's word
				$says = self::says( $e ) ?? array();
				foreach ( $groups as $g => $v ) {
					if ( isset( $says[ $g ] ) ) {
						$says[ $g ]['mine'] = array_slice( array_unique( array_merge( (array) $says[ $g ]['mine'], array( self::mark( $g, $v + self::there( $g, $client ) ) ) ) ), -6 );
					}
				}
				return self::entry( $e, $says );
			} );
			$got = ZEST_Billing_Doc::put_client_there( $cid, ZEST_Sheet_Customer::fields( $p['put'] ), self::ASK_S, $silence );
			if ( $silence ) {
				return 'quiet';
			}
			if ( null === $got ) {
				self::tell( $cid, $says, array_keys( $groups ), 'refused' );
				$to = 'refused';
			} else {
				self::wrote( $cid, $groups, $got );
			}
		}
		$new = array_filter( $p['left'], static function ( $mark, $g ) use ( $log ) {
			return ( $log[ 'told_' . $g ] ?? null ) !== $mark;
		}, ARRAY_FILTER_USE_BOTH );
		if ( $new ) {
			self::tell( $cid, $says, array_keys( $new ), 'left' );
			self::change( self::LOG, $cid, static function ( ?array $e ) use ( $new ) {
				$e = array( 'at' => time() ) + ( $e ?? array() );
				foreach ( $new as $g => $mark ) {
					$e[ 'told_' . $g ] = $mark;
				}
				return $e;
			} );
		}
		self::change( self::WAITS, $cid, static function ( ?array $e ) use ( $says ) {   // a word said while this went on stays
			$now = self::says( $e ) ?? array();
			foreach ( $says as $g => $w ) {
				if ( isset( $now[ $g ] ) && $now[ $g ]['to'] === $w['to'] && $now[ $g ]['at'] === $w['at'] ) {
					unset( $now[ $g ] );
				}
			}
			return self::entry( $e, $now );
		} );
		return $to;
	}

	/** What waits, within $until (unix time with fractions): the longest untouched first. Two that do not answer end it. */
	public static function run( float $until ): void {
		$quiet = 0;
		foreach ( array_keys( self::read( self::WAITS ) ) as $cid ) {
			if ( microtime( true ) >= $until || self::$spent >= self::RUN_S ) {
				return;
			}
			$cid = (string) $cid;
			$e   = self::read( self::WAITS )[ $cid ] ?? null;
			if ( null === $e ) {
				continue;
			}
			if ( (int) ( $e['at'] ?? 0 ) < time() - ZEST_Later::DAYS * 86400 || (int) ( $e['n'] ?? 0 ) >= ZEST_Later::TRIES ) {
				$says = self::says( $e ) ?? array();
				self::change( self::WAITS, $cid, static function () { return null; } );
				self::tell( $cid, $says, array_keys( $says ), 'late' );
				continue;
			}
			if ( 'quiet' === self::bring( $cid ) ) {
				self::later( $cid );
				if ( ++$quiet > 1 ) {
					return;
				}
			}
		}
	}

	/** Tried in vain: to the end of the line. */
	private static function later( string $cid ): void {
		self::change( self::WAITS, $cid, static function ( ?array $e ) {
			return null === $e ? null : array( 'n' => (int) ( $e['n'] ?? 0 ) + 1 ) + $e;
		} );
	}

	/**
	 * A new estimate is about to be made in the billing system for this customer ('' when only the email is known): their
	 * details go first, so that its paper carries them. true: go on. false: it waits for the next run, once; the same
	 * customer's others wait with it, and everybody else's go on.
	 */
	public static function first( string $cid, string $email ): bool {
		$cid = '' !== $cid ? $cid : ( self::for_email( $email ) ?: self::for_email( $email, true ) );
		$e   = '' !== $cid ? ( self::read( self::WAITS )[ $cid ] ?? null ) : null;
		if ( null === $e ) {
			return true;
		}
		if ( isset( self::$held[ $cid ] ) ) {
			return false;
		}
		if ( self::$spent < self::RUN_S ) {
			if ( 'quiet' !== self::bring( $cid ) ) {
				return true;
			}
			self::later( $cid );
		}
		if ( ! empty( $e['f'] ) ) {
			return true;   // it waited already: the estimate goes in, and the details follow
		}
		self::$held[ $cid ] = true;
		self::change( self::WAITS, $cid, static function ( ?array $e ) {
			return null === $e ? null : array( 'f' => time() ) + $e;
		} );
		return false;
	}

	/** An administrator decides. No name and no address in it. */
	private static function tell( string $cid, array $says, array $groups, string $what ): void {
		if ( ! $groups ) {
			return;
		}
		$words = array( 'name' => __( 'name', 'zorderz' ), 'org' => __( 'company', 'zorderz' ), 'email' => __( 'email address', 'zorderz' ), 'phone' => __( 'phone number', 'zorderz' ), 'address' => __( 'address', 'zorderz' ) );
		$list  = implode( ', ', array_intersect_key( $words, array_flip( $groups ) ) );
		$num   = (string) ( $says[ $groups[0] ]['num'] ?? '' );
		if ( 'left' === $what ) {
			/* translators: 1: an estimate's number, 2: what of the customer, such as "phone number, address" */
			$say = sprintf( __( 'The customer of estimate #%1$s was corrected here (%2$s) while the billing system did not answer, and its record says something else by now. That may be newer, so it was left. Check which is right.', 'zorderz' ), $num, $list );
		} elseif ( 'refused' === $what ) {
			/* translators: 1: an estimate's number, 2: what of the customer, such as "phone number, address" */
			$say = sprintf( __( 'The billing system refused the corrected details of the customer of estimate #%1$s (%2$s). They are on the estimate; its record still has the old ones.', 'zorderz' ), $num, $list );
		} else {
			/* translators: 1: an estimate's number, 2: what of the customer, such as "phone number, address" */
			$say = sprintf( __( 'The corrected details of the customer of estimate #%1$s (%2$s) never got to the billing system. They are on the estimate; its record still has the old ones.', 'zorderz' ), $num, $list );
		}
		ZEST_Away::tell( 'customer_' . $what, $num, $cid, __( 'A customer to check', 'zorderz' ), $say );
	}
}
