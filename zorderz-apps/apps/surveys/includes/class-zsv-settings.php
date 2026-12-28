<?php
/**
 * Zorderz Surveys — settings + identity resolution.
 *
 * Everything that would differ between businesses lives here as configuration, read
 * from a Core service or the business's option/filter:
 *
 *   - the SURVEY OPERATOR (a Party user + a configurable author-match pattern),
 *   - the company EXCLUSION list (admin-managed, EMPTY by default),
 *   - the REVIEW DESTINATION + routing rule (from Business Profile),
 *   - the lifecycle RULES (grace windows, resurvey/cooldown) + the SAFETY FLOOR,
 *   - the WORK-CATEGORY vocabulary (Item Engine filter, generic fallback),
 *   - the status-CLASSIFIER vocabulary (generic, filterable),
 *   - the SENDER identity (Business Profile).
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_Settings {

	/**
	 * A moment, or its day alone, as the business writes it, for the notes Surveys leaves in the CRM and for its pages:
	 * the site's own date and time formats (Settings → General) in the site's zone. "M j, Y" and "g:i A" when the site has
	 * none. Nothing reads it back.
	 */
	public static function stamp( ?int $ts = null, bool $day_only = false ): string {
		$df = function_exists( 'get_option' ) ? trim( (string) get_option( 'date_format', '' ) ) : '';
		$tf = function_exists( 'get_option' ) ? trim( (string) get_option( 'time_format', '' ) ) : '';
		$f  = ( '' !== $df ? $df : 'M j, Y' ) . ( $day_only ? '' : ' ' . ( '' !== $tf ? $tf : 'g:i A' ) );
		return function_exists( 'wp_date' ) ? (string) wp_date( $f, $ts ) : gmdate( $f, null === $ts ? time() : $ts );
	}

	/** stamp() for a time as the survey rows keep it ('Y-m-d H:i:s' in the site's zone); anything else is given back as it is. */
	public static function stamp_local( string $local, bool $day_only = false ): string {
		if ( 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $local ) ) {
			return $local;
		}
		try {
			$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
			return self::stamp( ( new DateTimeImmutable( $local, $tz ) )->getTimestamp(), $day_only );
		} catch ( \Throwable $e ) {
			return $local;
		}
	}

	/** A short day for a list ("Nov 12" in English; the format is translatable, so a language may put the day first). */
	public static function short_day( int $ts ): string {
		/* translators: a PHP date format for a short day: month and day ("M j" gives "Nov 12"; "j M" gives "12 Nov") */
		$f = function_exists( '_x' ) ? (string) _x( 'M j', 'short day format', 'zorderz' ) : 'M j';
		return function_exists( 'wp_date' ) ? (string) wp_date( $f, $ts ) : gmdate( $f, $ts );
	}

	/** A short day and the time of day, in the site's time format ("g:i A" when the site has none). */
	public static function short_stamp( int $ts ): string {
		$tf = function_exists( 'get_option' ) ? trim( (string) get_option( 'time_format', '' ) ) : '';
		$tf = '' !== $tf ? $tf : 'g:i A';
		return self::short_day( $ts ) . ', ' . ( function_exists( 'wp_date' ) ? (string) wp_date( $tf, $ts ) : gmdate( $tf, $ts ) );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * Core-service accessors (Connections layer). Fail loudly (return null)
	 * rather than fabricate a client from copied credentials.
	 * ────────────────────────────────────────────────────────────────── */

	/** @return object|null Billing provider client, or null when unavailable/unconfigured. */
	public static function billing() {
		if ( ! class_exists( 'ZDZ_Core_Freshbooks' ) ) {
			return null;
		}
		$fb = new ZDZ_Core_Freshbooks();
		return $fb->is_configured() ? $fb : null;
	}

	/** @return object|null CRM client, or null when unavailable/unconfigured. */
	public static function crm() {
		if ( ! class_exists( 'ZDZ_Core_Nutshell' ) ) {
			return null;
		}
		$ns = new ZDZ_Core_Nutshell();
		return $ns->is_configured() ? $ns : null;
	}

	/** @return object|null Review-bridge client, or null when unavailable/unconfigured. */
	public static function review_bridge() {
		if ( ! class_exists( 'ZDZ_Core_ReviewBridge' ) ) {
			return null;
		}
		$b = new ZDZ_Core_ReviewBridge();
		return $b->is_configured() ? $b : null;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * Sender identity — from the Business Profile.
	 * ────────────────────────────────────────────────────────────────── */

	/**
	 * @return array{email:string,name:string} The 'surveys' sending identity, with a
	 *   graceful fall back to the site's default sender / admin email.
	 */
	public static function sender(): array {
		if ( class_exists( 'ZDZ_Business_Profile' ) ) {
			$s = ZDZ_Business_Profile::sender( 'surveys' );
			if ( is_array( $s ) && ! empty( $s['email'] ) ) {
				return array( 'email' => (string) $s['email'], 'name' => (string) ( $s['name'] ?? '' ) );
			}
		}
		return array(
			'email' => (string) get_option( 'admin_email' ),
			'name'  => (string) get_bloginfo( 'name' ),
		);
	}

	/* ─────────────────────────────────────────────────────────────────
	 * The SURVEY OPERATOR: who makes the survey calls is a setting.
	 *
	 * An operator is: (a) a configurable Party USER (the person who works the
	 * survey calls and whose CRM-logged notes we read), and (b) a configurable
	 * author-MATCH pattern used to recognise that operator's notes in the CRM.
	 * ────────────────────────────────────────────────────────────────── */

	/** @return int The operator's WP/Party user id (0 = unset). */
	public static function operator_user_id(): int {
		return (int) get_option( 'zsv_operator_user_id', 0 );
	}

	/** @return string The operator's configured display name (may be blank). */
	public static function operator_name(): string {
		$name = trim( (string) get_option( 'zsv_operator_name', '' ) );
		if ( '' === $name ) {
			$uid = self::operator_user_id();
			if ( $uid > 0 ) {
				$u = get_userdata( $uid );
				if ( $u ) {
					$name = $u->display_name;
				}
			}
		}
		return $name;
	}

	/**
	 * The case-insensitive substring used to recognise the operator's authored
	 * activities/notes in the CRM. Configurable via option/filter; defaults to the
	 * operator's first name (lowercased) so a business that only sets the operator
	 * user gets sensible matching without a second field. Empty = match nothing
	 * (i.e. treat every reached note as the operator's — see is_operator_author()).
	 *
	 * @return string Lowercased match fragment, or '' when unconfigured.
	 */
	public static function operator_match_pattern(): string {
		$pat = strtolower( trim( (string) get_option( 'zsv_operator_match', '' ) ) );
		if ( '' === $pat ) {
			$name = self::operator_name();
			if ( '' !== $name ) {
				$parts = preg_split( '/\s+/', $name );
				$pat   = strtolower( (string) ( $parts[0] ?? '' ) );
			}
		}
		/**
		 * Filter the operator author-match fragment.
		 *
		 * @param string $pat Lowercased substring matched against a CRM note author.
		 */
		return (string) apply_filters( 'zsv_operator_match_pattern', $pat );
	}

	/**
	 * Does this author string belong to the configured survey operator?
	 *
	 * When a match pattern is configured, match on it (case-insensitive substring).
	 * When NONE is configured, fall back to matching the operator's full display
	 * name; if that is blank too, no author qualifies (the business must configure an
	 * operator before operator-note sync does anything) — we never guess.
	 *
	 * @param string $author Author/display name from a CRM activity or note.
	 * @return bool
	 */
	public static function is_operator_author( string $author ): bool {
		$author = strtolower( trim( $author ) );
		if ( '' === $author ) {
			return false;
		}
		$pat = self::operator_match_pattern();
		if ( '' !== $pat ) {
			return strpos( $author, $pat ) !== false;
		}
		$name = strtolower( self::operator_name() );
		return ( '' !== $name && strpos( $author, $name ) !== false );
	}

	/**
	 * The CRM user stub to auto-assign new survey leads to (the operator).
	 * Explicit numeric CRM user id wins; otherwise the operator name is resolved by
	 * the caller against the CRM roster. Never blocks lead creation.
	 *
	 * @return int CRM user id, or 0 when unset (name-resolution handled by the CRM adapter).
	 */
	public static function operator_crm_user_id(): int {
		return (int) get_option( 'zsv_operator_crm_user_id', 0 );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * Company EXCLUSION list: the business's own, empty until it adds to it.
	 * ────────────────────────────────────────────────────────────────── */

	/**
	 * @return string[] Lowercased name/email fragments to exclude from surveys.
	 *   A business adds its own in the settings or on the filter.
	 */
	public static function excluded_companies(): array {
		$raw = get_option( 'zsv_excluded_companies', array() );
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[\r\n,]+/', $raw );
		}
		$out = array();
		foreach ( (array) $raw as $frag ) {
			$frag = strtolower( trim( (string) $frag ) );
			if ( '' !== $frag ) {
				$out[] = $frag;
			}
		}
		/**
		 * Filter the survey exclusion list. Empty by default.
		 *
		 * @param string[] $out Lowercased match fragments.
		 */
		return (array) apply_filters( 'zsv_excluded_companies', $out );
	}

	/** @return string The CRM tag of a contact who asked not to be surveyed (ZSV_Lead::read()); '' = the business has none, and the CRM is asked about nobody before a survey. */
	public static function do_not_survey_tag(): string {
		return trim( (string) get_option( 'zsv_do_not_survey_tag', 'Do Not Survey' ) );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * Lines a person types into a box, or a pack brings as a list.
	 * ────────────────────────────────────────────────────────────────── */

	/** The most lines one such setting keeps, and the longest. */
	const LINES_MAX  = 200;
	const LINE_CHARS = 120;

	/** A stored list as clean lines: trimmed, no empties, no doubles, not longer than a line may be. */
	public static function lines( string $option ): array {
		$raw = get_option( $option, array() );
		$raw = is_string( $raw ) ? preg_split( '/[\r\n]+/', $raw ) : $raw;
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $v ) {
			$v = is_scalar( $v ) ? trim( (string) preg_replace( '/\s+/', ' ', (string) $v ) ) : '';
			if ( '' !== $v && strlen( $v ) <= 4 * self::LINE_CHARS && count( $out ) < self::LINES_MAX ) {
				$out[ strtolower( $v ) ] = $v;
			}
		}
		return array_values( $out );
	}

	/** A switch that is on until somebody turns it off ('0' is kept for off: a stored false reads as "never set"). */
	private static function on_unless_off( string $option ): bool {
		$v = get_option( $option, '1' );
		return ! in_array( is_scalar( $v ) ? strtolower( trim( (string) $v ) ) : '1', array( '', '0', 'off', 'no', 'false' ), true );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * TASKS from call notes (ZSV_Tasks).
	 * ────────────────────────────────────────────────────────────────── */

	/** @return bool Does a call note that tells of a problem make a task for the salesperson? Yes, unless it is switched off. */
	public static function auto_tasks(): bool {
		return (bool) apply_filters( 'zsv_auto_tasks', self::on_unless_off( 'zsv_auto_tasks' ) );
	}

	/** @return bool Is the survey operator told, once for each, of follow-ups that wait too long? Yes, unless it is switched off. */
	public static function waiting_notice(): bool {
		return (bool) apply_filters( 'zsv_waiting_notice', self::on_unless_off( 'zsv_waiting_notice' ) );
	}

	/** @return int Who gets such a task when the job names no salesperson the site knows (0: the first administrator). */
	public static function task_fallback_user(): int {
		return (int) get_option( 'zsv_task_fallback_user_id', 0 );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * THE LEAD IN THE CRM: its title, its tag, its pipeline, and the words an earlier survey is known by.
	 * ────────────────────────────────────────────────────────────────── */

	/** @return string The pattern of a follow-up's title in the CRM (ZSV_Lead::title()): {kind}, {customer}, {town}, {date}. */
	public static function lead_title(): string {
		$own = trim( (string) get_option( 'zsv_lead_title', '' ) );
		return '' !== $own ? $own : self::default_lead_title();
	}

	public static function default_lead_title(): string {
		/* translators: a CRM lead's title. Keep {kind}, {customer} and {town} as they are; the part in square brackets is left out when the town is not known */
		return __( 'Satisfaction follow-up: {kind} for {customer}[ in {town}]', 'zorderz' );
	}

	/** @return string A tag put on every follow-up's lead and on its new contact; {date} is the day. '' = none. */
	public static function lead_tag(): string {
		return trim( (string) get_option( 'zsv_lead_tag', '' ) );
	}

	/**
	 * @return array<string,string> kind of work (lower case) => the CRM's name or number of a pipeline; '' => the one for
	 *   every other kind. Empty: the CRM's own default.
	 */
	public static function pipelines(): array {
		$out = array();
		foreach ( (array) get_option( 'zsv_pipelines', array() ) as $kind => $name ) {
			$name = is_scalar( $name ) ? trim( (string) $name ) : '';
			if ( '' !== $name ) {
				$out[ strtolower( trim( (string) $kind ) ) ] = $name;
			}
		}
		return (array) apply_filters( 'zsv_pipelines', $out );
	}

	/**
	 * @return string[] Words by which a lead in the CRM is known as an earlier survey, lower case: this app's own, and
	 *   those of whatever the business used before.
	 */
	public static function earlier_survey_words(): array {
		$own = array_merge( array( 'satisfaction follow-up', 'satisfaction survey' ), self::lines( 'zsv_earlier_survey_words' ) );
		return array_values( array_unique( array_map( 'strtolower', $own ) ) );
	}

	/** @return string[] How a note begins that says somebody was left out of surveys: this app's own, and older ones. */
	public static function exclusion_markers(): array {
		return array_merge( array( ZSV_Survey_Manager::EXCLUSION_MARKER ), self::lines( 'zsv_exclusion_markers' ) );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * WHOM A BATCH TAKES: companies left out, and the choice among the rest (ZSV_Screening, ZSV_Choice).
	 * ────────────────────────────────────────────────────────────────── */

	/**
	 * @return string 'off': companies are surveyed like everybody; 'rules': one known by its name is left out;
	 *   'ai': the same, and the Ai is asked about those the rules cannot tell.
	 */
	public static function company_screen(): string {
		$v = (string) get_option( 'zsv_company_screen', 'off' );
		return in_array( $v, array( 'off', 'rules', 'ai' ), true ) ? $v : 'off';
	}

	/** Words in a customer's NAME that make it an organisation's, unless the business keeps its own list. */
	const COMPANY_WORDS = array(
		'llc', 'l.l.c', 'inc', 'incorporated', 'corp', 'corporation', 'ltd', 'limited', 'llp', 'gmbh', 'plc', 'company',
		'homeowners association', "homeowner's association", 'condo association', 'community association', 'owners association',
		'association', 'property management', 'properties', 'management', 'realty', 'real estate', 'rentals', 'leasing',
		'apartments', 'church', 'chapel', 'ministries', 'temple', 'synagogue', 'mosque', 'school', 'academy', 'college',
		'university', 'district', 'hotel', 'motel', 'resort', 'hospital', 'clinic', 'dental', 'medical', 'restaurant', 'cafe',
		'salon', 'bank', 'credit union', 'insurance', 'foundation', 'enterprises', 'holdings', 'construction', 'contracting',
		'builders', 'maintenance', 'city of', 'county of',
	);

	/** Mail providers private people use: an address there says the customer is a person, unless the name says otherwise. */
	const HOUSEHOLD_DOMAINS = array(
		'aol.com', 'att.net', 'btinternet.com', 'charter.net', 'comcast.net', 'cox.net', 'earthlink.net', 'fastmail.com',
		'free.fr', 'frontier.com', 'gmail.com', 'gmx.com', 'gmx.de', 'googlemail.com', 'hotmail.com', 'icloud.com', 'juno.com',
		'libero.it', 'live.com', 'mac.com', 'mail.com', 'me.com', 'msn.com', 'netzero.net', 'orange.fr', 'outlook.com', 'pm.me',
		'proton.me', 'protonmail.com', 'rocketmail.com', 'sbcglobal.net', 'shaw.ca', 't-online.de', 'verizon.net', 'web.de',
		'windstream.net', 'yahoo.ca', 'yahoo.co.uk', 'yahoo.com', 'ymail.com',
	);

	/** @return string[] Lower case. */
	public static function company_words(): array {
		$own = self::lines( 'zsv_company_words' );
		return array_map( 'strtolower', (array) apply_filters( 'zsv_company_words', $own ? $own : self::COMPANY_WORDS ) );
	}

	/** @return string[] Lower case, without an @. */
	public static function household_domains(): array {
		$own = self::lines( 'zsv_household_domains' );
		return array_map( static function ( $d ) { return ltrim( strtolower( (string) $d ), '@' ); }, (array) apply_filters( 'zsv_household_domains', $own ? $own : self::HOUSEHOLD_DOMAINS ) );
	}

	/** @return string What the Ai is told of the business before it is asked who is a company; '' = its name alone. */
	public static function company_about(): string {
		return trim( (string) get_option( 'zsv_company_about', '' ) );
	}

	/** @return bool Does a batch spread over salespeople, towns and kinds of work? Yes; off, it goes by the list, the newest first. */
	public static function spread(): bool {
		return (bool) apply_filters( 'zsv_spread', self::on_unless_off( 'zsv_spread' ) );
	}

	/** @return float An invoice of at least this much counts as a larger job and goes first among equals (0: none does). */
	public static function large_job(): float {
		$v = get_option( 'zsv_large_job', 0 );
		return is_numeric( $v ) ? max( 0.0, (float) $v ) : 0.0;
	}

	/** @return string A word whose customers a batch takes first, unless the page says another; '' = none. */
	public static function prefer_word(): string {
		return trim( (string) get_option( 'zsv_prefer_word', '' ) );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * REVIEW DESTINATION + routing: the review links come from the Business
	 * Profile, and settings decide which one a customer is sent.
	 * ────────────────────────────────────────────────────────────────── */

	/** @return string Primary (deep-link) review URL, from Business Profile. */
	public static function review_url_primary(): string {
		if ( class_exists( 'ZDZ_Business_Profile' ) ) {
			$u = (string) ZDZ_Business_Profile::get( 'web.review_google', '' );
			if ( '' !== $u ) {
				return $u;
			}
		}
		return (string) get_option( 'zsv_review_url_primary', '' );
	}

	/**
	 * The name of the site the primary review page is on, as a note would write it: "google" for the Business
	 * Profile's Google page, else the main word of the page's address ("reviews.example.com" is "example").
	 *
	 * @return string '' while the business has no primary review page.
	 */
	public static function review_site_name(): string {
		$url = self::review_url_primary();
		if ( '' === $url ) {
			return '';
		}
		if ( class_exists( 'ZDZ_Business_Profile' ) && (string) ZDZ_Business_Profile::get( 'web.review_google', '' ) === $url ) {
			return 'google';
		}
		$host  = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$parts = explode( '.', $host );
		$n     = count( $parts );
		if ( $n < 2 ) {
			return '';
		}
		if ( preg_match( '/(?:^|\.)(?:g\.page|goo\.gl|g\.co)$/', $host ) ) {
			return 'google'; // its own short links
		}
		$name = $n > 2 && strlen( $parts[ $n - 2 ] ) <= 3 ? $parts[ $n - 3 ] : $parts[ $n - 2 ]; // example.co.uk
		$name = 'www' === $name ? $parts[ $n - 2 ] : $name;
		return strlen( $name ) > 2 ? $name : ''; // "no x" is found inside other words
	}

	/** @return string Custom (star-rating page) review URL, from Business Profile. */
	public static function review_url_custom(): string {
		if ( class_exists( 'ZDZ_Business_Profile' ) ) {
			$u = (string) ZDZ_Business_Profile::get( 'web.review_page', '' );
			if ( '' !== $u ) {
				return $u;
			}
		}
		return (string) get_option( 'zsv_review_url_custom', '' );
	}

	/**
	 * Where a customer can have left a review, for a person who records one: the site of the primary page, the business's
	 * own rating page, and "another place".
	 *
	 * @return array<string,string> what the row keeps => its name on the page
	 */
	public static function review_places(): array {
		$out  = array();
		$site = self::review_site_name();
		if ( '' !== $site ) {
			$out[ substr( sanitize_key( $site ), 0, 30 ) ] = 'google' === $site ? 'Google' : ucfirst( $site );
		}
		$own = strtolower( (string) wp_parse_url( self::review_url_custom(), PHP_URL_HOST ) );
		if ( '' !== $own ) {
			$out['own_page'] = (string) preg_replace( '/^www\./', '', $own );
		}
		unset( $out[''] );
		return $out + array( 'other' => __( 'Another place', 'zorderz' ) );
	}

	/**
	 * The review-routing rule:
	 *   'auto'        — deep-link for the configured domains, custom page otherwise;
	 *   'primary_only'— always the primary review URL;
	 *   'custom_only' — always the custom review URL;
	 *   'off'         — no review link at all.
	 *
	 * @return string
	 */
	public static function review_routing(): string {
		$mode  = (string) get_option( 'zsv_review_routing', 'auto' );
		$valid = array( 'auto', 'primary_only', 'custom_only', 'off' );
		return in_array( $mode, $valid, true ) ? $mode : 'auto';
	}

	/**
	 * Email domains that receive the PRIMARY (deep-link) review destination under the
	 * 'auto' rule. Empty until the business names some, so no address family decides
	 * anything by itself.
	 *
	 * @return string[] Lowercased email domains the business opts in (e.g. a large
	 *   mailbox provider's domain).
	 */
	public static function review_deeplink_domains(): array {
		$raw = get_option( 'zsv_review_deeplink_domains', array() );
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[\r\n,\s]+/', $raw );
		}
		$out = array();
		foreach ( (array) $raw as $d ) {
			$d = strtolower( ltrim( trim( (string) $d ), '@' ) );
			if ( '' !== $d ) {
				$out[] = $d;
			}
		}
		return (array) apply_filters( 'zsv_review_deeplink_domains', $out );
	}

	/**
	 * Resolve the review destination for a recipient. `operator_status` may force the
	 * custom page (e.g. a "no primary account" outcome): a status the business's note
	 * vocabulary decides, never a mail domain.
	 *
	 * @param string $email           Recipient email.
	 * @param string $operator_status Parsed operator status for this lead.
	 * @return array{url:string,channel:string} channel ∈ deep_link|custom|none.
	 */
	public static function resolve_review_destination( string $email, string $operator_status = '' ): array {
		$mode = self::review_routing();
		if ( 'off' === $mode ) {
			return array( 'url' => '', 'channel' => 'none' );
		}

		$primary = self::review_url_primary();
		$custom  = self::review_url_custom();

		// A "no primary review account" outcome always uses the custom page.
		if ( 'no_primary_account' === $operator_status && '' !== $custom ) {
			return array( 'url' => $custom, 'channel' => 'custom' );
		}

		if ( 'primary_only' === $mode ) {
			return $primary !== '' ? array( 'url' => $primary, 'channel' => 'deep_link' ) : array( 'url' => $custom, 'channel' => 'custom' );
		}
		if ( 'custom_only' === $mode ) {
			return $custom !== '' ? array( 'url' => $custom, 'channel' => 'custom' ) : array( 'url' => $primary, 'channel' => 'deep_link' );
		}

		// 'auto': deep-link for configured domains, custom page otherwise.
		$domain = strtolower( substr( strrchr( strtolower( trim( $email ) ), '@' ) ?: '', 1 ) );
		if ( '' !== $primary && $domain !== '' && in_array( $domain, self::review_deeplink_domains(), true ) ) {
			return array( 'url' => $primary, 'channel' => 'deep_link' );
		}
		if ( '' !== $custom ) {
			return array( 'url' => $custom, 'channel' => 'custom' );
		}
		return $primary !== '' ? array( 'url' => $primary, 'channel' => 'deep_link' ) : array( 'url' => '', 'channel' => 'none' );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * THE REVIEW E-MAIL's own words.
	 * ────────────────────────────────────────────────────────────────── */

	/** Where this business's words are kept (the settings screen; an Identity Pack's voice.yml, surveys.invite). */
	const INVITE_OPTION = 'zsv_invite_words';

	/** What a business may word itself, and the most characters each may have. */
	const INVITE_WORDS = array( 'subject' => 150, 'message' => 600, 'button_review' => 60, 'button_rate' => 60, 'signoff' => 150, 'subject_rate' => 150, 'message_rate' => 600, 'no_account' => 300, 'last_line' => 300 );

	/** Core's words for the review e-mail, placeholders in. */
	public static function invite_defaults(): array {
		return array(
			/* translators: %s: business trading name */
			'subject'       => sprintf( __( '%s: how did we do?', 'zorderz' ), '{business}' ),
			/* translators: %s: business trading name */
			'message'       => sprintf( __( 'Thanks for choosing %s. Would you take a moment to tell us how it went?', 'zorderz' ), '{business}' ),
			'button_review' => __( 'Leave a review', 'zorderz' ),
			'button_rate'   => __( 'Rate your experience', 'zorderz' ),
			'signoff'       => '',
			'subject_rate'  => '',
			'message_rate'  => '',
			'no_account'    => '',
			'last_line'     => '',
		);
	}

	/**
	 * The words of the review e-mail: subject, message (after the greeting), the button (button_review when it leads to
	 * the primary review page, button_rate for the business's own rating page), and the sign-off under it (none unless
	 * the business writes one). An e-mail to the business's own rating page may have a subject and a message of its own
	 * (subject_rate, message_rate; blank: the same ones), and one more sentence for a customer who has no account at the
	 * primary site (no_account). last_line stands in small letters at the very end. In any of them {business} is the
	 * trading name and {work} is what was done, as a short phrase (ZSV_Invite::work()). Core's words, with the business's
	 * over them.
	 *
	 * @return array<string,string> The parts of INVITE_WORDS. Plain text, placeholders in.
	 */
	public static function invite_words(): array {
		$words = self::with_invite_words( self::invite_defaults(), get_option( self::INVITE_OPTION, array() ) );
		return self::with_invite_words( $words, apply_filters( 'zsv_invite_words', $words ) );
	}

	/** $words with those of $own over them that can be used. */
	private static function with_invite_words( array $words, $own ): array {
		foreach ( is_array( $own ) ? array_intersect_key( $own, $words ) : array() as $k => $v ) {
			$w = self::invite_word( $k, $v );
			if ( null !== $w && '' !== $w ) {
				$words[ $k ] = $w;
			}
		}
		return $words;
	}

	/** One of them, checked: plain text on one line, not longer than it may be. '' is "Core's word"; null is not usable. */
	public static function invite_word( string $key, $v ): ?string {
		if ( ! is_scalar( $v ) || ! isset( self::INVITE_WORDS[ $key ] ) ) {
			return null;
		}
		$v = trim( (string) $v );
		$n = function_exists( 'mb_strlen' ) ? mb_strlen( $v, 'UTF-8' ) : strlen( $v );
		return $n > self::INVITE_WORDS[ $key ] || preg_match( '/[<>\x00-\x1F\x7F]/', $v ) ? null : $v;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * THE BUSINESS'S OWN RATING PAGE: five star links, and what the link fills in there.
	 * ────────────────────────────────────────────────────────────────── */

	/** @return bool Does the e-mail to the own rating page show five star buttons instead of one? */
	public static function rating_stars(): bool {
		return ! empty( get_option( 'zsv_rating_stars', false ) );
	}

	/** What a link to the rating page may fill in, by the page's own field names. Core names none. */
	const RATING_FIELDS = array( 'stars', 'name', 'email', 'kind' );
	const FIELD_NAME    = '/\A[A-Za-z0-9_\[\].-]{1,80}\z/';

	/** @return array<string,string> what => the page's name for it; one that is not named is not sent. */
	public static function rating_fields(): array {
		$out = array();
		$own = get_option( 'zsv_rating_fields', array() );
		foreach ( self::RATING_FIELDS as $k ) {
			$v = is_array( $own ) && is_scalar( $own[ $k ] ?? null ) ? trim( (string) $own[ $k ] ) : '';
			if ( 1 === preg_match( self::FIELD_NAME, $v ) ) {
				$out[ $k ] = $v;
			}
		}
		return $out;
	}

	/** @return string How the number of stars is written in that link: 'number' (5) or 'symbols' (five star signs). */
	public static function rating_stars_as(): string {
		return 'symbols' === (string) get_option( 'zsv_rating_stars_as', 'number' ) ? 'symbols' : 'number';
	}

	/* ─────────────────────────────────────────────────────────────────
	 * LIFECYCLE RULES + the SAFETY FLOOR.
	 * ────────────────────────────────────────────────────────────────── */

	/** How long a follow-up stays open before the daily look at it, unless the business sets its own: a week. */
	const GRACE_HOURS = 168;

	/** @return int The same, for a customer who is still to be called again (left_vm, needs_attention). */
	public static function grace_hours_callback(): int {
		return (int) apply_filters( 'zsv_grace_hours_callback', (int) get_option( 'zsv_grace_hours_callback', self::GRACE_HOURS ) );
	}

	/** @return int The same, for every other follow-up. */
	public static function grace_hours_default(): int {
		return (int) apply_filters( 'zsv_grace_hours_default', (int) get_option( 'zsv_grace_hours_default', self::GRACE_HOURS ) );
	}

	/** @return int Resurvey cooldown (days): a customer surveyed within this window is skipped. */
	public static function resurvey_cooldown_days(): int {
		return (int) apply_filters( 'zsv_resurvey_cooldown_days', (int) get_option( 'zsv_resurvey_cooldown_days', 365 ) );
	}

	/** One review e-mail per address: the days it holds for unless the business sets others, the least, and the most. */
	const ONCE_DAYS       = 365;
	const ONCE_DAYS_FLOOR = 180;
	const ONCE_DAYS_MAX   = 3650;

	/**
	 * @return int Days a review e-mail to an ADDRESS keeps every other follow-up with that address from being
	 *   e-mailed (ZSV_Send_Once). 365 by default. A business may make it longer or shorter, never under 180:
	 *   neither a stored value nor the filter goes below the floor.
	 */
	public static function once_per_address_days(): int {
		$n = get_option( 'zsv_once_per_address_days', self::ONCE_DAYS );
		$n = apply_filters( 'zsv_once_per_address_days', is_numeric( $n ) ? (int) $n : self::ONCE_DAYS );
		return max( self::ONCE_DAYS_FLOOR, min( self::ONCE_DAYS_MAX, is_numeric( $n ) ? (int) $n : self::ONCE_DAYS ) );
	}

	/** The oldest copy of the site's own that may stand in for the billing system, in days: the default and the most. */
	const COPY_AGE_DAYS     = 14;
	const COPY_AGE_DAYS_MAX = 30;

	/**
	 * @return bool Does a batch read the site's own copies (ZSV_Copies) before the billing system? Yes unless it is
	 *   switched off. Where the apps that keep the copies are not there, or keep none, it changes nothing.
	 */
	public static function copies_first(): bool {
		$v = get_option( 'zsv_copies_first', '1' );
		$v = is_scalar( $v ) ? strtolower( trim( (string) $v ) ) : '1';
		return (bool) apply_filters( 'zsv_copies_first', ! in_array( $v, array( '', '0', 'off', 'no', 'false' ), true ) );
	}

	/** @return int Days: a copy older than this is not used, whatever the billing system does (1..30, default 14). */
	public static function copy_max_age_days(): int {
		$n = get_option( 'zsv_copy_max_age_days', self::COPY_AGE_DAYS );
		$n = apply_filters( 'zsv_copy_max_age_days', is_numeric( $n ) ? (int) $n : self::COPY_AGE_DAYS );
		return max( 1, min( self::COPY_AGE_DAYS_MAX, is_numeric( $n ) ? (int) $n : self::COPY_AGE_DAYS ) );
	}

	/** @return bool May a customer nobody has called yet be e-mailed? No, unless the business switches it on. */
	public static function email_without_call(): bool {
		return (bool) apply_filters( 'zsv_email_without_call', (bool) get_option( 'zsv_email_without_call', false ) );
	}

	/** @return int Billing fetch lookback window (days). */
	public static function fetch_lookback_days(): int {
		return (int) apply_filters( 'zsv_fetch_lookback_days', (int) get_option( 'zsv_fetch_lookback_days', 90 ) );
	}

	/** @return int Batch size (clamped 1..50). */
	public static function batch_size(): int {
		$n = (int) get_option( 'zsv_batch_size', 10 );
		return max( 1, min( 50, $n ) );
	}

	/**
	 * SAFETY FLOOR — the optional, off-by-default policy that lets the auto-closer
	 * close genuinely-satisfied leads as "Won" without a human. It NEVER reaches a
	 * status that still needs review (see ZSV_Survey_Manager::can_system_close_won);
	 * this flag only widens from "escalate everything" to "auto-close satisfied".
	 *
	 * @return bool Default FALSE.
	 */
	public static function allow_system_close_won(): bool {
		return (bool) apply_filters( 'zsv_allow_system_close_won', (bool) get_option( 'zsv_allow_system_close_won', false ) );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * WORK CATEGORIES, and what the work is called when the invoice does not say.
	 * ────────────────────────────────────────────────────────────────── */

	/**
	 * The kinds of work a follow-up is tagged with, in order of priority: the first one the invoice's words name is it, and
	 * the last is for everything else. A business names its own in the settings, in its pack, or on the
	 * `zdz_survey_work_categories` filter. A kind is known by its own name, or by the words after a colon: a comma
	 * between two that are each enough, a plus sign between those that are needed together
	 * ("Lamp repair: lamp + repair, lamp + new cord").
	 *
	 * @return array<string,array[]> its name => the ways it is known: each a list of words (lower case) that must all be there.
	 */
	public static function work_kinds(): array {
		$default = array(
			__( 'Repair', 'zorderz' ),
			__( 'Installation', 'zorderz' ),
			__( 'Service', 'zorderz' ),
			__( 'Other', 'zorderz' ),
		);
		$own  = self::lines( 'zsv_work_categories' );
		$cats = apply_filters( 'zdz_survey_work_categories', $own ? $own : $default );
		$read = static function ( array $list ): array {
			$out = array();
			foreach ( $list as $c ) {
				$p    = is_scalar( $c ) ? explode( ':', (string) $c, 2 ) : array( '' );
				$name = trim( $p[0] );
				$ways = array();
				foreach ( explode( ',', strtolower( '' !== trim( $p[1] ?? '' ) ? $p[1] : $name ) ) as $way ) {
					$words = array_values( array_filter( array_map( 'trim', isset( $p[1] ) ? explode( '+', $way ) : array( $way ) ), 'strlen' ) );
					if ( $words ) {
						$ways[] = $words;
					}
				}
				if ( '' !== $name ) {
					$out[ $name ] = $ways;
				}
			}
			return $out;
		};
		$out = is_array( $cats ) ? $read( $cats ) : array();
		return $out ? $out : $read( $default );
	}

	/** @return string[] Their names, in the same order. */
	public static function work_categories(): array {
		return array_map( 'strval', array_keys( self::work_kinds() ) );
	}

	/**
	 * What the work is called when no invoice line says: the business's own words from the
	 * settings, else "your recent service".
	 *
	 * @return string
	 */
	public static function generic_work_phrase(): string {
		$phrase = (string) get_option( 'zsv_generic_work_phrase', '' );
		if ( '' === $phrase ) {
			$phrase = __( 'your recent service', 'zorderz' );
		}
		return (string) apply_filters( 'zdz_survey_generic_work_phrase', $phrase );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * STATUS-CLASSIFIER vocabulary: filterable word lists. The closed outcome set
	 * is the platform's; the PHRASES that map onto it are the business's own.
	 * Core ships plain English defaults; a business replaces any list from its Identity
	 * Pack or the filters.
	 * ────────────────────────────────────────────────────────────────── */

	/** Where an Identity Pack (voice.yml, surveys.status_vocabulary) keeps this business's phrase lists. */
	const VOCABULARY_OPTION = 'zsv_status_vocabulary';

	/** Where an Identity Pack (voice.yml, surveys.note_reading) keeps how this business's notes are read. */
	const READING_OPTION = 'zsv_note_reading';

	/** The most phrases one list may hold, and the longest phrase. */
	const WORDS_MAX       = 200;
	const WORD_LENGTH_MAX = 80;

	/**
	 * A phrase list as the note reader uses it: lower case, single spaces, no empties, no
	 * duplicates, at most WORDS_MAX phrases of at most WORD_LENGTH_MAX characters. Pure.
	 *
	 * @param mixed $list
	 * @return string[]
	 */
	public static function clean_words( $list ): array {
		$out = array();
		foreach ( is_array( $list ) ? $list : array() as $w ) {
			if ( ! is_scalar( $w ) ) {
				continue;
			}
			$w = str_replace( array( "\xE2\x80\x99", "\xE2\x80\x98" ), "'", (string) $w ); // a typed curly apostrophe reads as a straight one, as in a note
			$w = trim( (string) preg_replace( '/\s+/', ' ', strtolower( $w ) ) );
			if ( '' !== $w && strlen( $w ) <= self::WORD_LENGTH_MAX ) {
				$out[ $w ] = true;
			}
			if ( count( $out ) >= self::WORDS_MAX ) {
				break;
			}
		}
		return array_map( 'strval', array_keys( $out ) );
	}

	/** Core's lists with this business's stored lists over them, one key at a time (a key not stored keeps Core's). */
	private static function with_stored( array $default, string $option ): array {
		$stored = get_option( $option, array() );
		if ( is_array( $stored ) ) {
			foreach ( $default as $k => $list ) {
				if ( isset( $stored[ $k ] ) && is_array( $stored[ $k ] ) ) {
					$default[ $k ] = self::clean_words( $stored[ $k ] );
				}
			}
		}
		return $default;
	}

	/**
	 * @return array<string,string[]> outcome => phrase list. Lowercase phrases.
	 *   Outcomes: issue (-> follow_up), voicemail (-> left_vm),
	 *   no_review (-> no_online_review), no_primary_account (-> custom page; by default
	 *   Google's name, and the primary review site's own, after "no" or "not on"),
	 *   satisfied (-> satisfied), voicemail_full (-> left_vm, after satisfied),
	 *   attention (-> needs_attention: a person reads the note), and
	 *   send_instruction (the operator's explicit "send the review request" wording,
	 *   read in context by ZSV_Note_Reader). Everything else defaults to needs_attention:
	 *   an invite must be EARNED by a recognised positive signal.
	 */
	public static function status_vocabulary(): array {
		$sites   = array_unique( array_filter( array( 'google', self::review_site_name() ), 'strlen' ) );
		$default = array(
			'issue'     => array( 'not working', "isn't working", 'still broken', 'problem', 'issue', 'not fixed', 'unhappy', 'complaint', 'waiting for', 'needs', 'redo' ),
			'voicemail' => array( 'left vm', 'left voicemail', 'voicemail', 'wrong number', 'disconnected', 'no answer', 'did not answer', "didn't answer", 'not home', 'no response', 'called, no' ),
			'no_review' => array( 'no online review', 'no review', "won't review", 'declined review', 'do not send', "don't send", 'no thanks' ),
			'no_primary_account' => array_merge( ...array_map( static function ( $s ) { return array( 'no ' . $s, 'not on ' . $s, 'does not have ' . $s, "doesn't have " . $s, 'does not use ' . $s, "doesn't use " . $s ); }, array_values( $sites ) ) ),
			'satisfied' => array( 'satisfied', 'happy', 'loves it', 'love it', 'working fine', 'works great', 'all good', 'great', 'good', 'fine', 'no problems', 'no issues', 'no complaints', 'zero problems', 'zero issues', 'send review', 'send link' ),
			// A full voice mailbox, however it is written: the customer was not reached (unless
			// the same note shows they were — a reached outcome is checked first).
			'voicemail_full' => array( 'vm full', 'vm is full', 'vm box full', 'voicemail full', 'voicemail is full', 'voice mail full', 'voice mail is full', 'mailbox full', 'mailbox is full', 'mailbox was full', 'voicemail box full', 'voicemail box is full', 'box is full', 'number not working', 'number is not working', 'not in service' ),
			// A call still owed, a follow-up, somebody else to reach: a person reads the note
			// before anything is sent, unless the note also carries an explicit send instruction
			// and every one of these sits in an aside that only says the customer may call later.
			'attention' => array( 'follow up', 'followup', 'follow-up', 'call back', 'callback', 'call-back', 'reach out', 'try again', 'not available', 'come back', 'reschedule', 'schedule callback', 'will call', 'need to call', 'needs to call', 'get back to', 'check back' ),
			// The operator's explicit instruction to send the review request.
			'send_instruction' => array( 'send review', 'send the review', 'send link', 'send the link', 'send her the link', 'send him the link', 'send them the link', 'ok to send', 'ready to send', 'go ahead and send' ),
		);
		$default = self::with_stored( $default, self::VOCABULARY_OPTION );
		$vocab   = apply_filters( 'zsv_status_vocabulary', $default );
		return is_array( $vocab ) && ! empty( $vocab ) ? $vocab : $default;
	}

	/**
	 * How a call note's sentences and clauses are read (ZSV_Note_Reader). Word lists only: the
	 * reading itself is the platform's. English by default; a business whose operator writes
	 * differently, or in another language, keeps its own lists in an Identity Pack
	 * (voice.yml, surveys.note_reading) or on the `zsv_note_reading` filter.
	 *
	 *   titles, web_endings  a stop typed with no space after it still ends a sentence
	 *                        ("Good.Send"), except after a title or before a web-address ending;
	 *   conditions           a send instruction with one of these in its own clause is not a clean
	 *                        instruction ("send the link if that is ok");
	 *   send_verbs, waits,   "send … after / once / when <something>" waits on that something and
	 *   waits_not            holds the e-mail, unless the next word is one of waits_not
	 *                        ("send it when you get a chance");
	 *   soft_words           the attention phrases that CAN be a soft aside (the customer may call
	 *                        the business later), and then only in a clause shaped
	 *                          <subject> <auxiliary> <call_back> [tail]     "she will call back if anything comes up"
	 *                          <bare_aside> [tail]                          "will call again"
	 *                          <subject> <reply> [tail]                     "he'll get back to us if needed"
	 *                        after an optional lead_in ("and", "but");
	 *   all_clear            words before an issue that say there is none ("no problems", "without any issue");
	 *   defects              whole words for something broken or unfinished; one of them holds the note as an open issue
	 *                        unless the same sentence says, there or later, that it was put right;
	 *   open_work            word beginnings that say work is not finished or money is in question.
	 *                        When an aside is excused, none of them may appear anywhere in the note.
	 *
	 * @return array<string,string[]>
	 */
	public static function note_reading(): array {
		$tails = array( 'if anything comes up', 'if anything else comes up', 'if needed', 'if any questions', 'anytime', 'any time', 'in the future' );
		foreach ( array( 'she', 'he', 'they' ) as $who ) {
			foreach ( array( 'needs', 'need' ) as $verb ) {
				$tails[] = "if $who $verb anything";
				$tails[] = "if $who $verb anything else";
			}
		}
		$default = array(
			'titles'      => array( 'mr', 'mrs', 'ms', 'dr', 'st', 'jr', 'sr' ),
			'web_endings' => array( 'com', 'net', 'org', 'edu', 'gov', 'us', 'io', 'co', 'app', 'uk', 'ca', 'info', 'biz' ),
			'conditions'  => array( 'if', 'unless' ),
			'send_verbs'  => array( 'send' ),
			'waits'       => array( 'after', 'once', 'when' ),
			'waits_not'   => array( 'you' ),
			'lead_ins'    => array( 'and', 'but', 'so', 'then' ),
			'soft_words'  => array( 'will call', 'call back', 'callback', 'call-back', 'get back to' ),
			'subjects'    => array( 'she', 'he', 'they', 'customer', 'client' ),
			'auxiliaries' => array( "'ll", 'will', 'may', 'might', 'can' ),
			'call_backs'  => array( 'call back', 'callback', 'call-back', 'call us', 'call us back', 'call again' ),
			'bare_asides' => array( 'will call again', 'will call us', 'may call again', 'may call us' ),
			'replies'     => array( "'ll get back to us", 'will get back to us' ),
			'tails'       => $tails,
			'all_clear'   => array( 'no', 'zero', 'without', 'without any', 'not a', 'not any', 'no other', 'no more', 'no major', 'no further', 'no remaining', 'never had a', 'never had any' ),
			'defects'     => array( 'broken', 'broke', 'cracked', 'ripped', 'torn', 'bent', 'dented', 'scratched', 'loose', 'stuck', 'sticking', 'rubbing', 'damaged', 'incomplete', 'unfinished', 'missing', 'leaking' ),
			'open_work'   => array( 'install', 'schedul', 'appoint', 'repair', 'fix', 'replac', 'warrant', 'service', 'refund', 'balance', 'credit', 'bill', 'invoice', 'pay', 'dispute', 'part', 'remaining', 'rest of', 'other', 'second', 'another', 'order', 'quote', 'price', 'pricing', 'approv' ),
		);
		$default = self::with_stored( $default, self::READING_OPTION );
		$reading = apply_filters( 'zsv_note_reading', $default );
		if ( ! is_array( $reading ) ) {
			return $default;
		}
		foreach ( $default as $k => $list ) {
			$default[ $k ] = isset( $reading[ $k ] ) && is_array( $reading[ $k ] ) ? self::clean_words( $reading[ $k ] ) : $list;
		}
		return $default;
	}

	/** @return string[] Phrases that indicate an issue was RESOLVED (clears a follow-up). */
	public static function resolution_phrases(): array {
		$default = array(
			'fixed it', 'we fixed', 'already fixed', 'all fixed', 'was fixed', 'is fixed',
			'has been fixed', 'taken care of', 'took care of', 'is resolved', 'was resolved',
			'all resolved', 'replaced it', 'we replaced', 'we repaired', 'was repaired', 'has been repaired', 'repaired it', 'all good now', 'all set now', 'squared away', 'sorted out',
		);
		return (array) apply_filters( 'zsv_resolution_phrases', $default );
	}

	/**
	 * @return string[] Negators: one of these shortly before a positive phrase or a send
	 *   instruction turns it round ("isn't working well", "don't send the link").
	 */
	public static function negation_words(): array {
		$default = array(
			'not', 'no', 'never', 'without', 'cannot',
			"don't", 'dont', "doesn't", 'doesnt', "didn't", 'didnt', "isn't", 'isnt', "aren't", 'arent',
			"wasn't", 'wasnt', "won't", 'wont', "can't", 'cant',
			'skip', 'avoid', 'stopped', 'quit', 'refused', 'refuses', 'declined',
		);
		$words = apply_filters( 'zsv_negation_words', $default );
		return is_array( $words ) ? self::clean_words( $words ) : $default;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * GOOGLE REVIEWS — how far back a review is matched, and to whom.
	 * ────────────────────────────────────────────────────────────────── */

	/** @return int Days: a Google review older than this is never matched to a customer (1..365, default 60). */
	public static function greviews_lookback_days(): int {
		$n = (int) apply_filters( 'zsv_greviews_lookback_days', (int) get_option( 'zsv_greviews_lookback_days', 60 ) );
		return max( 1, min( 365, $n ) );
	}

	/**
	 * @return int Days: only a customer whose survey follow-up was opened at most this long before
	 *   the review can be the reviewer (1..730, default 120).
	 */
	public static function greviews_candidate_days(): int {
		$n = (int) apply_filters( 'zsv_greviews_candidate_days', (int) get_option( 'zsv_greviews_candidate_days', 120 ) );
		return max( 1, min( 730, $n ) );
	}
}
