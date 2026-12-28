<?php
/**
 * ZSV_Pack — Surveys' part of an Identity Pack: how this business's survey operator writes call
 * notes and how its review e-mail reads (voice.yml), how long one review e-mail holds an address,
 * where a batch reads, how long a follow-up waits, and how far back a Google review is matched to a
 * customer (rules.yml). Each
 * value is checked as the app reads it, shown in the pack's preview, written on apply and put
 * back exactly on revert (ZDZ_Identity_Pack::option_consumer()).
 *
 *   voice.yml
 *     surveys:
 *       status_vocabulary:            # the phrases a call note is classified by
 *         attention: [ follow up, call back, will call ]       # a person reads the note first
 *         send_instruction: [ send link, ok to send ]          # the operator's "send the review request"
 *         # also: issue, voicemail, voicemail_full, no_review, no_primary_account, satisfied
 *       note_reading:                 # how a note's sentences and clauses are read
 *         subjects: [ she, he, they, customer, client ]
 *         tails: [ if anything comes up, if needed ]
 *         open_work: [ install, schedul, refund ]
 *         # also: titles, web_endings, conditions, send_verbs, waits, waits_not, lead_ins,
 *         #       soft_words, auxiliaries, call_backs, bare_asides, replies, all_clear, defects
 *       invite:                       # the review e-mail: plain text; {business} and {work} are filled in
 *         subject: "{business}: how did we do?"
 *         message: "Thanks for choosing {business}. Would you take a moment to tell us how it went?"
 *         button_review: Leave a review          # when the button leads to the primary review page
 *         button_rate: Rate your experience      # when it leads to the business's own rating page
 *         signoff: "Thank you, {business}"       # under the button; none unless it is set
 *         last_line: "Reply STOP for no more."   # in small letters at the very end; none unless it is set
 *         subject_rate: "How did we do?"         # an email to the business's own rating page: its own subject,
 *         message_rate: "Tell us about {work}."  #   its own message,
 *         no_account: "No account is needed."    #   and a sentence for a customer without one at the primary site
 *   rules.yml
 *     surveys:
 *       once_per_address_days: 365    # one review e-mail per address in this many days (180 to 3650)
 *       copies:
 *         first: true                 # a batch reads the site's own copies before the billing system
 *         max_age_days: 14            # and uses none older than this (1 to 30)
 *       follow_up:
 *         wait_hours: 168             # how long a follow-up stays open before the daily look at it (1 to 8760)
 *         wait_hours_not_reached: 168 # the same, for a customer still to be called again
 *         batch_size: 10              # follow-ups one batch opens (1 to 50)
 *         lookback_days: 90           # how far back a batch reads invoices (1 to 730)
 *       work_categories: [ Repair, Installation, Service, Other ]   # the first one an invoice names is its kind; the last is for the rest
 *                                     # "Lamp repair: lamp + repair, new cord": known by both words together, or by the last
 *       choice:                       # whom a batch takes
 *         spread: true                # over salespeople, towns and kinds of work, when more are paid than fit
 *         large_job: 0                # an invoice from this amount on goes before a smaller one; 0: no difference
 *         first: ""                   # a word whose customers go first
 *         companies: "off"            # off, rules (left out by their name) or ai (and the Ai is asked about the rest)
 *         company_words: [ llc, property management ]
 *         household_domains: [ example.com ]
 *         about: repairs in private homes            # what the Ai is told of the business
 *       lead:                         # the follow-up's lead in the CRM
 *         title: "Satisfaction follow-up: {kind} for {customer}[ in {town}]"
 *         tag: Survey
 *         pipelines: { Repair: After the job }       # the CRM's name or number; the key "" is for every other kind
 *         earlier_survey_words: [ customer survey ]  # what survey leads made by another program are called
 *         exclusion_markers: [ "[Old app] Excluded" ]
 *       tasks:
 *         from_call_notes: true       # a call note that tells of a problem makes a task for the salesperson
 *       tell_waiting: true            # one notice about each follow-up that waits too long
 *       sync_days: 60                 # follow-ups a sync asks the CRM about (0: all)
 *       rating_page:                  # the business's own rating page
 *         stars: false                # five star buttons in place of one
 *         stars_as: number            # number or symbols
 *         fields: { stars: rating, name: name }      # what the page calls them in its address
 *       google_reviews:
 *         lookback_days: 60           # a review older than this is never matched (1 to 365)
 *         candidate_days: 120         # the customer's follow-up was opened at most this long before it (1 to 730)
 *
 * A list the pack sets REPLACES the built-in list of that name; a list it leaves out is left as it
 * is. The lists that hold a note back for a person (HOLD_LISTS) may be changed but never emptied:
 * a pack may make the reader more careful, not switch a check off. A value that cannot be read is
 * refused with the reason and changes nothing.
 *
 * Not from a pack: automatic recording of Google reviews. An administrator turns it on in the
 * Surveys widget, after looking at what the check would have recorded.
 *
 * Registered on the Identity Pack's consumer registry (`zdz_identity_pack_consumers`).
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zsv-options.php';

class ZSV_Pack {

	const VOCABULARY_KEYS = array( 'issue', 'voicemail', 'voicemail_full', 'no_review', 'no_primary_account', 'satisfied', 'attention', 'send_instruction' );

	const READING_KEYS = array( 'titles', 'web_endings', 'conditions', 'send_verbs', 'waits', 'waits_not', 'lead_ins', 'soft_words', 'subjects', 'auxiliaries', 'call_backs', 'bare_asides', 'replies', 'tails', 'all_clear', 'defects', 'open_work' );

	/** Lists that hold a note back for a person: a pack may change their phrases, never empty them. */
	const HOLD_LISTS = array( 'issue', 'voicemail', 'voicemail_full', 'no_review', 'attention', 'conditions', 'send_verbs', 'waits', 'defects', 'open_work' );

	const INVITE_PATH = 'surveys.invite';
	const ONCE_PATH   = 'surveys.once_per_address_days';
	const COPIES_PATH = 'surveys.copies';

	const REVIEW_DAYS = array(
		'lookback_days'  => array( 'zsv_greviews_lookback_days', 1, 365 ),
		'candidate_days' => array( 'zsv_greviews_candidate_days', 1, 730 ),
	);

	/** rules.yml surveys.follow_up: key => option, the least, the most. */
	const FOLLOW_UP = array(
		'wait_hours'             => array( 'zsv_grace_hours_default', 1, 8760 ),
		'wait_hours_not_reached' => array( 'zsv_grace_hours_callback', 1, 8760 ),
		'batch_size'             => array( 'zsv_batch_size', 1, 50 ),
		'lookback_days'          => array( 'zsv_fetch_lookback_days', 1, 730 ),
	);

	public static function register( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( ! class_exists( 'ZDZ_Identity_Pack' ) || ! method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			return $consumers;
		}
		$label = __( 'Surveys', 'zorderz' );
		$consumers['surveys-call-notes'] = ZDZ_Identity_Pack::option_consumer( $label, 'voice', array( 'surveys.status_vocabulary', 'surveys.note_reading' ), array( __CLASS__, 'plan_words' ) );
		$consumers['surveys-reviews']    = ZDZ_Identity_Pack::option_consumer( $label, 'rules', array( 'surveys.google_reviews' ), array( __CLASS__, 'plan_reviews' ) );
		$consumers['surveys-follow-up']  = ZDZ_Identity_Pack::option_consumer( $label, 'rules', array( 'surveys.follow_up' ), array( __CLASS__, 'plan_follow_up' ) );
		$consumers['surveys-invite']     = ZDZ_Identity_Pack::option_consumer( $label, 'voice', array( self::INVITE_PATH ), array( __CLASS__, 'plan_invite' ) );
		$consumers['surveys-settings']   = ZDZ_Identity_Pack::option_consumer( $label, 'rules', ZSV_Options::paths(), array( 'ZSV_Options', 'plan' ) );
		$consumers['surveys-batches']    = ZDZ_Identity_Pack::option_consumer( $label, 'rules', array( self::ONCE_PATH, self::COPIES_PATH ), array( __CLASS__, 'plan_batches' ) );
		return $consumers;
	}

	/**
	 * One list from a pack, checked: a list (or comma-separated text) of phrases, each a piece of
	 * text of at most ZSV_Settings::WORD_LENGTH_MAX characters, at most ZSV_Settings::WORDS_MAX of
	 * them. Null, with the reason in $why, when it is not that.
	 *
	 * @return string[]|null
	 */
	public static function words( $value, &$why = '' ): ?array {
		$why = '';
		if ( ! is_array( $value ) && ! is_string( $value ) ) {
			$why = __( 'A list of phrases.', 'zorderz' );
			return null;
		}
		$list = ZDZ_Identity_Pack::as_list( $value );
		if ( count( $list ) > ZSV_Settings::WORDS_MAX ) {
			$why = sprintf( /* translators: %d: a number */ __( 'At most %d phrases.', 'zorderz' ), ZSV_Settings::WORDS_MAX );
			return null;
		}
		foreach ( $list as $i => $w ) {
			if ( ! is_string( $w ) || '' === trim( $w ) || strlen( trim( $w ) ) > ZSV_Settings::WORD_LENGTH_MAX ) {
				$why = sprintf( /* translators: 1: its place in the list, 2: a number of characters */ __( 'Entry %1$d is not a phrase of at most %2$d characters.', 'zorderz' ), $i + 1, ZSV_Settings::WORD_LENGTH_MAX );
				return null;
			}
		}
		return ZSV_Settings::clean_words( $list );
	}

	/**
	 * voice.yml surveys.status_vocabulary and surveys.note_reading → the options ZSV_Settings reads
	 * its lists from, one list at a time.
	 */
	public static function plan_words( array $data ): array {
		$plan  = ZDZ_Identity_Pack::plan();
		$parts = array(
			'surveys.status_vocabulary' => array( ZSV_Settings::VOCABULARY_OPTION, self::VOCABULARY_KEYS ),
			'surveys.note_reading'      => array( ZSV_Settings::READING_OPTION, self::READING_KEYS ),
		);
		foreach ( $parts as $path => $part ) {
			if ( ! array_key_exists( $path, $data ) ) {
				continue;
			}
			list( $option, $known ) = $part;
			$raw = $data[ $path ];
			if ( ! is_array( $raw ) ) {
				$plan['refused'][] = array( 'path' => $path, 'why' => __( 'A map of list names to lists of phrases.', 'zorderz' ) );
				continue;
			}
			ZDZ_Identity_Pack::refuse_extra( $plan, $path, $raw, $known );
			foreach ( $known as $key ) {
				if ( ! array_key_exists( $key, $raw ) ) {
					continue;
				}
				$list = self::words( $raw[ $key ], $why );
				if ( null === $list ) {
					$plan['refused'][] = array( 'path' => "$path.$key", 'why' => $why );
					continue;
				}
				if ( ! $list && in_array( $key, self::HOLD_LISTS, true ) ) {
					$plan['refused'][] = array( 'path' => "$path.$key", 'why' => __( 'This list holds a note back for a person: a pack may change its phrases, not empty it.', 'zorderz' ) );
					continue;
				}
				ZDZ_Identity_Pack::plan_key( $plan, "$path.$key", $option, $key, $list );
			}
		}
		if ( $plan['writes'] ) {
			$plan['notes'][] = 'these lists decide which call notes earn a review email without a person reading them first; a list set here replaces the built-in list of that name.';
		}
		return $plan;
	}

	/** voice.yml surveys.invite → the review e-mail's words (ZSV_Settings::INVITE_WORDS), one at a time. */
	public static function plan_invite( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$raw  = $data[ self::INVITE_PATH ] ?? null;
		if ( ! is_array( $raw ) ) {
			$plan['refused'][] = array( 'path' => self::INVITE_PATH, 'why' => __( 'Its words by name (subject, message, button_review, button_rate, signoff and the rest), each a line of text.', 'zorderz' ) );
			return $plan;
		}
		ZDZ_Identity_Pack::refuse_extra( $plan, self::INVITE_PATH, $raw, array_keys( ZSV_Settings::INVITE_WORDS ) );
		foreach ( ZSV_Settings::INVITE_WORDS as $key => $max ) {
			if ( ! array_key_exists( $key, $raw ) ) {
				continue;
			}
			$w = is_string( $raw[ $key ] ) ? ZSV_Settings::invite_word( $key, $raw[ $key ] ) : null;
			if ( null === $w || '' === $w ) {
				$plan['refused'][] = array( 'path' => self::INVITE_PATH . ".$key", 'why' => sprintf( /* translators: %d: a number */ __( 'One line of plain text, at most %d characters.', 'zorderz' ), $max ) );
				continue;
			}
			ZDZ_Identity_Pack::plan_key( $plan, self::INVITE_PATH . ".$key", ZSV_Settings::INVITE_OPTION, $key, $w );
		}
		return $plan;
	}

	/** Whole days inside a range, or null. "60" and 60 are both sixty days; 60.5 is not a number of days. */
	private static function days( $v, int $min, int $max ): ?int {
		return ( is_int( $v ) || ( is_string( $v ) && ctype_digit( trim( $v ) ) ) ) && (int) $v >= $min && (int) $v <= $max ? (int) $v : null;
	}

	/** rules.yml surveys.once_per_address_days and surveys.copies { first, max_age_days } → the settings a send and a batch read. */
	public static function plan_batches( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		if ( array_key_exists( self::ONCE_PATH, $data ) ) {
			$n = self::days( $data[ self::ONCE_PATH ], ZSV_Settings::ONCE_DAYS_FLOOR, ZSV_Settings::ONCE_DAYS_MAX );
			if ( null === $n ) {
				$plan['refused'][] = array( 'path' => self::ONCE_PATH, 'why' => sprintf( /* translators: 1: the fewest days, 2: the most days */ __( 'Whole days, %1$d to %2$d: a business may not email the same address more often than that.', 'zorderz' ), ZSV_Settings::ONCE_DAYS_FLOOR, ZSV_Settings::ONCE_DAYS_MAX ) );
			} elseif ( ZSV_Settings::once_per_address_days() !== $n ) {
				ZDZ_Identity_Pack::plan_option( $plan, self::ONCE_PATH, 'zsv_once_per_address_days', $n );
			}
		}
		if ( ! array_key_exists( self::COPIES_PATH, $data ) ) {
			return $plan;
		}
		$raw = $data[ self::COPIES_PATH ];
		if ( ! is_array( $raw ) ) {
			$plan['refused'][] = array( 'path' => self::COPIES_PATH, 'why' => __( 'first (true or false) and max_age_days (a number of days).', 'zorderz' ) );
			return $plan;
		}
		ZDZ_Identity_Pack::refuse_extra( $plan, self::COPIES_PATH, $raw, array( 'first', 'max_age_days' ) );
		if ( array_key_exists( 'first', $raw ) ) {
			if ( ! is_bool( $raw['first'] ) ) {
				$plan['refused'][] = array( 'path' => self::COPIES_PATH . '.first', 'why' => __( 'true or false.', 'zorderz' ) );
			} elseif ( ZSV_Settings::copies_first() !== $raw['first'] ) {
				ZDZ_Identity_Pack::plan_option( $plan, self::COPIES_PATH . '.first', 'zsv_copies_first', $raw['first'] ? '1' : '0' );
			}
		}
		if ( array_key_exists( 'max_age_days', $raw ) ) {
			$n = self::days( $raw['max_age_days'], 1, ZSV_Settings::COPY_AGE_DAYS_MAX );
			if ( null === $n ) {
				$plan['refused'][] = array( 'path' => self::COPIES_PATH . '.max_age_days', 'why' => sprintf( /* translators: %d: a number */ __( 'Whole days, 1 to %d.', 'zorderz' ), ZSV_Settings::COPY_AGE_DAYS_MAX ) );
			} elseif ( ZSV_Settings::copy_max_age_days() !== $n ) {
				ZDZ_Identity_Pack::plan_option( $plan, self::COPIES_PATH . '.max_age_days', 'zsv_copy_max_age_days', $n );
			}
		}
		return $plan;
	}

	/** rules.yml surveys.google_reviews { lookback_days, candidate_days } → the two windows ZSV_Settings reads. */
	public static function plan_reviews( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'surveys.google_reviews';
		$raw  = $data[ $path ] ?? null;
		if ( ! is_array( $raw ) ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => __( 'lookback_days and candidate_days, each a number of days.', 'zorderz' ) );
			return $plan;
		}
		if ( array_key_exists( 'automatic', $raw ) ) {
			$plan['refused'][] = array( 'path' => "$path.automatic", 'why' => __( 'Automatic recording is turned on by an administrator in the Surveys widget, never by a pack.', 'zorderz' ) );
			unset( $raw['automatic'] );
		}
		return self::plan_numbers( $plan, $path, $raw, self::REVIEW_DAYS, /* translators: 1: the fewest days, 2: the most days */ __( 'Whole days, %1$d to %2$d.', 'zorderz' ) );
	}

	/** rules.yml surveys.follow_up { wait_hours, wait_hours_not_reached, batch_size, lookback_days } → the numbers ZSV_Settings reads. */
	public static function plan_follow_up( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$raw  = $data['surveys.follow_up'] ?? null;
		if ( ! is_array( $raw ) ) {
			$plan['refused'][] = array( 'path' => 'surveys.follow_up', 'why' => __( 'wait_hours, wait_hours_not_reached, batch_size and lookback_days, each a whole number.', 'zorderz' ) );
			return $plan;
		}
		return self::plan_numbers( $plan, 'surveys.follow_up', $raw, self::FOLLOW_UP, /* translators: 1: the least, 2: the most */ __( 'A whole number, %1$d to %2$d.', 'zorderz' ) );
	}

	/** Whole numbers from a pack map, each into its own option; one that is not a number in its range is refused. */
	private static function plan_numbers( array $plan, string $path, array $raw, array $specs, string $why ): array {
		ZDZ_Identity_Pack::refuse_extra( $plan, $path, $raw, array_keys( $specs ) );
		foreach ( $specs as $key => $spec ) {
			if ( ! array_key_exists( $key, $raw ) ) {
				continue;
			}
			list( $option, $min, $max ) = $spec;
			$v = $raw[ $key ];
			if ( ! is_numeric( $v ) || (int) $v != $v || (int) $v < $min || (int) $v > $max ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- "60" and 60 are both sixty days; 60.5 is refused.
				$plan['refused'][] = array( 'path' => "$path.$key", 'why' => sprintf( $why, $min, $max ) );
				continue;
			}
			$now = get_option( $option, null );
			if ( null === $now || ! is_numeric( $now ) || (int) $now !== (int) $v ) { // a stored "60" and a pack's 60 are the same setting
				ZDZ_Identity_Pack::plan_option( $plan, "$path.$key", $option, (int) $v );
			}
		}
		return $plan;
	}
}
