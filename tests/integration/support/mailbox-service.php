<?php
/**
 * A mail service for the database tests: one mailbox with folders in memory, spoken to over HTTP as Microsoft Graph is
 * (mailFolders, childFolders, messages, delta, $batch, one message, move). Strict where it matters here: a lasting id is
 * found only by a request that says it means one, and a message keeps it when it moves.
 *
 * @package Zorderz\Tests
 */

final class ZDZ_Test_Mailbox_Service {

	const ROOT = 'https://graph.microsoft.com/v1.0';

	/** @var array<string,array> folder id => { name, known, parent, hidden } */
	public $folders = array();
	/** @var array<string,array> message id => { folder, at, subject, from, to, body, read } */
	public $mail = array();
	/** @var array[] what happened: { seq, folder, id, gone } */
	private $log = array();
	private $seq = 1;
	/** @var string[] "GET /me/…" of every request, without the host and the fields asked for */
	public $asked = array();
	/** @var array[] trouble on purpose: { match, code, retry?, times } */
	public $trouble = array();
	/** Does the list of folders know wellKnownName? */
	public $tells_known = false;
	/** Messages a page. */
	public $page = 25;
	/** @var int|null how many entries a new delta lists before it is stable (null: stable at once) */
	public $long_start = null;

	public function __construct() {
		foreach ( array( 'IN' => array( 'Posteingang', 'inbox' ), 'SE' => array( 'Gesendete Elemente', 'sentitems' ), 'DR' => array( 'Entwürfe', 'drafts' ), 'AR' => array( 'Archiv', 'archive' ), 'JU' => array( 'Junk-E-Mail', 'junkemail' ), 'DE' => array( 'Gelöschte Elemente', 'deleteditems' ), 'OU' => array( 'Postausgang', 'outbox' ) ) as $id => $f ) {
			$this->folder( $id, $f[0], '', $f[1] );
		}
	}

	public function folder( string $id, string $name, string $parent = '', string $known = '' ): void {
		$this->folders[ $id ] = array( 'name' => $name, 'known' => $known, 'parent' => $parent );
	}

	/** Put a message in a folder; its lasting id. */
	public function put( string $folder, string $subject, array $o = array() ): string {
		$id                = $o['id'] ?? 'LASTING-' . $subject . '-' . str_repeat( 'x', 260 ); // longer than the old column
		$this->mail[ $id ] = array( 'folder' => $folder, 'subject' => $subject, 'at' => $o['at'] ?? gmdate( 'Y-m-d\TH:i:s\Z', time() - 3600 ), 'from' => $o['from'] ?? 'sam@example.com', 'to' => $o['to'] ?? 'alex@example.com', 'body' => $o['body'] ?? 'Words of ' . $subject, 'read' => $o['read'] ?? false, 'mid' => $o['mid'] ?? '<' . $subject . '@example.com>' );
		$this->note( $folder, $id, false );
		return $id;
	}

	public function move( string $id, string $to ): void {
		$this->note( $this->mail[ $id ]['folder'], $id, true );
		$this->mail[ $id ]['folder'] = $to;
		$this->note( $to, $id, false );
	}

	public function delete( string $id ): void {
		$this->note( $this->mail[ $id ]['folder'], $id, true );
		unset( $this->mail[ $id ] );
	}

	public function touch( string $id, array $o ): void {
		$this->mail[ $id ] = $o + $this->mail[ $id ];
		$this->note( $this->mail[ $id ]['folder'], $id, false );
	}

	private function note( string $folder, string $id, bool $gone ): void {
		$this->log[] = array( 'seq' => ++$this->seq, 'folder' => $folder, 'id' => $id, 'gone' => $gone );
	}

	/** How many requests whose line holds this. */
	public function count( string $part ): int {
		return count( array_filter( $this->asked, static function ( $l ) use ( $part ) { return false !== strpos( $l, $part ); } ) );
	}

	/** The `pre_http_request` filter. */
	public function answer( $pre, $args, $url ) {
		if ( 0 !== strpos( $url, self::ROOT ) ) {
			return $pre;
		}
		$path = rawurldecode( substr( $url, strlen( self::ROOT ) ) );
		$path = strtr( $path, array( '+' => ' ' ) );
		$line = ( $args['method'] ?? 'GET' ) . ' ' . preg_replace( '/(?<=[?&])\$(select|orderby|top)=[^&]*&?/', '', $path );
		$this->asked[] = $line;
		foreach ( $this->trouble as $i => $t ) {
			if ( false !== strpos( $line, $t['match'] ) && $t['times'] > 0 ) {
				$this->trouble[ $i ]['times']--;
				return $this->say( $t['code'], array( 'error' => array( 'code' => $t['error'] ?? 'Trouble' ) ), isset( $t['retry'] ) ? array( 'retry-after' => (string) $t['retry'] ) : array() );
			}
		}
		$lasting = false !== strpos( (string) ( $args['headers']['Prefer'] ?? '' ), 'ImmutableId' );
		list( $code, $body ) = $this->reply( $args['method'] ?? 'GET', $path, (string) ( $args['body'] ?? '' ), $lasting );
		return $this->say( $code, $body );
	}

	private function say( int $code, array $body, array $headers = array() ): array {
		return array( 'headers' => $headers, 'body' => wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	}

	private function find( string $folder ): string {
		foreach ( $this->folders as $id => $f ) {
			if ( $id === $folder || $f['known'] === strtolower( $folder ) ) {
				return $id;
			}
		}
		return '';
	}

	private function shown( string $id, bool $lasting ): array {
		$m   = $this->mail[ $id ];
		$who = static function ( $a ) { return array( 'emailAddress' => array( 'address' => $a, 'name' => ucfirst( strtok( $a, '@' ) ) . ' Example' ) ); };
		return array( 'id' => $lasting ? $id : md5( $id . $m['folder'] ), 'internetMessageId' => $m['mid'], 'conversationId' => 'C-' . $m['subject'], 'receivedDateTime' => $m['at'], 'sentDateTime' => $m['at'], 'from' => $who( $m['from'] ), 'toRecipients' => array( $who( $m['to'] ) ), 'ccRecipients' => array(), 'subject' => $m['subject'], 'bodyPreview' => $m['body'], 'hasAttachments' => false, 'importance' => 'normal', 'isRead' => $m['read'] );
	}

	private function reply( string $method, string $path, string $body, bool $lasting ): array {
		$none = array( 404, array( 'error' => array( 'code' => 'ErrorItemNotFound' ) ) );
		if ( '/$batch' === $path ) {
			$out = array();
			foreach ( json_decode( $body, true )['requests'] as $r ) {
				$id    = $this->find( (string) preg_replace( '#^/me/mailFolders/([^?]+).*#', '$1', $r['url'] ) );
				$out[] = array( 'id' => $r['id'], 'status' => '' !== $id ? 200 : 404, 'body' => '' !== $id ? array( 'id' => $id ) : array() );
			}
			return array( 200, array( 'responses' => $out ) );
		}
		if ( preg_match( '#^/me/mailFolders(?:/([^/?]+)/childFolders)?\?#', $path, $m ) ) {
			if ( ! $this->tells_known && false !== strpos( $path, 'wellKnownName' ) ) {
				return array( 400, array( 'error' => array( 'code' => 'RequestBroker--ParseUri' ) ) );
			}
			$rows = array();
			foreach ( $this->folders as $id => $f ) {
				if ( $f['parent'] === (string) ( $m[1] ?? '' ) ) {
					$rows[] = array( 'id' => $id, 'displayName' => $f['name'], 'parentFolderId' => '' !== $f['parent'] ? $f['parent'] : 'ROOT', 'childFolderCount' => count( array_filter( $this->folders, static function ( $x ) use ( $id ) { return $x['parent'] === $id; } ) ), 'totalItemCount' => count( array_filter( $this->mail, static function ( $x ) use ( $id ) { return $x['folder'] === $id; } ) ) )
						+ ( $this->tells_known ? array( 'wellKnownName' => $f['known'] ) : array() );
				}
			}
			return array( 200, array( 'value' => $rows ) );
		}
		if ( preg_match( '#^/me/mailFolders/([^/]+)/messages/delta\?(.*)$#', $path, $m ) ) {
			$folder = $this->find( $m[1] );
			if ( '' === $folder ) {
				return $none;
			}
			$at = static function ( string $kind, int $n ) use ( $m ) { return ZDZ_Test_Mailbox_Service::ROOT . '/me/mailFolders/' . rawurlencode( $m[1] ) . '/messages/delta?$' . $kind . '=' . $n; };
			if ( false !== strpos( $m[2], 'deltatoken=latest' ) ) {
				return array( 200, array( 'value' => array() ) + ( null === $this->long_start ? array( '@odata.deltaLink' => $at( 'deltatoken', $this->seq ) ) : array( '@odata.nextLink' => $at( 'skiptoken', $this->long_start ) ) ) );
			}
			if ( preg_match( '/skiptoken=(\d+)/', $m[2], $s ) ) {
				return array( 200, array( 'value' => array() ) + ( (int) $s[1] > 1 ? array( '@odata.nextLink' => $at( 'skiptoken', $s[1] - 1 ) ) : array( '@odata.deltaLink' => $at( 'deltatoken', $this->seq ) ) ) );
			}
			preg_match( '/deltatoken=(\d+)/', $m[2], $s );
			$rows = array();
			foreach ( $this->log as $l ) {
				if ( $l['seq'] > (int) $s[1] && $l['folder'] === $folder ) {
					$here              = isset( $this->mail[ $l['id'] ] ) && $this->mail[ $l['id'] ]['folder'] === $folder;
					$rows[ $l['id'] ] = $here ? $this->shown( $l['id'], $lasting ) : array( 'id' => $lasting ? $l['id'] : md5( $l['id'] . $folder ), '@removed' => array( 'reason' => 'deleted' ) );
				}
			}
			return array( 200, array( 'value' => array_values( $rows ), '@odata.deltaLink' => $at( 'deltatoken', $this->seq ) ) );
		}
		if ( preg_match( '#^/me/mailFolders/([^/]+)/messages\?(.*)$#', $path, $m ) ) {
			$folder = $this->find( $m[1] );
			if ( '' === $folder ) {
				return $none;
			}
			preg_match( '/DateTime ge ([0-9T:Z-]+)/', $m[2], $since );
			$skip = preg_match( '/skip=(\d+)/', $m[2], $s ) ? (int) $s[1] : 0;
			$rows = array_filter( $this->mail, static function ( $x ) use ( $folder, $since ) { return $x['folder'] === $folder && $x['at'] >= $since[1]; } );
			uasort( $rows, static function ( $a, $b ) { return strcmp( $b['at'], $a['at'] ); } );
			$out = array();
			foreach ( array_slice( array_keys( $rows ), $skip, $this->page ) as $id ) {
				$out[] = $this->shown( $id, $lasting );
			}
			return array( 200, array( 'value' => $out ) + ( $skip + $this->page < count( $rows ) ? array( '@odata.nextLink' => self::ROOT . '/me/mailFolders/' . rawurlencode( $m[1] ) . '/messages?$filter=' . rawurlencode( 'receivedDateTime ge ' . $since[1] ) . '&$skip=' . ( $skip + $this->page ) ) : array() ) );
		}
		if ( preg_match( '#^/me/messages/([^/?]+)(/move)?#', $path, $m ) ) {
			$id = '';
			foreach ( $this->mail as $k => $x ) {
				if ( $m[1] === ( $lasting ? $k : md5( $k . $x['folder'] ) ) ) {
					$id = $k;
				}
			}
			if ( '' === $id ) {
				return $none;
			}
			if ( ! empty( $m[2] ) ) {
				$to = $this->find( (string) ( json_decode( $body, true )['destinationId'] ?? '' ) );
				if ( '' === $to ) {
					return $none;
				}
				$this->move( $id, $to );
				return array( 201, $this->shown( $id, $lasting ) + array( 'parentFolderId' => $to ) );
			}
			if ( 'PATCH' === $method ) {
				$this->touch( $id, array( 'read' => ! empty( json_decode( $body, true )['isRead'] ) ) );
				return array( 200, array() );
			}
			return array( 200, array( 'body' => array( 'contentType' => 'text', 'content' => $this->mail[ $id ]['body'] ) ) );
		}
		return array( 400, array( 'error' => array( 'code' => 'BadRequest' ) ) );
	}
}
