<?php
/**
 * Zorderz Prep — one question to the site's own model gateway, inside the time that is left.
 *
 * The gateway client (ZDZ_Core_Poe) owns the address, the key and how each family of model is asked. Two things are
 * Prep's: a read must end inside the host's request wall, so every wait is capped at what is left of the call (the
 * client itself never waits less than fifteen seconds); and a failure is named by one code word from its status, never
 * by the service's own sentence, which can quote what it was sent.
 *
 *   none    no key or no model is set          key     the key was refused (401, 403)
 *   points  the account behind it is empty     busy    a rate limit, or the service is failing (429, 5xx)
 *   slow    no answer in the time given        net     it could not be reached
 *   bad     an answer with nothing in it       http    any other refusal
 *   budget  the month's Ai budget is used up   ledger  the spend could not be read
 *
 * It asks the one model it is told, once: which model reads next is ZPREP_AI's to decide.
 *
 * Loaded when a read needs it (the client must be there first).
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Gateway extends ZDZ_Core_Poe {

	/** @var float unix seconds by which the question under way must be over. */
	private $until = 0.0;

	/** Is there a key to ask with? */
	public static function has_key(): bool {
		return class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_poe_api_key' ) && '' !== trim( (string) ZDZ_Core_Settings::get_poe_api_key() );
	}

	/**
	 * One question, one model, at most $seconds.
	 *
	 * @param array  $messages role and content, already coded.
	 * @param array  $knobs    how hard to think, in any family's words (the client sends each family its own).
	 * @param string $model    the model's name.
	 * @param float  $seconds  the most this may take.
	 * @return array{text:?string,kind:string,model:string,seconds:float,status:int}
	 */
	public function ask( array $messages, array $knobs, string $model, float $seconds ): array {
		$t0          = microtime( true );
		$this->until = $t0 + max( 1.0, $seconds );
		$r           = $this->request( $messages, 0.2, $knobs + array( '_no_failover' => true, '_budget_s' => (int) max( 15, ceil( $seconds ) ), '_caller' => ZPREP_AI::CALLER ), $model );
		$took        = microtime( true ) - $t0;
		if ( is_wp_error( $r ) ) {
			$d = $r->get_error_data();
			$d = is_array( $d ) ? $d : array();
			return array(
				'text'    => null,
				'kind'    => self::kind_of( (string) $r->get_error_code(), (int) ( $d['status'] ?? 0 ), 'zdz_transport' === $r->get_error_code() ? (string) $r->get_error_message() : (string) ( $d['body'] ?? '' ), $took, $seconds ),
				'model'   => (string) ( $d['model'] ?? $model ),
				'seconds' => $took,
				'status'  => (int) ( $d['status'] ?? 0 ),
			);
		}
		$text = (string) ( $r['text'] ?? '' );
		return array(
			'text'    => '' !== trim( $text ) ? $text : null,
			'kind'    => '' !== trim( $text ) ? 'ok' : 'bad',
			'model'   => (string) ( $r['model'] ?? $model ),
			'seconds' => $took,
			'status'  => (int) ( $r['status'] ?? 200 ),
		);
	}

	/** The wait is what is left of the question, whatever the client would allow. */
	protected function post( array $body, int $budget_s = 0 ): array {
		$left = (int) floor( $this->until - microtime( true ) + 0.05 );
		if ( $left < 1 ) {
			return array( 0, '', new WP_Error( 'zprep_no_time', 'timed out' ) );
		}
		return $this->send( $body, $left );
	}

	/** One POST of at most $timeout seconds. Protected so a suite can script the answers. */
	protected function send( array $body, int $timeout ): array {
		return parent::post( $body, $timeout );
	}

	/** A failure's code word (ZDZ_Core_Poe::failure_kind()). */
	public static function kind_of( string $code, int $status, string $words = '', float $took = 0.0, float $allowed = 0.0 ): string {
		return self::failure_kind( $code, $status, $words, $took, $allowed );
	}
}
