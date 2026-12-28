<?php
/**
 * Zorderz Surveys — a customer added to the next batch by hand.
 *
 *   find()    a paid job by its invoice number, or by the customer's name, address or phone number. The site's own copies
 *             are asked first; what they lack, the billing system, for a limited time. A name that only SOUNDS like the
 *             one asked for is found too, and marked, so that a person decides;
 *   before()  what the site's own follow-ups say of somebody who was found: when they were surveyed, or since when they are
 *             on a follow-up. When that is within the year, the page asks before it adds them. It is a question and never
 *             a refusal: a customer with a new job inside the year is a real case, and the second e-mail is stopped anyway
 *             (ZSV_Send_Once);
 *   pick()    puts jobs that were found on the list for the next batch. Several jobs of one customer become one
 *             follow-up that names them all;
 *   unpick()  takes a job off it again.
 *
 * The list belongs to the site, not to one screen: whoever runs the next batch sees who was added and by whom. A batch
 * somebody looks over takes them first (ZSV_Batch); one that runs without a page leaves them waiting.
 *
 * The page sends back only invoice numbers: who the customer is stays here. What was found is kept for an hour for the
 * person who searched, and the list until its batch or KEEP_DAYS, both encrypted with the site's own key.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_Picks {

	const OPTION = 'zsv_batch_picks';
	const FOUND  = 'zsv_found_';   // transient, plus the person's number

	const KEEP_DAYS = 30;
	const MOST      = 50;   // customers on the list
	const RESULTS   = 40;   // jobs one search shows
	const LOOKUPS   = 60;   // requests to the billing system in one search
	const SEARCH_S  = 25;

	/** @var ZSV_Survey_Manager */
	private $manager;

	/** @var object|null */
	private $client;

	public function __construct( ZSV_Survey_Manager $manager, $billing_client = null ) {
		$this->manager = $manager;
		$this->client  = $billing_client;
	}

	public static function init(): void {
		add_action( 'wp_ajax_zsv_find_customer', array( __CLASS__, 'ajax_find' ) );
		add_action( 'wp_ajax_zsv_pick', array( __CLASS__, 'ajax_pick' ) );
		add_action( 'wp_ajax_zsv_unpick', array( __CLASS__, 'ajax_unpick' ) );
		add_action( 'wp_ajax_zsv_picks', array( __CLASS__, 'ajax_picks' ) );
	}

	/* ── what is kept ───────────────────────────────────────────── */

	private static function closed_up( array $v ): string {
		$text = (string) wp_json_encode( $v );
		return class_exists( 'ZDZ_Core_Crypto' ) ? (string) ZDZ_Core_Crypto::encode( $text, ZDZ_Core_Crypto::PAIR ) : $text;
	}

	private static function opened( $text ): array {
		$text = is_string( $text ) ? $text : '';
		$v    = json_decode( '' !== $text && class_exists( 'ZDZ_Core_Crypto' ) ? ZDZ_Core_Crypto::plain( $text ) : $text, true );
		return is_array( $v ) ? $v : array();
	}

	/** The customers on the list: [ { inv, jobs: [ { id, number, day, work, amount } ], by, at } ]. */
	public static function all(): array {
		$since = time() - self::KEEP_DAYS * DAY_IN_SECONDS;
		return array_values( array_filter( self::opened( get_option( self::OPTION, '' ) ), static function ( $p ) use ( $since ) {
			return is_array( $p ) && ! empty( $p['inv']['email'] ) && ! empty( $p['jobs'] ) && (int) ( $p['at'] ?? 0 ) >= $since;
		} ) );
	}

	private static function keep( array $all ): void {
		if ( $all ) {
			update_option( self::OPTION, self::closed_up( array_values( $all ) ), false );
		} else {
			delete_option( self::OPTION );
		}
	}

	/** Change the list with nobody else changing it: $change takes and hands back the list. False: it is being changed. */
	private static function change( callable $change ): bool {
		$lock = 'zsv_picks_' . substr( md5( ZSV_DB::leads_table() . ( defined( 'DB_NAME' ) ? DB_NAME : '' ) ), 0, 12 );
		if ( 1 !== ZSV_Send_Once::take( $lock ) ) {
			return false;
		}
		try {
			wp_cache_delete( self::OPTION, 'options' );
			self::keep( $change( self::all() ) );
			return true;
		} finally {
			ZSV_Send_Once::let_go( $lock );
		}
	}

	/** The list as a page shows it. */
	public static function shown(): array {
		$all = self::all();
		$had = ZSV_Send_Once::on_record( array_map( static function ( $p ) { return (string) $p['inv']['email']; }, $all ) );
		return array_map( static function ( $p ) use ( $had ) {
			$u      = (int) ( $p['by'] ?? 0 ) > 0 ? get_userdata( (int) $p['by'] ) : null;
			$before = self::before( $had[ ZSV_Send_Once::address_key( (string) $p['inv']['email'] ) ] ?? null );
			return array(
				'name'   => trim( ( $p['inv']['first_name'] ?? '' ) . ' ' . ( $p['inv']['last_name'] ?? '' ) ),
				'city'   => (string) ( $p['inv']['city'] ?? '' ),
				'by'     => $u ? (string) $u->display_name : '',
				'before' => null === $had ? self::unread_words() : ( $before ? $before['line'] : '' ),
				'lately' => $before && $before['ask'],
				'jobs'   => array_map( array( __CLASS__, 'job_shown' ), $p['jobs'] ),
			);
		}, $all );
	}

	private static function job_shown( array $j ): array {
		return array( 'id' => (int) $j['id'], 'number' => (string) $j['number'], 'day' => (string) $j['day'], 'amount' => ZSV_List::money( $j['amount'] ), 'work' => (string) $j['work'] );
	}

	/** A batch took these jobs, or somebody said no to them: off the list. */
	public static function done_with( array $invoice_ids ): void {
		if ( $invoice_ids ) {
			self::change( static function ( array $all ) use ( $invoice_ids ) { return self::without( $all, $invoice_ids ); } );
		}
	}

	private static function without( array $all, array $ids ): array {
		foreach ( $all as $k => $p ) {
			$jobs = array_values( array_filter( $p['jobs'], static function ( $j ) use ( $ids ) { return ! in_array( (int) $j['id'], $ids, true ); } ) );
			if ( ! $jobs ) {
				unset( $all[ $k ] );
			} else {
				$all[ $k ]['jobs'] = $jobs;
			}
		}
		return $all;
	}

	/* ── the customer a follow-up is made for ───────────────────── */

	/** One customer out of what is kept of them, with every job in the amount, the work and the kind of work. */
	public function together( array $pick ): array {
		$inv  = $pick['inv'];
		$jobs = $pick['jobs'];
		if ( count( $jobs ) > 1 ) {
			$work = array();
			foreach ( $jobs as $j ) {
				$work = array_merge( $work, explode( '; ', (string) $j['work'] ) );
			}
			$inv['work_description'] = implode( '; ', array_unique( array_filter( $work, 'strlen' ) ) );
			$inv['category']         = $this->manager->classify_work_category( $inv['work_description'] );
			$inv['amount']           = array_sum( array_map( 'floatval', array_column( $jobs, 'amount' ) ) );
		} else {
			$inv['work_description'] = (string) $jobs[0]['work'];
			$inv['category']         = $this->manager->classify_work_category( $inv['work_description'] );
			$inv['amount']           = (float) $jobs[0]['amount'];
		}
		$inv['invoice_id'] = (int) $jobs[0]['id'];
		$inv['number']     = (string) $jobs[0]['number'];
		return $inv;
	}

	/** One job as it is kept, from an invoice and its customer. */
	public static function job( array $inv, array $raw ): array {
		$day = is_scalar( $raw['create_date'] ?? null ) ? substr( (string) $raw['create_date'], 0, 10 ) : '';
		return array(
			'id'     => (int) $inv['invoice_id'],
			'number' => (string) ( $inv['number'] ?? '' ),
			'day'    => 1 === preg_match( '/\A\d{4}-\d\d-\d\d\z/', $day ) ? ZSV_Settings::stamp_local( $day . ' 12:00:00', true ) : '',
			'work'   => (string) $inv['work_description'],
			'amount' => (float) $inv['amount'],
		);
	}

	/* ── the search ─────────────────────────────────────────────── */

	/** As two names are compared: small letters, single spaces, and one apostrophe, whichever of them a keyboard wrote. */
	private static function lower( $s ): string {
		$s = is_scalar( $s ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $s ) ) : '';
		$s = self::plain_apostrophes( $s );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/** Curly, turned, and accent-like apostrophes as the straight one: "O\u{2019}Sample" and "O'Sample" are one name. */
	public static function plain_apostrophes( string $s ): string {
		return str_replace( array( "\u{2019}", "\u{2018}", "\u{02BC}", "\u{02BB}", "\u{2032}", "\u{00B4}", '`' ), "'", $s );
	}

	/**
	 * Is this the customer asked for? 'email', 'name', 'phone', 'sounds' (only the sound of the name fits), or ''. Pure
	 * but for the shared list of how names sound.
	 */
	public static function fits( array $inv, string $q ): string {
		$q = self::lower( $q );
		if ( '' === $q ) {
			return '';
		}
		if ( false !== strpos( self::lower( $inv['email'] ?? '' ), $q ) ) {
			return 'email';
		}
		$first = self::lower( $inv['first_name'] ?? '' );
		$last  = self::lower( $inv['last_name'] ?? '' );
		foreach ( array( $first . ' ' . $last, $last . ' ' . $first, $last . ', ' . $first, self::lower( $inv['organization'] ?? '' ) ) as $n ) {
			if ( false !== strpos( trim( $n, ' ,' ), $q ) ) {
				return 'name';
			}
		}
		$d = (string) preg_replace( '/\D/', '', $q );
		if ( strlen( $d ) >= 4 && 1 === preg_match( '/\A[\d\s().+\/-]+\z/', $q ) && false !== strpos( (string) preg_replace( '/\D/', '', (string) ( $inv['phone'] ?? '' ) ), $d ) ) {
			return 'phone';
		}
		if ( false === strpos( $q, ' ' ) && class_exists( 'ZDZ_Name_Match' ) && method_exists( 'ZDZ_Name_Match', 'sounds_like' ) ) {
			foreach ( array( $first, $last ) as $n ) {
				if ( '' !== $n && ZDZ_Name_Match::sounds_like( $q, $n ) ) {
					return 'sounds';
				}
			}
		}
		return '';
	}

	/**
	 * @param string $q   What a person typed.
	 * @param int    $uid Who searches: what is found is kept for them.
	 * @return array{error?:string,results?:array[],note?:string}
	 */
	public function find( string $q, int $uid ): array {
		$q = trim( (string) preg_replace( '/\s+/u', ' ', $q ) );
		if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $q, 'UTF-8' ) : strlen( $q ) ) < 2 ) {
			return array( 'error' => __( 'Type at least two letters or digits.', 'zorderz' ) );
		}
		$t0      = ZSV_Billing::now();
		$billing = new ZSV_Billing( $this->client );
		$sources = new ZSV_Sources( $billing, new ZSV_Copies() );
		list( $days, $params, $own ) = ZSV_Batch::list_request();
		try {
			$all = $sources->invoices( $days, $params, $own );
		} catch ( ZSV_Billing_Trouble $e ) {
			return array( 'error' => $e->getMessage() );
		}
		$paid   = array_values( array_map( array( 'ZSV_Batch', 'trimmed' ), array_filter( $all, static function ( $i ) { return '' === ZSV_Batch::not_paid( $i ); } ) ) );
		$number = ltrim( $q, '# ' );
		$is_it  = static function ( array $raw ) use ( $number ): bool {
			return 0 === strcasecmp( trim( (string) ( $raw['invoice_number'] ?? '' ) ), $number ) || ( ctype_digit( $number ) && ZSV_Batch::invoice_id( $raw ) === (int) $number );
		};
		$rows  = array_values( array_filter( $paid, $is_it ) );
		$exact = (bool) $rows;
		if ( ! $exact && ZDZ_Doc_Number::ok( $number ) && 1 === preg_match( '/\d/', $number ) && $billing->connected() && ! $billing->is_down() ) {
			// An older job: the list does not go back that far, but the billing system knows the number.
			try {
				$older = $billing->invoices( array( 'search[invoice_number]' => $number, 'include[]' => 'lines', 'per_page' => 10 ) );
				$rows  = array_values( array_map( array( 'ZSV_Batch', 'trimmed' ), array_filter( $older, static function ( $i ) use ( $is_it ) { return $is_it( $i ) && '' === ZSV_Batch::not_paid( $i ); } ) ) );
				$exact = (bool) $rows;
			} catch ( ZSV_Billing_Trouble $e ) {
				$rows = array();
			}
		}
		$found  = array();
		$note   = '';
		$missed = 0;
		if ( ! $exact ) {
			$rows = $paid;
			foreach ( array_chunk( array_map( array( 'ZSV_Batch', 'customer_id' ), $rows ), ZSV_Copies::CONTACTS_MAX ) as $some ) {
				$sources->prefetch( $some );
			}
		} else {
			$sources->prefetch( array() );
		}
		$address = false !== strpos( $q, '@' ) || 1 === preg_match( '/\A[\d\s().+\/-]{4,}\z/', $q );   // an address or a phone number: the invoice alone does not say
		foreach ( $rows as $raw ) {
			$inv   = $this->manager->normalize_invoice( $raw );
			$named = $exact || '' !== self::fits( $inv, $q );
			if ( ! $named && ! $address && 'copy' !== $sources->contacts() && '' !== trim( $inv['first_name'] . $inv['last_name'] ) ) {
				continue;   // it says a name, and not this one: nobody need be asked
			}
			if ( count( $found ) >= self::RESULTS || ZSV_Billing::now() - $t0 > self::SEARCH_S || $billing->requests > self::LOOKUPS ) {
				$note = __( 'There may be more: not every job could be looked at. The invoice number finds one job directly.', 'zorderz' );
				break;
			}
			if ( $address || ! ZSV_Copies::plain_email( $inv['email'] ) ) {
				list( $client, $status ) = $sources->customer( ZSV_Batch::customer_id( $raw ) );
				if ( ZSV_Sources::FAILED === $status ) {
					++$missed;
					if ( '' !== $sources->stop_sentence() ) {
						$note = $sources->stop_sentence();
						break;
					}
				}
				$inv = $this->manager->normalize_invoice( $raw, $client );
			}
			$inv = (array) apply_filters( 'zdz_survey_enrich_invoice', $inv, $raw );
			$how = $exact ? 'number' : self::fits( $inv, $q );
			if ( '' !== $how ) {
				$found[ (int) $inv['invoice_id'] ] = array( 'inv' => $inv, 'job' => self::job( $inv, $raw ), 'how' => $how );
			}
		}
		if ( '' === $note && $missed > 0 ) {
			$note = __( 'There may be more: some customers could not be looked up just now.', 'zorderz' );
		}
		$had = ZSV_Send_Once::on_record( array_map( static function ( $f ) { return (string) $f['inv']['email']; }, $found ) );
		if ( null === $had && $found ) {
			$note = trim( $note . ' ' . self::unread_words() );
		}
		$on = array();
		foreach ( self::all() as $p ) {
			$on[ ZSV_Send_Once::address_key( (string) $p['inv']['email'] ) ] = true;
		}
		set_transient( self::FOUND . $uid, self::closed_up( array_map( static function ( $f ) { return array( 'inv' => $f['inv'], 'job' => $f['job'] ); }, $found ) ), HOUR_IN_SECONDS );
		uasort( $found, static function ( $a, $b ) { return ( 'sounds' === $a['how'] ) <=> ( 'sounds' === $b['how'] ); } );
		return array(
			'results' => array_values( array_map( function ( $f ) use ( $had, $on ) {
				$usable = is_email( (string) $f['inv']['email'] );
				$key    = ZSV_Send_Once::address_key( (string) $f['inv']['email'] );
				return array(
					'name'   => trim( $f['inv']['first_name'] . ' ' . $f['inv']['last_name'] ),
					'firm'   => (string) $f['inv']['organization'],
					'email'  => (string) $f['inv']['email'],
					'phone'  => (string) $f['inv']['phone'],
					'city'   => (string) $f['inv']['city'],
					'usable' => (bool) $usable,
					'sounds' => 'sounds' === $f['how'],
					'warn'   => $usable ? self::left_out( (string) $f['inv']['email'], $had[ $key ] ?? null ) : '',
					'before' => $usable ? self::before( $had[ $key ] ?? null ) : null,
					'listed' => isset( $on[ $key ] ),
				) + self::job_shown( $f['job'] );
			}, $found ) ),
			'note'    => $note,
		);
	}

	/** What speaks against a survey of somebody a person adds by hand; '' for nothing. They may still be added. */
	public function warning( array $inv ): string {
		$email = (string) $inv['email'];
		$had   = ZSV_Send_Once::on_record( array( $email ) );
		$mine  = $had[ ZSV_Send_Once::address_key( $email ) ] ?? null;
		$out   = self::left_out( $email, $mine );
		if ( '' !== $out || null === $had ) {
			return '' !== $out ? $out : self::unread_words();
		}
		$before = self::before( $mine );
		return $before && $before['ask'] ? $before['line'] : '';
	}

	/**
	 * Did a person leave this address out of surveys? The reason they gave, in a sentence; '' when nobody did.
	 *
	 * @param array|null $had The address in ZSV_Send_Once::on_record(): one that was excluded before reasons were kept.
	 */
	private static function left_out( string $email, ?array $had ): string {
		$state = ZSV_Exclusions::state( $email );
		if ( null === $state ) {
			return __( 'The site could not see whether they were left out of surveys.', 'zorderz' );
		}
		if ( 'held' === $state ) {
			/* translators: %s: the reason somebody gave */
			return sprintf( __( 'Left out of surveys: %s', 'zorderz' ), ZSV_Exclusions::reason( $email ) );
		}
		return 'none' === $state && $had && $had['excluded'] ? __( 'Left out of surveys on an earlier follow-up', 'zorderz' ) : '';
	}

	private static function unread_words(): string {
		return __( 'Who was surveyed before could not be checked this time.', 'zorderz' );
	}

	/**
	 * What is said beside a customer who is on a follow-up already. The last year comes first: an e-mail in it, else a
	 * follow-up opened in it, also when they were e-mailed long before.
	 *
	 * "The last year" is the business's own: the time between two surveys (ZSV_Settings::resurvey_cooldown_days()) and the
	 * time an address gets one e-mail in (ZSV_Send_Once::window_start()).
	 *
	 * @param array|null $had One address of ZSV_Send_Once::on_record(), or null for none.
	 * @return array{line:string,ask:bool,emailed:bool}|null ask: the page asks before it adds them; emailed: the site sends
	 *         them no e-mail now, whatever is answered. Null: on no follow-up.
	 */
	public static function before( ?array $had ): ?array {
		if ( ! $had || ( '' === $had['made'] && '' === $had['sent'] && ! $had['undated'] ) ) {
			return null;
		}
		$since   = ZSV_Survey_Manager::cooldown_start();
		$held    = $had['undated'] || $had['sent'] >= ZSV_Send_Once::window_start();   // no second e-mail goes
		$sent    = $held || $had['sent'] >= $since;
		$made    = $had['made'] >= $since;
		$emailed = $sent || ( ! $made && '' !== $had['sent'] );
		$at      = $emailed ? $had['sent'] : $had['made'];
		$batch   = $emailed ? $had['sent_batch'] : $had['made_batch'];
		$day     = '' !== $at ? ZSV_Settings::stamp_local( substr( $at, 0, 10 ) . ' 12:00:00', true ) : '';
		if ( '' === $day ) {
			$line = __( 'Surveyed before', 'zorderz' );
		} elseif ( $emailed ) {
			/* translators: %s: a day */
			$line = sprintf( __( 'Surveyed before, on %s', 'zorderz' ), $day );
		} else {
			/* translators: %s: a day */
			$line = sprintf( __( 'On a follow-up since %s, not emailed yet', 'zorderz' ), $day );
		}
		/* translators: %d: the number of a batch */
		$line .= $batch > 0 ? ' ' . sprintf( __( '(batch #%d)', 'zorderz' ), $batch ) : '';
		return array( 'line' => $line, 'ask' => $sent || $made, 'emailed' => $held );
	}

	/* ── on the list, and off it ────────────────────────────────── */

	/**
	 * @param int[] $ids    Jobs of this person's last search.
	 * @param bool  $anyway The page said who was surveyed before, and the person said yes: they are not asked again when the
	 *                      batch is looked over, unless something else is said of them by then.
	 * @return array{error?:string,picks?:array[]}
	 */
	public static function pick( array $ids, int $uid, bool $anyway = false ): array {
		$found = self::opened( get_transient( self::FOUND . $uid ) );
		$new   = array();
		foreach ( $ids as $id ) {
			if ( isset( $found[ $id ]['inv'], $found[ $id ]['job'] ) && is_email( (string) ( $found[ $id ]['inv']['email'] ?? '' ) ) ) {
				$new[] = $found[ $id ];
			}
		}
		if ( ! $new ) {
			return array( 'error' => __( 'That search is not there any more. Search again.', 'zorderz' ) );
		}
		$full = false;
		$had  = $anyway ? ZSV_Send_Once::on_record( array_map( static function ( $n ) { return (string) $n['inv']['email']; }, $new ) ) : null;
		$ok   = self::change( static function ( array $all ) use ( $new, $uid, $had, &$full ) {
			foreach ( $new as $n ) {
				$key    = ZSV_Send_Once::address_key( (string) $n['inv']['email'] );
				$before = self::before( $had[ $key ] ?? null );
				$said   = $before && $before['ask'] ? $before['line'] : '';
				$at     = null;
				foreach ( $all as $k => $p ) {
					if ( ZSV_Send_Once::address_key( (string) $p['inv']['email'] ) === $key ) {
						$at = $k;
					}
				}
				if ( null === $at ) {
					if ( count( $all ) >= self::MOST ) {
						$full = true;
						continue;
					}
					$all[] = array( 'inv' => $n['inv'], 'jobs' => array( $n['job'] ), 'by' => $uid, 'at' => time(), 'said' => $said );
					continue;
				}
				if ( ! in_array( (int) $n['job']['id'], array_map( 'intval', array_column( $all[ $at ]['jobs'], 'id' ) ), true ) ) {
					$all[ $at ]['jobs'][] = $n['job'];
				}
				if ( '' !== $said ) {
					$all[ $at ]['said'] = $said;
				}
			}
			return $all;
		} );
		if ( ! $ok ) {
			return array( 'error' => __( 'Somebody else is changing the list. Try again.', 'zorderz' ) );
		}
		/* translators: %d: how many customers the list holds */
		return $full ? array( 'error' => sprintf( __( 'The list is full: %d customers. Run a batch first.', 'zorderz' ), self::MOST ) ) : array( 'picks' => self::shown() );
	}

	/** Take one job off the list. */
	public static function unpick( int $id ): array {
		return self::change( static function ( array $all ) use ( $id ) { return self::without( $all, array( $id ) ); } )
			? array( 'picks' => self::shown() )
			: array( 'error' => __( 'Somebody else is changing the list. Try again.', 'zorderz' ) );
	}

	/* ── requests ───────────────────────────────────────────────── */

	/** The survey list's own question (ZSV_Dashboard::can_see). */
	private static function guard(): int {
		check_ajax_referer( ZSV_NONCE, 'nonce' );
		$uid = get_current_user_id();
		if ( ! ZSV_Dashboard::can_see( $uid ) ) {
			wp_send_json_error( 'Unauthorized' );
		}
		return $uid;
	}

	private static function answer( array $r ): void {
		if ( isset( $r['error'] ) ) {
			wp_send_json_error( $r['error'] );
		}
		wp_send_json_success( $r );
	}

	public static function ajax_find(): void {
		$uid = self::guard();
		$q   = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::guard().
		self::answer( ( new ZSV_Survey_Manager() )->picks()->find( $q, $uid ) );
	}

	public static function ajax_pick(): void {
		$uid = self::guard();
		$ids = isset( $_POST['ids'] ) ? array_filter( array_map( 'intval', (array) $_POST['ids'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::guard(); each is cast to int.
		self::answer( self::pick( $ids, $uid, ! empty( $_POST['anyway'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above; only whether it is there is read.
	}

	public static function ajax_unpick(): void {
		self::guard();
		self::answer( self::unpick( isset( $_POST['id'] ) ? (int) $_POST['id'] : 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::guard(); cast to int.
	}

	public static function ajax_picks(): void {
		self::guard();
		self::answer( array( 'picks' => self::shown() ) );
	}
}
