<?php
/**
 * ZJOB_Privacy_View — Projects for a Privacy View account (ZDZ_Privacy_View).
 *
 * The platform opens the Projects app to such an account for two reads only — zdz_jobs_projects_list and
 * zdz_jobs_project_detail — and masks every reply on the way out. This is the app's own part, on the server:
 *
 *   read only   every can_* and may_* flag is false at any depth, so no button that writes is drawn; opening a Project
 *               writes nothing for it (an open order's PO is shown as it would be, written for nobody).
 *   own words   free text can carry this Project's own customer word for word (lower case, or a business named with
 *               ordinary words, which no name rule can tell from prose). The server knows the exact strings, so the
 *               customer's name and business (whole phrases, any case), the name's words of three letters or more on
 *               their own (capitalised, so "brown frame" stays a colour), and each street are replaced on the server
 *               with the platform's pseudonyms.
 *   documents   every run of 3-8 digits under a document key (DOC_KEYS: a number, an invoice, an estimate, a PO) is a
 *               document pseudonym.
 *   its own     the made-up customer of the account's own test Project (ZJOB_Project_PV_Test) stands as it was written.
 *
 * The Jobs tile, and the Marketing side of Projects, stay closed until an administrator opens them (Settings, Zorderz Jobs:
 * option zjob_privacy_view_mode, off by default). Opened, the tile shows My next alone, and of that only what other apps give
 * this account of its own test records (my_next()): no list of jobs, no form, no names of the team. Every other request of
 * this app is refused for such an account here too, whatever any list of the platform says (guard()).
 *
 * Photos: one that is on test Projects of the account and nowhere else is shown as it is (real_photo()).
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Privacy_View {

	/** Keys whose value is or holds an invoice / estimate number (a PO is a prefix and the job's invoice number). */
	const DOC_KEYS = array( 'number', 'job_invoice', 'job_po', 'po', 'po_was', 'invoice', 'estimate', 'estimate_num', 'invoice_num', 'source_ref' );

	/** Words never taken on their own from a customer's name (they join names, they are not one). */
	const NOT_A_NAME = array( 'and', 'the', 'of', 'mr', 'mrs', 'ms', 'dr', 'miss', 'llc', 'inc', 'corp', 'co', 'ltd', 'lp', 'family', 'trust', 'jr', 'sr' );

	/** off | on: whether the Jobs tile and the Marketing side of Projects are open to an account in Privacy View. */
	const MODE_OPTION = 'zjob_privacy_view_mode';

	/** The requests of this app that open with them, each with the only fields it may carry. */
	const REQUESTS = array(
		'zjob_my_next'   => array(),
		'zjob_marketing' => array( 'older', 'mine', 'now' ),
	);

	/** Projects' two reads, which the platform opens to every such account. */
	const READS = array( 'zdz_jobs_projects_list', 'zdz_jobs_project_detail' );

	/** The steps My next may show the account, and the app each has to open: that app gives it only its own test records. */
	const STEPS = array( 'leads' => 'leads', 'mkt_finish' => 'route-planner', 'trailer_move' => 'route-planner', 'signs_pickup' => 'route-planner' );

	/** Is the signed-in account a Privacy View one? */
	public static function on(): bool {
		return class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'is_on' ) && ZDZ_Privacy_View::is_on();
	}

	/** Has an administrator opened the Jobs tile and the Marketing side to such an account? */
	public static function open(): bool {
		return function_exists( 'get_option' ) && 'on' === get_option( self::MODE_OPTION, 'off' );
	}

	/** Registered as the app's files load: the platform's gate asks before any app boots. */
	public static function boot(): void {
		add_filter( 'zdz_privacy_view_allowed_apps', array( __CLASS__, 'allowed_apps' ) );
		add_filter( 'zdz_privacy_view_app_only', array( __CLASS__, 'app_only' ) );
		add_filter( 'zdz_privacy_view_allowed_ajax', array( __CLASS__, 'allowed_ajax' ) );
		add_filter( 'zdz_privacy_view_ajax_keys', array( __CLASS__, 'ajax_keys' ) );
		add_filter( 'zdz_privacy_view_app_phrases', array( __CLASS__, 'app_phrases' ) );
		add_filter( 'zdz_privacy_view_net_value_keys', array( __CLASS__, 'value_keys' ) );
		add_filter( 'zdz_privacy_view_real_photo', array( __CLASS__, 'real_photo' ), 10, 2 );
		add_action( 'admin_init', array( __CLASS__, 'guard' ), 0 ); // admin-ajax.php runs it before the request's own handler
	}

	public static function allowed_apps( $apps ) {
		$apps = is_array( $apps ) ? $apps : array();
		if ( self::open() && ! in_array( ZJOB_APP_ID, $apps, true ) ) {
			$apps[] = ZJOB_APP_ID;
		}
		return $apps;
	}

	/** The chat's verbs of this app stay closed to the account, whether the tile is open or not. */
	public static function app_only( $apps ) {
		return array_values( array_unique( array_merge( is_array( $apps ) ? $apps : array(), array( ZJOB_APP_ID ) ) ) );
	}

	public static function allowed_ajax( $actions ) {
		$actions = is_array( $actions ) ? $actions : array();
		return self::open() ? array_values( array_unique( array_merge( $actions, array_keys( self::REQUESTS ) ) ) ) : $actions;
	}

	public static function ajax_keys( $rows ) {
		$rows = is_array( $rows ) ? $rows : array();
		return self::open() ? self::REQUESTS + $rows : $rows;
	}

	/** Whole sentences this app writes itself on an opened Project, so the platform leaves them as they are. */
	public static function app_phrases( $phrases ) {
		$own = array_merge( class_exists( 'ZJOB_Project_Next' ) ? ZJOB_Project_Next::phrases() : array(), class_exists( 'ZJOB_Project_PV_Test' ) ? ZJOB_Project_PV_Test::phrases() : array() );
		return array_values( array_unique( array_merge( is_array( $phrases ) ? $phrases : array(), $own ) ) );
	}

	/** Keys of this app's replies whose one-word value is its own: which part of the list a card is in. */
	public static function value_keys( $keys ) {
		return array_values( array_unique( array_merge( is_array( $keys ) ? $keys : array(), array( 'section' ) ) ) );
	}

	/** May the account make this request of this app now? Exact names only. */
	public static function may( string $action ): bool {
		return in_array( $action, self::READS, true ) || ( self::open() && isset( self::REQUESTS[ $action ] ) );
	}

	/**
	 * The second lock, inside the app: for an account in Privacy View, any request of this app that is not open to it ends
	 * here. The account may hold an administrator's role, so nothing after this may rely on a role.
	 */
	public static function guard(): void {
		$ajax = ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() );
		if ( ! $ajax || ! self::on() ) {
			return;
		}
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? (string) preg_replace( '/[^a-z0-9_\-]/i', '', wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read only to refuse the request; reduced to letters, digits, "_" and "-" here.
		if ( preg_match( '/\A(?:zjob|zdz_job)/i', $action ) && ! self::may( $action ) ) {
			wp_send_json_error( array( 'code' => 'zdz_privacy_view', 'message' => __( 'Not available in Privacy View.', 'zorderz' ) ), 403 );
		}
	}

	/**
	 * My next for the account: what other apps give it of its own test records (STEPS), to do now. No step of a Project or a
	 * job, nothing that is coming, nothing done lately; and nothing about anybody else is worked out to answer it.
	 *
	 * @return array{present:array,later:array,past:array,as_of:string}
	 */
	public static function my_next( int $uid ): array {
		$out = array( 'present' => array(), 'later' => array(), 'past' => array(), 'as_of' => gmdate( 'c' ) );
		foreach ( self::open() ? ZJOB_My_Next::group_items( $uid ) : array() as $it ) {
			if ( empty( $it['upcoming'] ) && ( self::STEPS[ $it['step'] ] ?? '' ) === $it['start']['app'] ) {
				$out['present'][] = $it;
			}
		}
		$out['present'] = ZJOB_My_Next::sort_present( $out['present'] );
		return $out;
	}

	/**
	 * zdz_privacy_view_real_photo ( bool $ok, array $row ): may the account see this photo as it is? Exactly true when the
	 * photo is on a test Project, by something certain, and everything it is tied to, certain or only suggested, is a test
	 * Project: of this account, where such an account is asking. Another app's yes stays. Anything unread or unclear is no.
	 *
	 * @param mixed $ok
	 * @param mixed $row the photo's row, or only { id }
	 */
	public static function real_photo( $ok, $row = array() ): bool {
		if ( true === $ok ) {
			return true;
		}
		$mid = is_array( $row ) ? (int) ( $row['id'] ?? 0 ) : 0;
		try {
			return $mid > 0 && self::on_tests_only( $mid );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	private static function on_tests_only( int $mid ): bool {
		global $wpdb;
		if ( ! class_exists( 'ZJOB_Project_PV_Test' ) || ! ZJOB_Project_PV_Test::any() || ! class_exists( 'ZJOB_Photo_Relevance' ) || ! isset( $wpdb ) ) {
			return false;
		}
		$l = ZJOB_Photo_Relevance::links( array( $mid ) )[ $mid ] ?? null;
		if ( ! $l || ! $l['projects'] || null !== $l['home'] || $l['est_by'] || $l['guess'] || $l['placed'] ) {
			return false;
		}
		// The jobs it was taken for, uploaded to, or only suggested for: a suggestion is no tie, and still a doubt.
		$photo = $wpdb->get_row( $wpdb->prepare( "SELECT source_app, source_ref, meta_json FROM {$wpdb->prefix}zdz_user_media WHERE id = %d", $mid ), ARRAY_A );
		$sugg  = ZJOB_Media::ready() ? $wpdb->get_col( $wpdb->prepare( 'SELECT job_id FROM ' . ZJOB_Media::table() . ' WHERE detached_at IS NULL AND media_id = %d', $mid ) ) : array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the owning class's table; the id is a placeholder.
		if ( ! is_array( $photo ) || ! is_array( $sugg ) || '' !== (string) $wpdb->last_error || ZJOB_Photo_Relevance::from_planner( $photo ) ) {
			return false; // the Route Planner answers for its own photos
		}
		$meta = json_decode( (string) $photo['meta_json'], true );
		$jobs = array_map( 'intval', $sugg );
		$jobs[] = is_array( $meta ) ? (int) ( $meta['job_id'] ?? 0 ) : 0;
		$jobs[] = preg_match( '/\Ajobphoto:(\d+)\z/', (string) $photo['source_ref'], $m ) ? (int) $m[1] : 0;
		$of     = Zjob_Project::of_jobs( array_filter( $jobs ) );
		if ( null === $of ) {
			return false;
		}
		$me  = (int) get_current_user_id();
		$for = false !== ZJOB_Project_PV_Test::is_pv( $me ) ? $me : 0;
		foreach ( array_unique( array_merge( $l['projects'], array_values( $of ) ) ) as $pid ) {
			$whose = '' !== $pid ? ZJOB_Project_PV_Test::tested_by( (string) $pid ) : 0;
			if ( $whose <= 0 || ( $for > 0 && $whose !== $for ) ) {
				return false;
			}
		}
		return true;
	}

	/** Is this the signed-in account's own test Project? Its made-up customer is then shown as it was written. */
	private static function own_test( string $project_id ): bool {
		return '' !== $project_id && class_exists( 'ZJOB_Project_PV_Test' ) && ZJOB_Project_PV_Test::tested_own( $project_id ) === (int) get_current_user_id();
	}

	/** Every can_* / may_* flag false at any depth; every document number a pseudonym. Pure but for the pseudonym. */
	public static function shape( array $out ): array {
		$sib = in_array( (string) ( $out['kind'] ?? '' ), array( 'estimate', 'invoice' ), true ) ? (string) $out['kind'] : '';
		foreach ( $out as $k => $v ) {
			if ( is_string( $k ) && ( 0 === strpos( $k, 'can_' ) || 0 === strpos( $k, 'may_' ) ) ) {
				$out[ $k ] = is_array( $v ) ? array_map( static function () {
					return false;
				}, $v ) : false;
			} elseif ( is_array( $v ) ) {
				$out[ $k ] = self::shape( $v );
			} elseif ( is_string( $k ) && in_array( $k, self::DOC_KEYS, true ) && ( is_string( $v ) || is_int( $v ) ) ) {
				$out[ $k ] = self::docs_in( (string) $v, '' !== $sib ? $sib : ( false !== strpos( $k, 'estimate' ) ? 'estimate' : 'invoice' ) );
			}
		}
		return $out;
	}

	/** Each run of 3-8 digits as a document pseudonym. */
	public static function docs_in( string $v, string $kind ): string {
		if ( ! class_exists( 'ZDZ_Privacy_View' ) || ! method_exists( 'ZDZ_Privacy_View', 'doc' ) ) {
			return (string) preg_replace( '/\d{3,}/', '[number]', $v );
		}
		return (string) preg_replace_callback( '/(?<!\d)\d{3,8}(?!\d)/', static function ( $m ) use ( $kind ) {
			return (string) ZDZ_Privacy_View::doc( $kind, ltrim( $m[0], '0' ) );
		}, $v );
	}

	/**
	 * This Project's own customer words and streets as [pattern, pseudonym] pairs, longest first.
	 *
	 * @param string[] $names   the customer's name first, then the business
	 * @param string[] $streets
	 */
	public static function own_terms( array $names, array $streets ): array {
		if ( ! class_exists( 'ZDZ_Privacy_View' ) ) {
			return array();
		}
		$t     = array();
		$names = array_values( array_filter( array_map( static function ( $n ) {
			return trim( (string) preg_replace( '/\s+/u', ' ', (string) $n ) );
		}, $names ), 'strlen' ) );
		foreach ( $names as $n ) {
			if ( mb_strlen( $n ) < 3 ) {
				continue;
			}
			$t[ 'i|' . mb_strtolower( $n ) ] = array( '/(?<![\p{L}\p{N}])' . preg_quote( $n, '/' ) . '(?![\p{L}\p{N}])/iu', (string) ZDZ_Privacy_View::customer( $n ), mb_strlen( $n ) );
		}
		$person = $names[0] ?? '';
		if ( '' !== $person ) {
			$code = (string) ZDZ_Privacy_View::customer( $person );
			foreach ( preg_split( '/[^\p{L}\'’\-]+/u', $person, -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
				if ( mb_strlen( $w ) < 3 || in_array( mb_strtolower( $w ), self::NOT_A_NAME, true ) ) {
					continue;
				}
				$cap = mb_strtoupper( mb_substr( $w, 0, 1 ) ) . mb_strtolower( mb_substr( $w, 1 ) );
				foreach ( array_unique( array( $cap, mb_strtoupper( $w ) ) ) as $form ) {
					$t[ 'c|' . $form ] = array( '/(?<![\p{L}\p{N}])' . preg_quote( $form, '/' ) . '(?![\p{L}\p{N}])/u', $code, mb_strlen( $form ) );
				}
			}
		}
		foreach ( $streets as $a ) {
			$line = trim( (string) preg_replace( '/,.*$/s', '', (string) $a ) );
			if ( mb_strlen( $line ) < 5 ) {
				continue;
			}
			$code = (string) ZDZ_Privacy_View::street( $line );
			$t[ 'i|' . mb_strtolower( $line ) ] = array( '/(?<![\p{L}\p{N}])' . preg_quote( $line, '/' ) . '(?![\p{L}\p{N}])/iu', $code, mb_strlen( $line ) );
			if ( preg_match( '/^(\d{1,6}[a-z]?)\s+(\S{2,})/iu', $line, $m ) ) {
				$p = $m[1] . ' ' . $m[2];
				$t[ 'i|' . mb_strtolower( $p ) ] = array( '/(?<![\p{L}\p{N}])' . preg_quote( $m[1], '/' ) . '\s+' . preg_quote( $m[2], '/' ) . '(?![\p{L}\p{N}])/iu', $code, mb_strlen( $p ) );
			}
		}
		$t = array_values( $t );
		usort( $t, static function ( $a, $b ) {
			return $b[2] - $a[2];
		} );
		return $t;
	}

	/** Every string in $v with the terms replaced (keys untouched; a link is left whole). */
	public static function scrub( $v, array $terms ) {
		if ( ! $terms ) {
			return $v;
		}
		if ( is_array( $v ) ) {
			foreach ( $v as $k => $x ) {
				$v[ $k ] = self::scrub( $x, $terms );
			}
			return $v;
		}
		if ( ! is_string( $v ) || '' === $v || preg_match( '#^(?:https?:)?//\S+$|^/\?\S+$#i', $v ) ) {
			return $v;
		}
		foreach ( $terms as $t ) {
			$v = (string) preg_replace( $t[0], $t[1], $v );
		}
		return $v;
	}

	/** The list: each row's own customer, business and street replaced in its own strings. */
	public static function rows( array $reply ): array {
		foreach ( (array) ( $reply['rows'] ?? array() ) as $i => $r ) {
			if ( is_array( $r ) && ! self::own_test( (string) ( $r['id'] ?? '' ) ) ) {
				$reply['rows'][ $i ] = self::scrub( $r, self::own_terms( array( (string) ( $r['customer'] ?? '' ), (string) ( $r['business'] ?? '' ) ), array( (string) ( $r['address'] ?? '' ) ) ) );
			}
		}
		return self::shape( $reply );
	}

	/** The detail: the Project's own words replaced everywhere in the reply, then shape(). */
	public static function detail( array $out ): array {
		$p   = (array) ( $out['project'] ?? array() );
		$out = self::own_test( (string) ( $p['id'] ?? '' ) ) ? $out : self::scrub( $out, self::own_terms( array( (string) ( $p['customer_name'] ?? '' ), (string) ( $p['customer_business'] ?? '' ) ), array( (string) ( $p['customer_address'] ?? '' ) ) ) );
		return self::shape( $out );
	}
}
