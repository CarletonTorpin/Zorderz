<?php
/**
 * ZDZ_Mailbox_Identity: which addresses ARE this person?
 *
 * ZDZ_Party answers "which person?"; this answers "which mailbox, and which other addresses?". An alias, a second
 * domain or a role address that belongs to one person resolves to that person's one account, and a shared mailbox (a
 * support inbox) is known as the business's and never as a person. Other apps read it behind class_exists().
 *
 *   ::mailbox_for_user( int $uid ): string        the primary mailbox ('' when there is none)
 *   ::aliases_for_user( int $uid ): string[]      the person's other addresses (never the primary)
 *   ::addresses_for_user( int $uid ): string[]    mailbox, aliases and the account's email, once each
 *   ::user_for_address( string $addr ): int       the account that owns an address: an exact match on one account, else 0
 *   ::claimed_by( string $addr ): int             whose profile names it, whatever account has it as its own email
 *   ::is_service_address( string $addr ): bool    a registered shared mailbox
 *   ::internal_domains(): string[]                the business's own domains
 *
 * An address two accounts claim answers 0, never one of the two: missing whose mail it is can be put right, showing it
 * to the wrong person cannot.
 *
 * @package Zorderz\Mailbox_Identity
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Mailbox_Identity {

	/** Per-request memo of the reverse address→uid index (built once). */
	private static $index = null;

	/** The same for the addresses that stand on people's profiles alone. */
	private static $named = array();

	// ════════════════════════════════════════════════════════════════
	//  Pure: no WordPress, no database
	// ════════════════════════════════════════════════════════════════

	/** Lowercased, trimmed address. PURE. */
	public static function normalize( string $addr ): string {
		return strtolower( trim( $addr ) );
	}

	/**
	 * Resolve an address against a prebuilt index map. EXACT + ONE only: an address whose
	 * index entry is the ambiguity sentinel (0) returns 0. PURE.
	 *
	 * @param string             $addr
	 * @param array<string,int>  $index  address(normalized) => uid, or => 0 when ambiguous
	 */
	public static function pick( string $addr, array $index ): int {
		$addr = self::normalize( $addr );
		return ( '' !== $addr && isset( $index[ $addr ] ) ) ? (int) $index[ $addr ] : 0;
	}

	/** Dedupe + normalize a list of addresses, dropping empties and (optionally) one primary. PURE. */
	public static function clean_list( array $addrs, string $exclude = '' ): array {
		$exclude = self::normalize( $exclude );
		$out     = array();
		foreach ( $addrs as $a ) {
			$a = self::normalize( (string) $a );
			if ( '' === $a || $a === $exclude || isset( $out[ $a ] ) ) {
				continue;
			}
			$out[ $a ] = true;
		}
		return array_keys( $out );
	}

	// ════════════════════════════════════════════════════════════════
	//  What WordPress holds
	// ════════════════════════════════════════════════════════════════

	/** The person's primary mailbox: their identity's, else the calendar mailbox set for them, else the account's email. */
	public static function mailbox_for_user( int $uid ): string {
		if ( $uid <= 0 ) {
			return '';
		}
		$id = ZMI_Store::identity( $uid );
		if ( '' !== $id['upn'] && is_email( $id['upn'] ) ) {
			return $id['upn'];
		}
		// The one an administrator confirmed for the Scheduler's sync, else the one kept for its settings page.
		foreach ( array( 'zsch_mailbox_ok', 'zsch_mailbox' ) as $key ) {
			$calendar = (string) get_user_meta( $uid, $key, true );
			if ( is_email( $calendar ) ) {
				return self::normalize( $calendar );
			}
		}
		$u = get_userdata( $uid );
		return ( $u && is_email( $u->user_email ) ) ? self::normalize( $u->user_email ) : '';
	}

	/** The person's other addresses (never the primary): their identity's, and their backup sign-in addresses. */
	public static function aliases_for_user( int $uid ): array {
		if ( $uid <= 0 ) {
			return array();
		}
		$id     = ZMI_Store::identity( $uid );
		$signin = get_user_meta( $uid, 'zdz_login_aliases', true );
		$merged = array_merge( (array) $id['aliases'], is_array( $signin ) ? $signin : array() );
		return self::clean_list( $merged, self::mailbox_for_user( $uid ) );
	}

	/** Every address that IS this person: primary ∪ aliases ∪ WP account email. */
	public static function addresses_for_user( int $uid ): array {
		$primary = self::mailbox_for_user( $uid );
		$u       = get_userdata( $uid );
		$acct    = ( $u && is_email( $u->user_email ) ) ? $u->user_email : '';
		$all     = array_merge( array( $primary, $acct ), self::aliases_for_user( $uid ) );
		return self::clean_list( $all );
	}

	/**
	 * The account that owns an address: the account's own email first, then every person's other addresses. An exact
	 * match on one account, else 0. Never a guess.
	 */
	public static function user_for_address( string $addr ): int {
		$addr = self::normalize( $addr );
		if ( '' === $addr || false === strpos( $addr, '@' ) ) {
			return 0;
		}
		$u = get_user_by( 'email', $addr );
		if ( $u instanceof WP_User ) {
			return (int) $u->ID;
		}
		return self::pick( $addr, self::index() );
	}

	/** The person whose profile names an address, as their mailbox or as one that reaches it; 0 for nobody, and for two. */
	public static function claimed_by( string $addr ): int {
		self::index();
		return self::pick( $addr, self::$named );
	}

	/** Is this a registered shared/service mailbox (managed on the settings screen)? */
	public static function is_service_address( string $addr ): bool {
		$addr = self::normalize( $addr );
		foreach ( ZMI_Store::service_mailboxes() as $svc ) {
			if ( self::normalize( (string) ( $svc['address'] ?? '' ) ) === $addr ) {
				return true;
			}
		}
		return false;
	}

	/** The business's own domains: this app's setting, else the Business Profile's app domain, else none. */
	public static function internal_domains(): array {
		return ZMI_Store::internal_domains();
	}

	// ── helpers ─────────────────────────────────────────────────────

	/**
	 * Address => account, over everyone's identity, calendar mailbox and backup sign-in addresses; built once per
	 * request. An address two accounts claim is kept as 0. The accounts' own emails are not in here: user_for_address()
	 * asks WordPress for those first.
	 *
	 * @return array<string,int>
	 */
	private static function index(): array {
		if ( null !== self::$index ) {
			return self::$index;
		}
		$map   = array();
		$claim = static function ( string $addr, int $uid, array &$map ) {
			$addr = self::normalize( $addr );
			if ( '' === $addr || false === strpos( $addr, '@' ) ) {
				return;
			}
			if ( isset( $map[ $addr ] ) && (int) $map[ $addr ] !== $uid ) {
				$map[ $addr ] = 0; // two owners: matches nobody
				return;
			}
			$map[ $addr ] = $uid;
		};

		$users = get_users( array( 'fields' => array( 'ID' ) ) );
		if ( function_exists( 'zdz_people_ready' ) ) {
			zdz_people_ready( $users );
		}
		$named     = array();
		$confirmed = array(); // mailboxes confirmed for the Scheduler's sync: they say whose an address is where nothing else does
		foreach ( $users as $row ) {
			$uid = (int) $row->ID;
			$id  = ZMI_Store::identity( $uid );
			foreach ( array_merge( array( $id['upn'] ), (array) $id['aliases'] ) as $a ) {
				$claim( (string) $a, $uid, $map );
				$claim( (string) $a, $uid, $named );
			}
			$claim( (string) get_user_meta( $uid, 'zsch_mailbox', true ), $uid, $map );
			$signin = get_user_meta( $uid, 'zdz_login_aliases', true );
			if ( is_array( $signin ) ) {
				foreach ( $signin as $a ) {
					$claim( (string) $a, $uid, $map );
				}
			}
			$ok = self::normalize( (string) get_user_meta( $uid, 'zsch_mailbox_ok', true ) );
			if ( '' !== $ok ) {
				$confirmed[ $ok ] = isset( $confirmed[ $ok ] ) ? 0 : $uid;
			}
		}
		self::$named = $named;
		$map        += $confirmed;

		self::$index = $map;
		return self::$index;
	}

	/** Read everyone's addresses again: called after every write. */
	public static function flush_index(): void {
		self::$index = null;
	}
}
