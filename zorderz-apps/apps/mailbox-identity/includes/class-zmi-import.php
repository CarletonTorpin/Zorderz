<?php
/**
 * ZMI_Import: many people's mailbox identities at once, from a pasted list.
 *
 * One person per line, separated by "|" (blank lines and lines starting with # are skipped):
 *   Display Name | primary@example.com | other@example.com, another@example.com
 *
 * Each line is matched to an account on this site: by any of its addresses first, else by a display name that exactly
 * one account has. A line that matches nobody, or more than one, is reported and never guessed. The preview writes
 * nothing; the import writes the matched lines only.
 *
 * The business's shared mailboxes are not people and are listed in their own box.
 *
 * @package Zorderz\Mailbox_Identity
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZMI_Import {

	/** What the list's box shows until something is saved: how to write a line, in comment lines the parser skips. */
	public static function default_roster(): string {
		return <<<TXT
# Display Name | primary mailbox | other addresses
# One person per line. A line is matched by its addresses first, then by an exact
# display name that only one account has. Shared mailboxes go in their own box above.
TXT;
	}

	/** Parse roster text → rows [{name, primary, aliases[]}]. PURE. */
	public static function parse( string $text ): array {
		$rows = array();
		foreach ( preg_split( '/\r?\n/', $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line || '#' === $line[0] ) {
				continue;
			}
			$p       = array_map( 'trim', explode( '|', $line ) );
			$name    = $p[0] ?? '';
			$primary = ZDZ_Mailbox_Identity::normalize( $p[1] ?? '' );
			$aliases = array();
			if ( isset( $p[2] ) && '' !== trim( $p[2] ) ) {
				foreach ( preg_split( '/[\s,]+/', $p[2] ) as $a ) {
					$a = ZDZ_Mailbox_Identity::normalize( $a );
					if ( '' !== $a ) {
						$aliases[] = $a;
					}
				}
			}
			if ( '' === $primary && '' === $name ) {
				continue;
			}
			$rows[] = array( 'name' => $name, 'primary' => $primary, 'aliases' => array_values( array_unique( $aliases ) ) );
		}
		return $rows;
	}

	/**
	 * Find the WP user for a roster row. Returns [uid, by]. uid 0 = no confident match.
	 * by ∈ { email:<addr>, name, no-match, ambiguous-name }.
	 */
	public static function find_user( array $row ): array {
		foreach ( array_merge( array( $row['primary'] ), (array) $row['aliases'] ) as $addr ) {
			if ( '' === $addr ) {
				continue;
			}
			$u = get_user_by( 'email', $addr );
			if ( $u instanceof WP_User ) {
				return array( 'uid' => (int) $u->ID, 'by' => 'email:' . $addr );
			}
		}
		$name = mb_strtolower( trim( (string) $row['name'] ) );
		if ( '' !== $name ) {
			$hits = array();
			foreach ( get_users( array( 'fields' => array( 'ID', 'display_name' ) ) ) as $u ) {
				if ( mb_strtolower( trim( (string) $u->display_name ) ) === $name ) {
					$hits[] = (int) $u->ID;
				}
			}
			if ( 1 === count( $hits ) ) {
				return array( 'uid' => $hits[0], 'by' => 'name' );
			}
			if ( count( $hits ) > 1 ) {
				return array( 'uid' => 0, 'by' => 'ambiguous-name' );
			}
		}
		return array( 'uid' => 0, 'by' => 'no-match' );
	}

	/** Dry run: rows with their match + what would be written. No DB writes. */
	public static function preview( string $text ): array {
		$out = array();
		foreach ( self::parse( $text ) as $row ) {
			$m    = self::find_user( $row );
			$u    = $m['uid'] ? get_userdata( $m['uid'] ) : null;
			$out[] = array(
				'name'    => $row['name'],
				'primary' => $row['primary'],
				'aliases' => $row['aliases'],
				'uid'     => $m['uid'],
				'by'      => $m['by'],
				'user'    => $u ? ( $u->display_name . ' (' . $u->user_login . ')' ) : '',
			);
		}
		return $out;
	}

	/** Apply: write identities for confidently-matched rows. Returns a summary. */
	public static function apply( string $text ): array {
		$applied = 0;
		$skipped = 0;
		$errors  = array();
		foreach ( self::parse( $text ) as $row ) {
			$m = self::find_user( $row );
			if ( $m['uid'] <= 0 ) {
				$skipped++;
				continue;
			}
			$res = ZMI_Store::save_identity( $m['uid'], $row['primary'], $row['aliases'] );
			if ( is_wp_error( $res ) ) {
				$errors[] = ( '' !== $row['name'] ? $row['name'] : $row['primary'] ) . ': ' . $res->get_error_message();
			} else {
				$applied++;
			}
		}
		return array( 'applied' => $applied, 'skipped' => $skipped, 'errors' => $errors );
	}
}
