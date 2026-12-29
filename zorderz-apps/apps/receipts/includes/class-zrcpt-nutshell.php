<?php
/**
 * ZRCPT Nutshell: finds a customer's lead in Nutshell for Receipts, and the notes on it about the work done.
 *
 * The credentials are Core's (Zorderz → Credentials). A lead is looked up through Prep's CRM adapter (ZPREP_Crm), so
 * both apps read a lead the same way; without the Prep app there is no lookup.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class ZRCPT_Nutshell {

	/** @var object|null Prep's CRM adapter (ZPREP_Crm) when the Prep app is loaded. */
	private $delegate = null;

	private array $last_trace = [];

	public function __construct() {
		if ( class_exists( 'ZPREP_Crm' ) ) {
			$this->delegate = new ZPREP_Crm();
		}
	}

	/** The Core CRM client, or null when Core is absent or the CRM is not configured. */
	private static function core_client() {
		if ( ! class_exists( 'ZDZ_Core_Nutshell' ) ) {
			return null;
		}
		$ns = new ZDZ_Core_Nutshell();
		return ( method_exists( $ns, 'is_configured' ) && $ns->is_configured() ) ? $ns : null;
	}

	public function is_ready(): bool {
		if ( $this->delegate && method_exists( $this->delegate, 'is_ready' ) ) {
			return (bool) $this->delegate->is_ready();
		}
		return null !== self::core_client();
	}

	public function get_last_trace(): array {
		if ( $this->delegate && method_exists( $this->delegate, 'get_last_trace' ) ) {
			return array_merge( $this->last_trace, (array) $this->delegate->get_last_trace() );
		}
		return $this->last_trace;
	}

	public function find_lead_for_customer( array $customer ): ?array {
		if ( $this->delegate && method_exists( $this->delegate, 'find_lead_for_customer' ) ) {
			return $this->delegate->find_lead_for_customer( $customer );
		}
		$this->last_trace[] = 'CRM lookup unavailable: turn on the Prep app and configure the CRM connection in Zorderz → Credentials.';
		return null;
	}

	/**
	 * The notes on a lead that speak of the work done, the newest first: those that hold one of a few words (filter
	 * `zrcpt_work_note_words`). None is no fault: a receipt is made from the invoice and the photos.
	 *
	 * @param array $lead what find_lead_for_customer() found, with its notes[]
	 * @return array[] { source, content, timestamp }
	 */
	public function find_install_notes_for_lead( array $lead ): array {
		$out   = [];
		$words = array_filter( array_map( 'strtolower', array_map( 'strval', (array) apply_filters( 'zrcpt_work_note_words', [ 'install', 'photos', 'completed', 'on-site' ] ) ) ), 'strlen' );
		foreach ( (array) ( $lead['notes'] ?? [] ) as $note ) {
			$body = '';
			if ( is_array( $note ) ) {
				$body = (string) ( $note['note'] ?? $note['body'] ?? $note['content'] ?? '' );
			} elseif ( is_string( $note ) ) {
				$body = $note;
			}
			if ( $body === '' ) continue;

			$body_lower = strtolower( $body );
			foreach ( $words as $kw ) {
				if ( strpos( $body_lower, $kw ) !== false ) {
					$out[] = [
						'source'    => 'note',
						'content'   => $body,
						'timestamp' => is_array( $note ) ? ( $note['created_time'] ?? $note['createdTime'] ?? '' ) : '',
					];
					break;
				}
			}
		}

		usort( $out, function ( $a, $b ) {
			return strcmp( $b['timestamp'] ?? '', $a['timestamp'] ?? '' );
		} );

		return $out;
	}

	public function test_connection(): array {
		if ( $this->delegate && method_exists( $this->delegate, 'test_connection' ) ) {
			return $this->delegate->test_connection();
		}
		$ok = $this->is_ready();
		return [
			'ok'      => $ok,
			'message' => $ok ? 'CRM credentials found in Zorderz Core.' : '',
			'error'   => $ok ? '' : 'CRM connection not configured: configure it in Zorderz → Credentials.',
			'log'     => [],
		];
	}
}
