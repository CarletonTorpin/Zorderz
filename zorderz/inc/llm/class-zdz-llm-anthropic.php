<?php
/**
 * ZDZ_LLM_Anthropic -- the native Messages API adapter.
 *
 *   POST https://api.anthropic.com/v1/messages with the key from the credentials layer
 *   (ZDZ_Core_Settings::get_credential( 'anthropic_api_key' ): never logged, never printed, never in an answer),
 *   anthropic-version 2023-06-01, and NO anthropic-beta header, ever.
 *   Every body: inference_geo when (and only when) a region is configured, adaptive thinking (its blocks are never
 *   returned as text), output_config.effort, output_config.format when a schema is given (structured outputs), images
 *   and PDF documents as inline base64, cache marks: 1 hour after the system text and on a caller's data block, 5 minutes
 *   on the latest block for a conversation, longest first, at most 4. Web search only as the basic tool, called directly.
 *   Every body passes ZDZ_LLM_Guard before it is sent; a refusal is never "fixed" here.
 *
 * THE WORKSPACE. A key belongs to one workspace of a provider account, and an account's terms go with it. The business
 * names the workspace its key must come from (the credentials row anthropic_workspace_id, or the filter
 * zdz_anthropic_workspace_id). An answer without that anthropic-workspace-id header is not used, and with no workspace
 * named nothing is sent.
 *
 * AN ANSWER READ AS IT IS WRITTEN. send_stream() is the same try with "stream": true, read as server-sent events: the
 * same body, the same guard, the same key and workspace rules (the workspace is checked before one piece of text is
 * passed on). The events are put back together into exactly the answer send() returns, so the router prices, books and
 * checks it the same way. $on_text gets the answer's text so far (thinking never), at most every $emit_every seconds;
 * returning false from it stops the read. Bounded by the call's own deadline and by MAX_STREAM_BYTES. A site that cannot
 * read this way (no cURL, outside requests blocked, or something on the site that answers or refuses them itself, such as
 * the staging guard) gets the whole read, send(), and $on_text is never called.
 *
 * Prices come from the router's configuration (ZDZ_Core_LLM::prices_for()), never from a table in this file.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_LLM_Anthropic implements ZDZ_LLM_Provider {

	const URL       = 'https://api.anthropic.com/v1/messages';
	const VERSION   = '2023-06-01';
	const MAX_MARKS = 4;
	const WEB_USES  = 3;                                // searches one web call may make (priced by the router)
	const MAX_STREAM_BYTES = 16777216;                  // the most one streamed read may send back (the longest answer is well under it)

	private $key_fn;
	private $clock;
	private $ws_fn;

	/** The least real time, in seconds, between two $on_text calls of one streamed read (a suite sets 0). */
	public $emit_every = 0.25;

	/**
	 * @param callable|null $key_fn returns the key (default: the credentials row anthropic_api_key); read per call, kept nowhere
	 * @param callable|null $clock  returns unix seconds (tests swap it)
	 * @param callable|null $ws_fn  returns the workspace id (tests swap it; default workspace())
	 */
	public function __construct( $key_fn = null, $clock = null, $ws_fn = null ) {
		$this->key_fn = $key_fn;
		$this->clock  = $clock;
		$this->ws_fn  = $ws_fn;
	}

	public function name() {
		return 'anthropic';
	}

	public function capabilities() {
		return array( 'images' => true, 'pdf' => 'native', 'cache' => true, 'json_schema' => 'native', 'effort' => true, 'web' => true, 'zdr' => true );
	}

	public function prices( $model ) {
		return class_exists( 'ZDZ_Core_LLM' ) ? ZDZ_Core_LLM::prices_for( (string) $model ) : null;
	}

	private function now() {
		return $this->clock ? (float) call_user_func( $this->clock ) : microtime( true );
	}

	private function key() {
		if ( $this->key_fn ) {
			return (string) call_user_func( $this->key_fn );
		}
		return ( class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_credential' ) )
			? (string) ZDZ_Core_Settings::get_credential( 'anthropic_api_key' )
			: '';
	}

	/** The workspace an answer must come from ('' when none is configured: then nothing is sent). */
	public static function workspace() {
		$ws = ( class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_credential' ) )
			? (string) ZDZ_Core_Settings::get_credential( 'anthropic_workspace_id' )
			: '';
		$ws = function_exists( 'apply_filters' ) ? (string) apply_filters( 'zdz_anthropic_workspace_id', $ws ) : $ws;
		return trim( $ws );
	}

	private function want_workspace() {
		return $this->ws_fn ? trim( (string) call_user_func( $this->ws_fn ) ) : self::workspace();
	}

	/** The headers of every request. No anthropic-beta, ever. */
	public static function headers( $key ) {
		return array(
			'x-api-key'         => $key,
			'anthropic-version' => self::VERSION,
			'content-type'      => 'application/json',
		);
	}

	/* ------------------------------------------------------------------ the body (pure; the suites test it without a network) */

	private static function part( array $p ) {
		switch ( $p['type'] ?? '' ) {
			case 'text':
				return array( 'type' => 'text', 'text' => (string) $p['text'] );
			case 'image':
				return array( 'type' => 'image', 'source' => array( 'type' => 'base64', 'media_type' => (string) $p['media_type'], 'data' => (string) $p['data'] ) );
			case 'pdf':
				return array( 'type' => 'document', 'source' => array( 'type' => 'base64', 'media_type' => 'application/pdf', 'data' => (string) $p['data'] ) );
		}
		return array( 'type' => 'unknown' ); // the guard refuses it
	}

	/**
	 * Neutral request -> Messages API body.
	 *
	 * @param array  $n   the neutral request
	 * @param string $geo the configured region ('' = none: the body carries no inference_geo); null reads the router's
	 */
	public static function body( array $n, $geo = null ) {
		$geo    = null === $geo ? ( class_exists( 'ZDZ_Core_LLM' ) ? (string) ZDZ_Core_LLM::connection()['inference_geo'] : '' ) : (string) $geo;
		$marks  = 0;
		$system = array();
		if ( '' !== (string) ( $n['system_prefix'] ?? '' ) ) {
			// The fixed part first, marked for an hour; what follows it is sent unmarked, so the part that changes per
			// person or per turn does not have to match for the cache to be read.
			$system[] = array( 'type' => 'text', 'text' => (string) $n['system_prefix'], 'cache_control' => array( 'type' => 'ephemeral', 'ttl' => '1h' ) );
			$marks++;
			if ( '' !== (string) ( $n['system_tier'] ?? '' ) ) {
				// The second block, the same for everyone at one permission level, also an hour.
				$system[] = array( 'type' => 'text', 'text' => (string) $n['system_tier'], 'cache_control' => array( 'type' => 'ephemeral', 'ttl' => '1h' ) );
				$marks++;
			}
			if ( '' !== (string) ( $n['system'] ?? '' ) ) {
				$system[] = array( 'type' => 'text', 'text' => (string) $n['system'] );
			}
		} elseif ( '' !== (string) ( $n['system'] ?? '' ) ) {
			$system[] = array( 'type' => 'text', 'text' => (string) $n['system'], 'cache_control' => array( 'type' => 'ephemeral', 'ttl' => '1h' ) );
			$marks++;
		}
		$messages = array();
		foreach ( (array) ( $n['messages'] ?? array() ) as $m ) {
			$content = array();
			foreach ( (array) ( $m['content'] ?? array() ) as $p ) {
				$b = self::part( (array) $p );
				// a caller's long-lived data block: 1 hour, while marks are left for the latest block
				if ( '1h' === ( $p['cache'] ?? null ) && $marks < self::MAX_MARKS - 1 ) {
					$b['cache_control'] = array( 'type' => 'ephemeral', 'ttl' => '1h' );
					$marks++;
				}
				$content[] = $b;
			}
			$messages[] = array( 'role' => 'assistant' === ( $m['role'] ?? '' ) ? 'assistant' : 'user', 'content' => $content );
		}
		if ( ! empty( $n['cache_latest'] ) && $messages && $marks < self::MAX_MARKS ) {
			$li = count( $messages ) - 1;
			$bi = count( $messages[ $li ]['content'] ) - 1;
			if ( $bi >= 0 && ! isset( $messages[ $li ]['content'][ $bi ]['cache_control'] ) ) {
				$messages[ $li ]['content'][ $bi ]['cache_control'] = array( 'type' => 'ephemeral' ); // 5 minutes, after every 1-hour mark
			}
		}
		$body = array(
			'model'         => (string) $n['model'],
			'max_tokens'    => max( 1, (int) ( $n['max_output'] ?? 4000 ) ),
			'messages'      => $messages,
			'thinking'      => array( 'type' => 'adaptive' ),
			'output_config' => array( 'effort' => in_array( $n['effort'] ?? '', ZDZ_LLM_Guard::EFFORTS, true ) ? $n['effort'] : 'medium' ),
		);
		if ( '' !== $geo ) {
			$body['inference_geo'] = $geo;
		}
		if ( $system ) {
			$body['system'] = $system;
		}
		if ( ! empty( $n['json_schema'] ) && is_array( $n['json_schema'] ) ) {
			$body['output_config']['format'] = array( 'type' => 'json_schema', 'schema' => $n['json_schema'] );
		}
		if ( ! empty( $n['web'] ) ) {
			$body['tools'] = array( array( 'type' => ZDZ_LLM_Guard::WEB_SEARCH_OK, 'name' => 'web_search', 'max_uses' => self::WEB_USES, 'allowed_callers' => array( 'direct' ) ) );
		}
		return $body;
	}

	/* ------------------------------------------------------------------ the answer */

	public static function usage( $u ) {
		$u   = is_array( $u ) ? $u : array();
		$w1h = (int) ( $u['cache_creation']['ephemeral_1h_input_tokens'] ?? 0 );
		$all = (int) ( $u['cache_creation_input_tokens'] ?? 0 );
		return array(
			'in'             => (int) ( $u['input_tokens'] ?? 0 ),
			'cache_write_5m' => max( 0, $all - $w1h ),
			'cache_write_1h' => $w1h,
			'cache_read'     => (int) ( $u['cache_read_input_tokens'] ?? 0 ),
			'out'            => (int) ( $u['output_tokens'] ?? 0 ),
			'searches'       => (int) ( $u['server_tool_use']['web_search_requests'] ?? 0 ),
		);
	}

	/**
	 * The readable answer: text blocks joined as they come (a cited answer arrives split at each citation), text after a
	 * search or a tool call separated by a blank line. Thinking blocks are never text. The cited pages, each once.
	 */
	public static function answer( array $content ) {
		$parts = array();
		$run   = '';
		$cites = array();
		foreach ( $content as $b ) {
			if ( ! is_array( $b ) ) {
				continue;
			}
			if ( 'text' === ( $b['type'] ?? '' ) ) {
				$run .= (string) ( $b['text'] ?? '' );
				foreach ( (array) ( $b['citations'] ?? array() ) as $c ) {
					$url = is_array( $c ) ? (string) ( $c['url'] ?? '' ) : '';
					if ( '' !== $url && ! isset( $cites[ $url ] ) && preg_match( '#^https?://#i', $url ) ) {
						$cites[ $url ] = array( 'url' => $url, 'title' => (string) ( $c['title'] ?? $url ) );
					}
				}
			} elseif ( '' !== $run ) {
				$parts[] = trim( $run );
				$run     = '';
			}
		}
		if ( '' !== $run ) {
			$parts[] = trim( $run );
		}
		return array( implode( "\n\n", array_filter( $parts, 'strlen' ) ), array_values( $cites ) );
	}

	/* ------------------------------------------------------------------ one try */

	/**
	 * Everything that is settled before a request leaves, for both ways of reading the answer: the key, the workspace the
	 * answer must name, the body past the guard, and the seconds left.
	 *
	 * @return array{want_ws:string,left:int,args:array}|WP_Error args are wp_remote_post()'s
	 */
	private function prepare( array $neutral, $deadline, $stream = false ) {
		$key = $this->key();
		if ( '' === $key ) {
			return new WP_Error( 'zdz_llm_no_key', __( 'The Ai is not set up yet: an admin enters the Anthropic key in the Zorderz credentials.', 'zorderz' ), array( 'status' => 0, 'kind' => 'auth', 'billed' => false ) );
		}
		$want_ws = $this->want_workspace();
		if ( '' === $want_ws ) {
			return new WP_Error( 'zdz_llm_no_workspace', __( 'The Ai is not set up yet: an admin enters the workspace ID the Anthropic key belongs to in the Zorderz credentials.', 'zorderz' ), array( 'status' => 0, 'kind' => 'auth', 'billed' => false ) );
		}
		$body = self::body( $neutral );
		if ( $stream ) {
			$body['stream'] = true;
		}
		$headers = self::headers( $key );
		$refused = ZDZ_LLM_Guard::check( self::URL, $headers, $body, ! empty( $neutral['web'] ) );
		if ( $refused ) {
			return $refused;
		}
		$left = (int) floor( ZDZ_LLM_Wire::seconds_left( $deadline, $this->now() ) );
		if ( $left < 1 ) {
			return ZDZ_LLM_Wire::error( 'network', 0, false );
		}
		return array(
			'want_ws' => $want_ws,
			'left'    => $left,
			'args'    => array(
				'timeout'     => $left,
				'redirection' => 0,
				'headers'     => $headers,
				'body'        => wp_json_encode( $body ),
			),
		);
	}

	public function send( array $neutral, $deadline ) {
		$ready = $this->prepare( $neutral, $deadline );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$want_ws = $ready['want_ws'];
		$r       = wp_remote_post( self::URL, $ready['args'] );
		unset( $ready );
		if ( is_wp_error( $r ) ) {
			return ZDZ_LLM_Wire::transport_error( $r );
		}
		$status = (int) wp_remote_retrieve_response_code( $r );
		$data   = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		if ( 200 !== $status ) {
			$type  = is_array( $data ) ? (string) ( $data['error']['type'] ?? '' ) : '';
			$retry = (float) wp_remote_retrieve_header( $r, 'retry-after' );
			return ZDZ_LLM_Wire::error( ZDZ_LLM_Wire::classify( $status, $type ), $status, false, null, $retry );
		}
		if ( ! is_array( $data ) || 'message' !== ( $data['type'] ?? 'message' ) || ! isset( $data['content'] ) || ! is_array( $data['content'] ) ) {
			return ZDZ_LLM_Wire::error( 'network', $status, true ); // a 200 cut off mid-body: it ran
		}
		$usage = self::usage( $data['usage'] ?? null );
		$ws    = trim( (string) wp_remote_retrieve_header( $r, 'anthropic-workspace-id' ) );
		if ( '' === $ws || ! hash_equals( $want_ws, $ws ) ) {
			return ZDZ_LLM_Wire::error( 'wrong_workspace', $status, true, $usage );
		}
		$stop = (string) ( $data['stop_reason'] ?? '' );
		if ( 'refusal' === $stop ) {
			return ZDZ_LLM_Wire::error( 'refused', $status, true, $usage );
		}
		list( $text, $cites ) = self::answer( $data['content'] );
		$json = null;
		if ( ! empty( $neutral['json_schema'] ) ) {
			$j    = json_decode( $text, true );
			$json = is_array( $j ) ? $j : null;
		}
		return array(
			'text'      => $text,
			'json'      => $json,
			'citations' => $cites,
			'usage'     => $usage,
			'model'     => (string) ( $data['model'] ?? $neutral['model'] ),
			'http'      => $status,
			'stop'      => $stop,
			'usd'       => null,
		);
	}

	/* ------------------------------------------------------------------ one try, read as it is written */

	/**
	 * One try, read as it arrives. The same answer as send(), or the same kinds of failure, plus 'cancelled' when $on_text
	 * returned false (the read stopped; the call ran, so it is billed).
	 *
	 * @param callable $on_text fn( string $text_so_far ): bool|null -- false stops the read
	 */
	public function send_stream( array $neutral, $deadline, callable $on_text ) {
		$ready = $this->prepare( $neutral, $deadline, true );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		if ( ! $this->can_stream( $ready['args'] ) ) {
			unset( $ready );
			return $this->send( $neutral, $deadline );
		}

		$st = array(
			'status' => 0, 'head' => array(), 'ws_ok' => null, 'buf' => '', 'bytes' => 0, 'err_body' => '', 'blocks' => array(),
			'model' => '', 'u_start' => array(), 'u_delta' => array(), 'written' => 0, 'stop' => '', 'done' => false,
			'error_type' => '', 'cancelled' => false, 'last_emit' => 0.0, 'emitted' => '',
		);
		$self      = $this;
		$want_ws   = $ready['want_ws'];
		$on_header = function ( $line ) use ( &$st ) {
			$line = rtrim( (string) $line, "\r\n" );
			if ( preg_match( '#^HTTP/\S+\s+(\d{3})#', $line, $m ) ) {
				$st['status'] = (int) $m[1];   // an interim status (100 Continue) is replaced by the final one
				$st['head']   = array();
			} elseif ( false !== strpos( $line, ':' ) ) {
				list( $k, $v ) = explode( ':', $line, 2 );
				$st['head'][ strtolower( trim( $k ) ) ] = trim( $v );
			}
		};
		$on_data = function ( $chunk ) use ( &$st, $self, $want_ws, $on_text ) {
			$chunk        = (string) $chunk;
			$st['bytes'] += strlen( $chunk );
			if ( $st['bytes'] > self::MAX_STREAM_BYTES ) {
				return false;                  // no answer is this long: stop, and call it cut off
			}
			if ( 200 !== $st['status'] ) {
				if ( strlen( $st['err_body'] ) < 65536 ) {
					$st['err_body'] .= $chunk;
				}
				return true;
			}
			if ( null === $st['ws_ok'] ) {
				// the workspace is known before the first byte of the answer: nothing is passed on from another account
				$st['ws_ok'] = self::from_workspace( $st['head'], $want_ws );
				if ( ! $st['ws_ok'] ) {
					return false;
				}
			}
			$st['buf'] .= $chunk;
			$grew = false;
			while ( false !== ( $p = self::event_end( $st['buf'] ) ) ) {
				$event     = substr( $st['buf'], 0, $p[0] );
				$st['buf'] = (string) substr( $st['buf'], $p[1] );
				if ( self::apply_event( $st, $event ) ) {
					$grew = true;
				}
			}
			$now = microtime( true );
			if ( $grew && $now - $st['last_emit'] >= (float) $self->emit_every ) {
				$text = self::answer( $st['blocks'] )[0];
				if ( $text !== $st['emitted'] ) {
					$st['last_emit'] = $now;
					$st['emitted']   = $text;
					if ( false === call_user_func( $on_text, $text ) ) {
						$st['cancelled'] = true;
						return false;
					}
				}
			}
			return true;
		};

		$net = $this->stream_post( self::URL, $ready['args'], $on_header, $on_data );
		unset( $ready );

		if ( $st['cancelled'] ) {
			return ZDZ_LLM_Wire::error( 'cancelled', 200, true, self::stream_usage( $st ) );
		}
		if ( 0 === $st['status'] ) {
			// never got an answer: a time-out probably ran on the model (billed), a refused connection did not
			return ZDZ_LLM_Wire::error( 'network', 0, 28 === (int) ( $net['errno'] ?? 0 ) );
		}
		if ( 200 !== $st['status'] ) {
			$data  = json_decode( $st['err_body'], true );
			$type  = is_array( $data ) ? (string) ( $data['error']['type'] ?? '' ) : '';
			$retry = (float) ( $st['head']['retry-after'] ?? 0 );
			return ZDZ_LLM_Wire::error( ZDZ_LLM_Wire::classify( $st['status'], $type ), $st['status'], false, null, $retry );
		}
		if ( null === $st['ws_ok'] ) {
			$st['ws_ok'] = self::from_workspace( $st['head'], $want_ws );   // a 200 with no body at all
		}
		if ( ! $st['ws_ok'] ) {
			return ZDZ_LLM_Wire::error( 'wrong_workspace', 200, true );
		}
		if ( '' !== $st['error_type'] ) {
			// an error event part-way through (overloaded, api_error): the call ran, so it is billed
			return ZDZ_LLM_Wire::error( ZDZ_LLM_Wire::classify( 0, $st['error_type'] ), 200, true, self::stream_usage( $st ) );
		}
		if ( ! $st['done'] ) {
			return ZDZ_LLM_Wire::error( 'network', 200, true, self::stream_usage( $st ) );   // cut off before the end: it ran
		}
		$usage = self::usage( self::stream_counts( $st ) );
		if ( 'refusal' === $st['stop'] ) {
			return ZDZ_LLM_Wire::error( 'refused', 200, true, $usage );
		}
		list( $text, $cites ) = self::answer( $st['blocks'] );
		$json = null;
		if ( ! empty( $neutral['json_schema'] ) ) {
			$j    = json_decode( $text, true );
			$json = is_array( $j ) ? $j : null;
		}
		return array(
			'text'      => $text,
			'json'      => $json,
			'citations' => $cites,
			'usage'     => $usage,
			'model'     => '' !== $st['model'] ? $st['model'] : (string) $neutral['model'],
			'http'      => 200,
			'stop'      => $st['stop'],
			'usd'       => null,
		);
	}

	/** Did this answer come from the workspace the key must belong to? */
	private static function from_workspace( array $head, $want_ws ) {
		$ws = trim( (string) ( $head['anthropic-workspace-id'] ?? '' ) );
		return '' !== $ws && hash_equals( (string) $want_ws, $ws );
	}

	/** The usage a streamed read has reported so far: its start, then its latest counts. */
	private static function stream_counts( array $st ) {
		return array_merge( $st['u_start'], array_filter( $st['u_delta'], function ( $v ) { return null !== $v; } ) );
	}

	/**
	 * What a read that did not finish used, or null when it never said (the router then counts the try at its most).
	 * The counts sent at the start hold almost none of the output, and the final count never came, so the output written
	 * so far is counted the router's cautious way: a token per 3 bytes, thinking included.
	 */
	private static function stream_usage( array $st ) {
		if ( ! $st['u_start'] && ! $st['u_delta'] ) {
			return null;
		}
		$u = self::usage( self::stream_counts( $st ) );
		if ( ! $st['u_delta'] ) {
			$u['out'] = max( $u['out'], (int) ceil( $st['written'] / 3 ) );
		}
		return $u;
	}

	/** Where the next whole server-sent event ends in $buf: [ end of the event, start of the next ], or false. */
	private static function event_end( $buf ) {
		$a = strpos( $buf, "\n\n" );
		$b = strpos( $buf, "\r\n\r\n" );
		if ( false === $a && false === $b ) {
			return false;
		}
		if ( false !== $b && ( false === $a || $b < $a ) ) {
			return array( $b, $b + 4 );
		}
		return array( $a, $a + 2 );
	}

	/**
	 * One server-sent event into the read's state. True when the answer's text grew. Thinking is never kept: its blocks are
	 * recorded by type only, so answer() still separates the text around them as it does for send(); only its size counts,
	 * toward what an unfinished read used.
	 */
	private static function apply_event( array &$st, $event ) {
		$data = '';
		foreach ( preg_split( '/\r?\n/', (string) $event ) as $line ) {
			if ( 0 === strpos( $line, 'data:' ) ) {
				$data .= ltrim( substr( $line, 5 ), ' ' );
			}
		}
		$e = '' === $data ? null : json_decode( $data, true );
		if ( ! is_array( $e ) ) {
			return false;
		}
		switch ( (string) ( $e['type'] ?? '' ) ) {
			case 'message_start':
				$st['model']   = (string) ( $e['message']['model'] ?? '' );
				$st['u_start'] = is_array( $e['message']['usage'] ?? null ) ? $e['message']['usage'] : array();
				return false;
			case 'content_block_start':
				$i = (int) ( $e['index'] ?? count( $st['blocks'] ) );
				$b = is_array( $e['content_block'] ?? null ) ? $e['content_block'] : array();
				$t = (string) ( $b['type'] ?? '' );
				$st['blocks'][ $i ] = 'text' === $t
					? array( 'type' => 'text', 'text' => (string) ( $b['text'] ?? '' ), 'citations' => is_array( $b['citations'] ?? null ) ? $b['citations'] : array() )
					: array( 'type' => $t );
				ksort( $st['blocks'] );
				return 'text' === $t && '' !== (string) ( $b['text'] ?? '' );
			case 'content_block_delta':
				$i = (int) ( $e['index'] ?? -1 );
				$d = is_array( $e['delta'] ?? null ) ? $e['delta'] : array();
				$st['written'] += strlen( (string) ( $d['text'] ?? '' ) ) + strlen( (string) ( $d['thinking'] ?? '' ) );
				if ( ! isset( $st['blocks'][ $i ] ) || 'text' !== $st['blocks'][ $i ]['type'] ) {
					return false;   // thinking, signatures, a tool's input: never text
				}
				if ( 'text_delta' === ( $d['type'] ?? '' ) ) {
					$st['blocks'][ $i ]['text'] .= (string) ( $d['text'] ?? '' );
					return true;
				}
				if ( 'citations_delta' === ( $d['type'] ?? '' ) && is_array( $d['citation'] ?? null ) ) {
					$st['blocks'][ $i ]['citations'][] = $d['citation'];
				}
				return false;
			case 'message_delta':
				if ( isset( $e['delta']['stop_reason'] ) ) {
					$st['stop'] = (string) $e['delta']['stop_reason'];
				}
				if ( is_array( $e['usage'] ?? null ) ) {
					$st['u_delta'] = array_merge( $st['u_delta'], $e['usage'] );
				}
				return false;
			case 'message_stop':
				$st['done'] = true;
				return false;
			case 'error':
				$st['error_type'] = (string) ( $e['error']['type'] ?? 'api_error' );
				return false;
		}
		return false;   // ping, and anything new
	}

	/**
	 * May this request be read as it is written from this site? Not without cURL. Not where the site blocks outside
	 * requests (WordPress knows which hosts stay open), nor where something on it answers or refuses them itself (the
	 * staging guard on a copy of the site, a plugin's stand-in): all of those act on WordPress's own HTTP call, so the
	 * whole read is used and they keep their say.
	 */
	protected function can_stream( array $args ) {
		if ( ! function_exists( 'curl_init' ) || ! function_exists( 'curl_exec' ) || ! function_exists( 'curl_setopt_array' ) ) {
			return false;
		}
		if ( defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL ) {
			return false;
		}
		return ! function_exists( 'apply_filters' ) || false === apply_filters( 'pre_http_request', false, array( 'method' => 'POST' ) + $args, self::URL );
	}

	/**
	 * The network part of send_stream(): POST $args['body'] to $url and hand each header line and each piece of the body
	 * over as it arrives. $on_data returning false stops the transfer. Returns [ 'errno' => cURL's error number ].
	 *
	 * cURL directly, because WordPress's HTTP call hands the body over only when it is whole, and asks a second time when
	 * a transfer is stopped part-way (which would pay for the answer twice). The proxy, the certificates and the
	 * http_api_curl hook are WordPress's own, as wp_remote_post() would use them.
	 */
	// phpcs:disable WordPress.WP.AlternativeFunctions -- WordPress's HTTP functions cannot read an answer as it arrives; see above
	protected function stream_post( $url, array $args, callable $on_header, callable $on_data ) {
		$timeout = max( 1, (int) ( $args['timeout'] ?? 1 ) );
		$lines   = array( 'accept: text/event-stream', 'expect:' );   // no wait for a go-ahead before the body
		foreach ( (array) ( $args['headers'] ?? array() ) as $k => $v ) {
			$lines[] = $k . ': ' . $v;
		}
		$ch   = curl_init( $url );
		$opts = array(
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => (string) ( $args['body'] ?? '' ),
			CURLOPT_HTTPHEADER     => $lines,
			CURLOPT_RETURNTRANSFER => false,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT => min( 10, $timeout ),
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
		);
		if ( defined( 'CURLPROTO_HTTPS' ) ) {
			$opts[ CURLOPT_PROTOCOLS ] = CURLPROTO_HTTPS;
		}
		if ( defined( 'CURLOPT_SUPPRESS_CONNECT_HEADERS' ) ) {
			$opts[ CURLOPT_SUPPRESS_CONNECT_HEADERS ] = true;   // a proxy's own answer is never read as the provider's
		}
		if ( defined( 'ABSPATH' ) && defined( 'WPINC' ) && is_readable( ABSPATH . WPINC . '/certificates/ca-bundle.crt' ) ) {
			$opts[ CURLOPT_CAINFO ] = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
		}
		$proxy = class_exists( 'WP_HTTP_Proxy' ) ? new WP_HTTP_Proxy() : null;
		if ( $proxy && $proxy->is_enabled() && $proxy->send_through_proxy( $url ) ) {
			$opts[ CURLOPT_PROXYTYPE ] = CURLPROXY_HTTP;
			$opts[ CURLOPT_PROXY ]     = $proxy->host();
			$opts[ CURLOPT_PROXYPORT ] = (int) $proxy->port();
			if ( $proxy->use_authentication() ) {
				$opts[ CURLOPT_PROXYAUTH ]    = CURLAUTH_ANY;
				$opts[ CURLOPT_PROXYUSERPWD ] = $proxy->authentication();
			}
		}
		curl_setopt_array( $ch, $opts );
		if ( function_exists( 'do_action_ref_array' ) ) {
			do_action_ref_array( 'http_api_curl', array( &$ch, $args, $url ) );   // the site's own limits on a request apply here too
		}
		curl_setopt( $ch, CURLOPT_HEADERFUNCTION, function ( $c, $line ) use ( $on_header ) {
			call_user_func( $on_header, $line );
			return strlen( $line );
		} );
		curl_setopt( $ch, CURLOPT_WRITEFUNCTION, function ( $c, $data ) use ( $on_data ) {
			return false === call_user_func( $on_data, $data ) ? 0 : strlen( $data );   // fewer bytes than given: cURL stops
		} );
		curl_exec( $ch );
		return array( 'errno' => (int) curl_errno( $ch ) );
	}
	// phpcs:enable WordPress.WP.AlternativeFunctions
}
