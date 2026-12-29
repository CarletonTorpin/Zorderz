<?php
/**
 * ZEST_Pack -- Estimates' part of an Identity Pack. Each value is checked here and written into the option the app
 * reads; a value that cannot be read is refused with the reason and changes nothing; a key Estimates does not know is
 * reported as unused. Revert puts every option back as it was.
 *
 *   rules.yml
 *     estimates:
 *       deposit:
 *         house_limit: { percent: 10, fixed_cents: 50000 }   # the business's own, stricter limit (never wider than law)
 *         product_words: [ "widget" ]                         # what the business sells: goods that ship or arrive
 *         rate_words: [ "opacity" ]                           # its products' attributes measured in percent
 *       payment_schedule:
 *         groups: [ { id: "widgets", label: "Widgets", names: [ "widget" ], price_book_family: "" } ]
 *         deposit: { at_limit: true }                         # or { percent, fixed_cents, whole_dollars }
 *         parts:                                              # or two to six payments in place of a deposit and the rest
 *           - { percent: 30, when: approve }                  # approve, sign, start (before the work), half, done
 *           - { fixed_cents: 50000, when: half, words: "when the pipes are in" }
 *           - { rest: true, when: done }
 *         every: true                                         # every estimate with a price, whatever is on it
 *       payment_notes_mode: test                              # off | test | on
 *       change_notes: test                                    # off | test | on: each save noted on the CRM lead
 *       outside_changes: { watch: on, documents: all, notes: off }   # notice lines changed in the billing system itself;
 *                                                             # documents: all | pieces; notes: on the CRM lead too;
 *                                                             # hours: { days, start, end } when not the usual ones
 *       extra_pieces: { min_inches: 1, max_inches: 240 }      # the smallest and largest size taken for an extra piece
 *       tools_for: admin_tier                                 # or administrators: who sees the Tools tab
 *       free_lines: false                                     # true: a line without a price may stand beside priced ones
 *       field_rights: { zdz_mfg: { view_pricing: false } }    # what a role may see and change on an estimate (ZEST_Rights)
 *       blind_pricing: false                                  # true: Safe Mode, prices only for owners and administrators
 *       office_sees_open: false                               # true: an operator has everybody's estimates on Open
 *       shared_device_lookup: false                           # true: the shared device's ask bar may say which a customer has
 *       away: on                                              # Estimates works on while the billing system does not answer (ZEST_Away)
 *       test_fixture: "Test Customer"                         # the mark a test customer's name starts with
 *       side_notes:                                           # which side something is on, for the team only (up to 5)
 *         - { name: "Water connection", words: [ "connection", "inlet" ], on: [ "sink" ], seen_from: [ front, back ],
 *             opposite: { name: "Drain", words: [ "drain" ], items: [ "vanity" ] } }   # ZEST_Side_Notes
 *       zero_by: office                                       # or sellers: who may save an estimate without any price
 *       required: [ email ]                                   # or [ email, phone ]: what a priced estimate needs (ZEST_Making)
 *       same_customer: { days: 180, many_places: [ "property management" ] }   # a new estimate asks whether it is for one of the
 *                                                             # customer's that has no price yet; days 0: never
 *       reassign: { from_codes: [ "AB" ] }                    # codes a stub carries while nobody has been chosen
 *       followup:
 *         billing_line: test                                  # off | test | on: the fixed line on a billing estimate
 *         rhythm: { enabled: true, not_opened: 2, due: 7, rest: 14, last_check: 30, older: 90 }
 *                 # where open estimates stand: on or off, and the days after which one is nudged when nobody opened it,
 *                 # followed up when it is quiet, taken off the list, checked one last time, and older (in that order)
 *   catalog.yml
 *     estimate:
 *       line_options: { map_version: 1, built, colors, color_context, slots, families }   # the press-and-hold menus
 *   territories.yml
 *     postal_cities: { "00000": [ "Neighbourhood name", "Postal city" ] }
 *   document-conventions.yml
 *     estimate:
 *       deposit_sentence / balance_sentence / option_tail / edited_by_line   (strings)
 *       accepted_by_line: "Accepted for the customer, recorded by {initials} - {date}"   # both marks are needed
 *       schedule: { heading, deposit_line, window_line, final_line, total_line, tax_included_suffix, promise_line,
 *                   link_lead, phone_lead, tax_included_names: [] }
 *       sale_form: { blank_url, sha256, fields: { box: fact }, older: { blank_url, sha256 } }   # older: for a buyer of 65 or older
 *       followup: { lead, reopened, deciding, changes, callback, going_ahead, other_provider, not_needed, other }
 *                 # the only words a follow-up writes on a billing estimate: each one line of plain words, no digits
 *       earlier_number_line: "Earlier number: {number}"   # on a Document desk document in the billing system; "" writes none
 *       client_phone_second_line: true                    # a new customer's phone also goes on the address's second line there
 *       import_rules: [ "A line that starts with Opt. is an optional extra: kind note." ]
 *                 # how the business's own paperwork reads, for the import reader: replaces the built-in rules
 *                 # (option zest_import_paperwork_rules; at most 20, each one line of up to 400 characters)
 *       closing_line: "Delivery included"
 *                 # the $0 line an estimate ends with, wherever Estimates writes one ("" = none). Or in full, one key a line:
 *                 #   closing_line:
 *                 #     text: "Delivery included"
 *                 #     variants: [ "delivery incl", "free delivery" ]   # a $0 line that starts to read like one is replaced
 *                 #     only_if: has_priced_line                         # or always
 *       customer_link_days: 90
 *                 # how many days a customer's own page of an estimate or invoice opens (7 to 365)
 *       pay_names: [ "Card", "Bank transfer" ]            # the ways to pay named at the top of a printed document (up to 10)
 *       sizes_on_paper: keep                              # or team_only: sizes stay off the customer's paper (ZEST_Sizes)
 *       size_names: [ "2x4 lumber" ]                      # names whose size is part of the name
 *       line_notes_on_paper: false                        # true: what is said about one line is printed under it
 *       spoken_dates_as_dates: false                      # true: "next Tuesday" is written as that day's date
 *       location_line: { name: "Location", also: [ "Property location" ], complete: true, format: "{locality} ({initials}){note_sep}{note}", note_sep: " " }
 *                 # the line that says where the job is, and whether the town and the seller's initials are filled in
 *       (invoice_number, invoice_due_days, usual_terms_on, words: ZEST_Paper_Settings)
 *
 *   voice.yml
 *     estimates:
 *       followup:                                             # the emails and texts written from the estimate list
 *         about: "field service in Springfield"               # what the business is, in a few words
 *         sign_off: "Example Co"                              # the line under the sender's name
 *         rules: [ "Say that a visit is free." ]              # up to 12 drafting rules of its own
 *         purpose: { unopened: "...", due: "...", replied: "...", last_check: "...", check_in: "..." }
 *       after_yes:                                            # the drafts once a customer said yes: visit, order, question
 *         visit: { label: "Ask for a day", subject: "A day for your job", body: "Hi {first_name}, ..." }
 *
 * The document-convention keys are written into the document conventions' own option, only these keys under
 * `estimate` (every other key there is kept as it was).
 *
 * Registered on the Identity Pack's consumer registry (`zdz_identity_pack_consumers`).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-sizes.php';
require_once __DIR__ . '/class-zest-making.php';

class ZEST_Pack {

	const DOC_KEYS = array( 'deposit_sentence', 'balance_sentence', 'option_tail', 'edited_by_line', 'accepted_by_line', 'schedule', 'followup', 'earlier_number_line', 'client_phone_second_line' );
	const RULE_KEYS = array( 'deposit', 'payment_schedule', 'payment_notes_mode', 'test_fixture', 'side_notes', 'reassign', 'followup', 'tools_for', 'free_lines', 'change_notes', 'outside_changes', 'extra_pieces', 'field_rights', 'blind_pricing', 'office_sees_open', 'shared_device_lookup', 'away' );
	/** Keys of document-conventions.yml `estimate` that ZEST_Paper_Settings reads. */
	const PAPER_KEYS = array( 'invoice_number', 'invoice_due_days', 'usual_terms_on', 'words' );
	const DOC_OPT   = 'zdz_document_conventions';
	const IMPORT_RULES_OPT = 'zest_import_paperwork_rules';
	const LINK_DAYS_OPT = 'zest_desk_link_days';
	const PAY_NAMES_OPT = 'zest_paper_pay_names';   // ZEST_Doc_Renderer::pay_names()

	public static function init(): void {
		add_filter( 'zdz_identity_pack_consumers', array( __CLASS__, 'register' ) );
	}

	public static function register( $consumers ) {
		$consumers                     = is_array( $consumers ) ? $consumers : array();
		$consumers['estimate-creator'] = array(
			'label'    => __( 'Estimates', 'zorderz' ),
			'files'    => array( 'rules', 'territories', 'document-conventions', 'catalog', 'voice' ),
			'paths'    => array( 'rules' => array( 'estimates' ), 'territories' => array( 'postal_cities' ), 'document-conventions' => array( 'estimate' ), 'catalog' => array( 'estimate' ), 'voice' => array( 'estimates' ) ),
			'preview'  => array( __CLASS__, 'preview' ),
			'apply'    => array( __CLASS__, 'apply' ),
			'snapshot' => array( __CLASS__, 'snapshot' ),
			'restore'  => array( __CLASS__, 'restore' ),
		);
		return $consumers;
	}

	private static function words( $v, int $max = 60 ): ?array {
		if ( ! is_array( $v ) ) {
			return null;
		}
		$out = array();
		foreach ( $v as $w ) {
			$w = strtolower( trim( (string) $w ) );
			if ( ! preg_match( '/^[a-z][a-z \-]{1,39}$/', $w ) ) {
				return null;
			}
			$out[] = $w;
		}
		return array_slice( array_values( array_unique( $out ) ), 0, $max );
	}

	private static function limit( $v ): ?array {
		if ( ! is_array( $v ) ) {
			return null;
		}
		$out = array();
		if ( isset( $v['percent'] ) ) {
			if ( ! is_numeric( $v['percent'] ) || (float) $v['percent'] < 0 || (float) $v['percent'] > 100 ) {
				return null;
			}
			$out['percent'] = (float) $v['percent'];
		}
		if ( isset( $v['fixed_cents'] ) ) {
			if ( ! is_numeric( $v['fixed_cents'] ) || (int) $v['fixed_cents'] < 0 ) {
				return null;
			}
			$out['fixed_cents'] = (int) $v['fixed_cents'];
		}
		if ( ! empty( $v['whole_dollars'] ) ) {
			$out['whole_dollars'] = true;
		}
		if ( ! empty( $v['at_limit'] ) ) {
			$out['at_limit'] = true;
		}
		return $out ? $out : null;
	}

	/** A phrase as the document conventions' pattern (no delimiters): its words in order, "and", "&", "+", "/", "," or "-" allowed between them. */
	private static function phrase_pattern( string $phrase, bool $whole ): string {
		$words = array();
		foreach ( (array) preg_split( '/[^\p{L}\p{N}]+/u', $phrase, -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			if ( 'and' !== strtolower( (string) $w ) ) {
				$words[] = preg_quote( (string) $w );   // letters and digits only; the conventions escape their own delimiter
			}
		}
		if ( ! $words || count( $words ) > 12 || strlen( implode( '', $words ) ) < 5 ) {
			return '';   // one short word would catch lines that are something else
		}
		$core = implode( '\s*(?:and|&|\+|/|,|-)?\s*', $words );
		return $whole ? '^[^A-Za-z0-9]*' . $core . '[^A-Za-z0-9]*$' : '(?<![A-Za-z0-9])' . $core;
	}

	/** The closing line as the document conventions' trailing list: [] for "none", null when it cannot be read. */
	private static function closing_line( $v ): ?array {
		$v    = is_string( $v ) ? array( 'text' => $v ) : $v;
		$text = is_array( $v ) && is_string( $v['text'] ?? null ) ? trim( $v['text'] ) : null;
		if ( '' === $text && 1 === count( $v ) ) {
			return array();
		}
		if ( null === $text || strlen( $text ) > 100 || preg_match( '/[<>\[\]\r\n]/', $text ) || ! preg_match( '/\p{L}/u', $text ) || array_diff( array_keys( $v ), array( 'text', 'variants', 'only_if' ) ) ) {
			return null;
		}
		$only = $v['only_if'] ?? 'has_priced_line';
		$list = $v['variants'] ?? array();
		if ( ! in_array( $only, array( 'has_priced_line', 'always' ), true ) || ! is_array( $list ) || count( $list ) > 10 ) {
			return null;
		}
		$own      = self::phrase_pattern( $text, true );
		$patterns = '' !== $own ? array( $own ) : array();
		foreach ( $list as $phrase ) {
			$rx = is_string( $phrase ) && strlen( $phrase ) <= 100 ? self::phrase_pattern( $phrase, false ) : '';
			if ( '' === $rx ) {
				return null;
			}
			$patterns[] = $rx;
		}
		return array( array( 'id' => 'closing_note', 'text' => $text, 'price' => 0, 'quantity' => 1, 'only_if' => $only, 'normalize_variants' => $patterns ) );
	}

	/**
	 * What the pack's files say for Estimates, checked (pure): [ 'writes' => option => value, 'doc' => estimate.* =>
	 * value, 'refused' => [ [path, why] ], 'unconsumed' => [ path ] ], or null when the pack has none of the blocks.
	 */
	public static function plan( array $files ): ?array {
		$rules = is_array( $files['rules']['estimates'] ?? null ) ? $files['rules']['estimates'] : null;
		$terr  = is_array( $files['territories']['postal_cities'] ?? null ) ? $files['territories']['postal_cities'] : null;
		$doc   = is_array( $files['document-conventions']['estimate'] ?? null ) ? $files['document-conventions']['estimate'] : null;
		$cat   = is_array( $files['catalog']['estimate'] ?? null ) ? $files['catalog']['estimate'] : null;
		$voice = is_array( $files['voice']['estimates'] ?? null ) ? $files['voice']['estimates'] : null;
		if ( null === $rules && null === $terr && null === $doc && null === $cat && null === $voice ) {
			return null;
		}
		$p   = array( 'writes' => array(), 'doc' => array(), 'refused' => array(), 'unconsumed' => array() );
		$bad = static function ( string $path, string $why ) use ( &$p ) {
			$p['refused'][] = array( 'path' => $path, 'why' => $why );
		};
		foreach ( (array) $rules as $k => $v ) {
			if ( ! in_array( $k, self::RULE_KEYS, true ) && ! in_array( $k, ZEST_Making::RULE_KEYS, true ) ) {
				$p['unconsumed'][] = 'estimates.' . $k;
				continue;
			}
			if ( 'deposit' === $k ) {
				foreach ( (array) $v as $dk => $dv ) {
					if ( 'house_limit' === $dk ) {
						$l = self::limit( $dv );
						if ( null === $l ) {
							$bad( 'estimates.deposit.house_limit', __( 'a percent from 0 to 100 and/or whole cents', 'zorderz' ) );
						} else {
							$p['writes']['zest_deposit_house_limit'] = $l;
						}
					} elseif ( 'product_words' === $dk || 'rate_words' === $dk ) {
						$w = self::words( $dv );
						if ( null === $w ) {
							$bad( 'estimates.deposit.' . $dk, __( 'a list of words (letters, spaces, hyphens)', 'zorderz' ) );
						} else {
							$p['writes'][ 'product_words' === $dk ? 'zest_deposit_product_words' : 'zest_deposit_rate_words' ] = $w;
						}
					} else {
						$p['unconsumed'][] = 'estimates.deposit.' . $dk;
					}
				}
			} elseif ( 'payment_schedule' === $k ) {
				$groups = array();
				$ok     = is_array( $v );
				foreach ( (array) ( $v['groups'] ?? array() ) as $g ) {
					$id = is_array( $g ) ? strtolower( trim( (string) ( $g['id'] ?? '' ) ) ) : '';
					$nm = array_values( array_unique( array_map( array( 'ZEST_Payment_Plan', 'clean_name' ), is_array( $g ) ? (array) ( $g['names'] ?? array() ) : array( '' ) ) ) );
					$nm = in_array( '', $nm, true ) || count( $nm ) > 60 ? null : $nm;
					if ( ! preg_match( '/^[a-z0-9][a-z0-9_\-]{0,39}$/', $id ) || null === $nm ) {
						$ok = false;
						break;
					}
					$groups[] = array( 'id' => $id, 'label' => (string) ( $g['label'] ?? $id ), 'names' => $nm, 'price_book_family' => (string) ( $g['price_book_family'] ?? '' ) );
				}
				$dep = isset( $v['deposit'] ) ? self::limit( $v['deposit'] ) : array();
				$parts = ZEST_Payment_Plan::check_parts( $ok ? (array) ( $v['parts'] ?? array() ) : array() );
				if ( ! $ok || null === $dep || ! is_bool( $v['every'] ?? false ) ) {
					$bad( 'estimates.payment_schedule', __( 'groups need an id and a list of words; the deposit needs at_limit, a percent or whole cents', 'zorderz' ) );
				} elseif ( '' !== $parts['why'] ) {
					$bad( 'estimates.payment_schedule.parts', $parts['why'] );
				} else {
					$p['writes']['zest_payment_schedule'] = array( 'groups' => $groups, 'deposit' => $dep )
						+ ( $parts['parts'] ? array( 'parts' => $parts['parts'] ) : array() ) + ( ! empty( $v['every'] ) ? array( 'every' => true ) : array() );
				}
			} elseif ( 'payment_notes_mode' === $k ) {
				if ( in_array( $v, array( 'off', 'test', 'on' ), true ) ) {
					$p['writes']['zest_payment_notes_mode'] = $v;
				} else {
					$bad( 'estimates.payment_notes_mode', __( 'off, test or on', 'zorderz' ) );
				}
			} elseif ( 'side_notes' === $k ) {
				$notes = ZEST_Side_Notes::clean( $v );
				if ( null === $notes ) {
					$bad( 'estimates.side_notes', __( 'up to 5 entries, each a name and a list of words, and if wanted on, seen_from (two places) and an opposite with a name, words and items', 'zorderz' ) );
				} else {
					$p['writes'][ ZEST_Side_Notes::OPT ] = $notes;
				}
			} elseif ( 'reassign' === $k ) {
				$codes = array();
				$ok    = is_array( $v ) && is_array( $v['from_codes'] ?? array() );
				foreach ( $ok ? (array) ( $v['from_codes'] ?? array() ) : array() as $c ) {
					$c = strtoupper( trim( (string) $c ) );
					if ( ! preg_match( '/^[A-Z]{2,4}$/', $c ) ) {
						$ok = false;
						break;
					}
					$codes[] = $c;
				}
				if ( ! $ok ) {
					$bad( 'estimates.reassign', __( 'from_codes: a list of codes of two to four letters', 'zorderz' ) );
				} else {
					$p['writes']['zest_reassign_from_codes'] = array_values( array_unique( $codes ) );
				}
			} elseif ( 'followup' === $k ) {
				foreach ( (array) $v as $fk => $fv ) {
					if ( 'rhythm' === $fk ) {
						$r = class_exists( 'ZEST_Follow_Clock' ) ? ZEST_Follow_Clock::clean( $fv ) : null;
						if ( null === $r ) {
							$bad( 'estimates.followup.rhythm', __( 'enabled, and whole numbers of days in order: not_opened and due before rest, rest before last_check, last_check before older (at most 365)', 'zorderz' ) );
						} else {
							$p['writes'][ ZEST_Follow_Clock::OPTION ] = $r;
						}
					} elseif ( 'billing_line' !== $fk ) {
						$p['unconsumed'][] = 'estimates.followup.' . $fk;
					} elseif ( in_array( $fv, array( 'off', 'test', 'on' ), true ) ) {
						$p['writes']['zest_followup_line_mode'] = $fv;
					} else {
						$bad( 'estimates.followup.billing_line', __( 'off, test or on', 'zorderz' ) );
					}
				}
			} elseif ( 'free_lines' === $k ) {
				if ( is_bool( $v ) ) {
					$p['writes']['zest_free_lines'] = $v ? 'on' : 'off';
				} else {
					$bad( 'estimates.free_lines', __( 'true or false', 'zorderz' ) );
				}
			} elseif ( 'tools_for' === $k ) {
				if ( in_array( $v, array( 'admin_tier', 'administrators' ), true ) ) {
					$p['writes']['zest_tools_for'] = $v;
				} else {
					$bad( 'estimates.tools_for', __( 'admin_tier or administrators', 'zorderz' ) );
				}
			} elseif ( in_array( $k, array( 'change_notes', 'outside_changes', 'extra_pieces' ), true ) ) {
				foreach ( ZEST_Change_Settings::from_pack( $k, $v ) as $part => $rows ) {
					$p[ $part ] = array_merge( $p[ $part ], $rows );
				}
			} elseif ( in_array( $k, ZEST_Making::RULE_KEYS, true ) ) {
				foreach ( ZEST_Making::from_pack( 'rules', $k, $v ) as $part => $rows ) {
					$p[ $part ] = array_merge( $p[ $part ], $rows );
				}
			} elseif ( 'away' === $k ) {
				foreach ( ZEST_Away::from_pack( $k, $v ) as $part => $rows ) {
					$p[ $part ] = array_merge( $p[ $part ], $rows );
				}
			} elseif ( in_array( $k, ZEST_Rights::PACK, true ) ) {
				foreach ( ZEST_Rights::from_pack( $k, $v ) as $part => $rows ) {
					$p[ $part ] = array_merge( $p[ $part ], $rows );
				}
			} elseif ( 'test_fixture' === $k ) {
				$s = trim( (string) $v );
				if ( '' !== $s && strlen( $s ) <= 60 && ! preg_match( '/[<>]/', $s ) ) {
					$p['writes']['zest_test_fixture'] = $s;
				} else {
					$bad( 'estimates.test_fixture', __( 'a short name mark', 'zorderz' ) );
				}
			}
		}
		foreach ( (array) $voice as $k => $v ) {
			if ( 'after_yes' === $k ) {
				$after = ZEST_Reach_Sold::clean( $v );
				if ( null === $after ) {
					$bad( 'voice.estimates.after_yes', __( 'a label, a subject and a body for visit, order or question; the only places are {first_name}, {number}, {sender} and {business}', 'zorderz' ) );
				} else {
					$p['writes'][ ZEST_Reach_Sold::OPTION ] = $after;
				}
				continue;
			}
			$said = 'followup' === $k && class_exists( 'ZEST_Reach_Words' ) ? ZEST_Reach_Words::clean( $v ) : null;
			if ( 'followup' !== $k ) {
				$p['unconsumed'][] = 'voice.estimates.' . $k;
			} elseif ( null === $said ) {
				$bad( 'voice.estimates.followup', __( 'about and sign_off (one line each), up to 12 rules of up to 300 characters, and a purpose for unopened, due, replied, last_check or check_in', 'zorderz' ) );
			} else {
				$p['writes'][ ZEST_Reach_Words::OPTION ] = $said;
			}
		}
		if ( null !== $terr ) {
			$map = array();
			foreach ( $terr as $zip => $pair ) {
				$z = ZEST_Contract_Address::code( $zip );
				if ( '' === $z || ! is_array( $pair ) || 2 !== count( $pair ) ) {
					$bad( 'postal_cities.' . $zip, __( 'a postcode and [ stored name, postal city ]', 'zorderz' ) );
					continue;
				}
				$map[ $z ] = array( (string) array_values( $pair )[0], (string) array_values( $pair )[1] );
			}
			$p['writes']['zest_postal_cities'] = $map;
		}
		foreach ( (array) $cat as $k => $v ) {
			if ( 'line_options' === $k ) {
				if ( class_exists( 'ZEST_Line_Options' ) && ZEST_Line_Options::validate( $v ) ) {
					$p['writes'][ ZEST_Line_Options::PACK_OPTION ] = $v;
				} else {
					$bad( 'catalog.estimate.line_options', __( 'a map_version 1 option map: families, slots, colors, every word short plain text', 'zorderz' ) );
				}
			} else {
				$p['unconsumed'][] = 'catalog.estimate.' . $k;
			}
		}
		foreach ( (array) $doc as $k => $v ) {
			if ( in_array( $k, self::PAPER_KEYS, true ) ) {
				continue;
			}
			if ( 'sale_form' === $k ) {
				$form = is_array( $v ) && ! isset( $v['file'] ) ? ZEST_Sale_Paper::clean( $v ) : null;
				if ( $form && count( $form['fields'] ) === count( $v['fields'] ) && ( ! isset( $v['older'] ) || $form['older'] ) ) {
					$p['writes']['zest_sale_form'] = $form;
				} else {
					$bad( 'estimate.sale_form', __( 'an https blank_url, its sha256, which fact goes in which box (fields), and older: another blank_url and sha256 if you like', 'zorderz' ) );
				}
			} elseif ( 'followup' === $k ) {
				// The words a follow-up may write where the customer reads them: every one checked, or none is taken.
				$words = array();
				$ok    = is_array( $v ) && class_exists( 'ZEST_Followup' );
				foreach ( $ok ? $v : array() as $wk => $wv ) {
					if ( ! is_string( $wk ) || ! isset( ZEST_Followup::WORDS[ $wk ] ) || ! ( 'lead' === $wk ? ZEST_Followup::valid_lead( $wv ) : ZEST_Followup::valid_phrase( $wv ) ) ) {
						$ok = false;
						break;
					}
					$words[ $wk ] = trim( (string) $wv );
				}
				if ( $ok && $words ) {
					$p['doc'][ $k ] = $words;
				} else {
					$bad( 'estimate.followup', __( 'lead, reopened and one phrase per outcome: each one line of plain words, no digits, "@" or "#"', 'zorderz' ) );
				}
			} elseif ( 'import_rules' === $k ) {
				$list = array();
				$ok   = is_array( $v ) && $v && count( $v ) <= 20;
				foreach ( $ok ? $v : array() as $r ) {
					if ( ! is_string( $r ) || '' === trim( $r ) || strlen( $r ) > 400 || false !== strpos( $r, "\n" ) ) {
						$ok = false;
						break;
					}
					$list[] = trim( $r );
				}
				if ( $ok ) {
					$p['writes'][ self::IMPORT_RULES_OPT ] = $list;
				} else {
					$bad( 'estimate.import_rules', __( 'a list of 1 to 20 rules, each one line of up to 400 characters', 'zorderz' ) );
				}
			} elseif ( 'closing_line' === $k ) {
				$t = self::closing_line( $v );
				if ( null === $t ) {
					$bad( 'estimate.closing_line', __( 'one line of words with no brackets, or { text, variants, only_if }: up to 10 variants, each a phrase of at least 5 letters; only_if has_priced_line or always', 'zorderz' ) );
				} else {
					$p['doc']['trailing'] = $t;
				}
			} elseif ( 'customer_link_days' === $k ) {
				if ( is_int( $v ) && $v >= 7 && $v <= 365 ) {
					$p['writes'][ self::LINK_DAYS_OPT ] = $v;
				} else {
					$bad( 'estimate.customer_link_days', __( 'a whole number of days from 7 to 365', 'zorderz' ) );
				}
			} elseif ( 'pay_names' === $k ) {
				$names = ZEST_Doc_Renderer::clean_pay_names( $v );
				if ( is_array( $v ) && $names && count( $names ) === count( $v ) ) {
					$p['writes'][ self::PAY_NAMES_OPT ] = $names;
				} else {
					$bad( 'estimate.pay_names', __( 'a list of up to 10 names, each once', 'zorderz' ) );
				}
			} elseif ( in_array( $k, ZEST_Making::DOC_KEYS, true ) ) {
				foreach ( ZEST_Making::from_pack( 'document-conventions', $k, $v ) as $part => $rows ) {
					$p[ $part ] = array_merge( $p[ $part ], $rows );
				}
			} elseif ( in_array( $k, self::DOC_KEYS, true ) ) {
				$flag = 'client_phone_second_line' === $k;
				$ok   = $flag ? is_bool( $v ) : ( 'schedule' === $k ? is_array( $v ) : ( is_string( $v ) && strlen( $v ) <= 300 && false === strpos( $v, "\n" ) ) );
				$ok   = $ok && ( 'accepted_by_line' !== $k || ZEST_Accept_Record::usable( $v ) );
				if ( $ok ) {
					$p['doc'][ $k ] = $v;
				} else {
					$bad( 'estimate.' . $k, $flag ? __( 'true or false', 'zorderz' ) : ( 'accepted_by_line' === $k ? __( 'one line of text with {initials} and {date}', 'zorderz' ) : __( 'one line of text', 'zorderz' ) ) );
				}
			} else {
				$p['unconsumed'][] = 'estimate.' . $k;
			}
		}
		return $p;
	}

	private static function file_of( string $opt ): string {
		if ( in_array( $opt, array( 'zest_line_options_pack', 'zest_reach_voice', 'zest_reach_sold' ), true ) ) {
			return 'zest_line_options_pack' === $opt ? 'catalog' : 'voice';
		}
		return 'zest_postal_cities' === $opt ? 'territories' : ( in_array( $opt, array( 'zest_sale_form', self::IMPORT_RULES_OPT, self::LINK_DAYS_OPT, self::PAY_NAMES_OPT, 'zest_sizes_on_paper', 'zest_size_names', 'zest_line_notes', 'zest_spoken_dates', 'zest_location_line' ), true ) ? 'document-conventions' : 'rules' );
	}

	private static function file_of_path( string $path ): string {
		if ( 0 === strpos( $path, 'catalog.' ) || 0 === strpos( $path, 'voice.' ) ) {
			return (string) strstr( $path, '.', true );
		}
		if ( 0 === strpos( $path, 'postal_cities' ) ) {
			return 'territories';
		}
		return 0 === strpos( $path, 'estimate.' ) ? 'document-conventions' : 'rules';
	}

	public static function preview( array $files ) {
		$p = self::plan( $files );
		if ( null === $p ) {
			return array();
		}
		$rows = array();
		foreach ( $p['writes'] as $opt => $v ) {
			$cur = get_option( $opt, null );
			if ( $cur !== $v ) {
				$rows[] = array( 'file' => self::file_of( $opt ), 'path' => $opt, 'from' => wp_json_encode( $cur ), 'to' => wp_json_encode( $v ) );
			}
		}
		$stored = get_option( self::DOC_OPT, array() );
		foreach ( $p['doc'] as $k => $v ) {
			$cur = is_array( $stored ) ? ( $stored['estimate'][ $k ] ?? null ) : null;
			if ( $cur !== $v ) {
				$rows[] = array( 'file' => 'document-conventions', 'path' => 'estimate.' . $k, 'from' => wp_json_encode( $cur ), 'to' => wp_json_encode( $v ) );
			}
		}
		foreach ( $p['refused'] as $r ) {
			$rows[] = array( 'file' => self::file_of_path( $r['path'] ), 'path' => $r['path'], 'from' => '', 'to' => '', 'kind' => 'refused', 'why' => $r['why'] );
		}
		foreach ( $p['unconsumed'] as $u ) {
			$rows[] = array( 'file' => self::file_of_path( $u ), 'path' => $u, 'from' => '', 'to' => '', 'kind' => 'unconsumed' );
		}
		return $rows;
	}

	public static function apply( array $files, $slug = '' ) {
		$p = self::plan( $files );
		if ( null === $p ) {
			return array( __( 'Estimates: the pack has no estimate settings; left as they were.', 'zorderz' ) );
		}
		foreach ( $p['writes'] as $opt => $v ) {
			update_option( $opt, $v, false );
		}
		if ( $p['doc'] ) {
			$stored = get_option( self::DOC_OPT, array() );
			$stored = is_array( $stored ) ? $stored : array();
			$stored['estimate'] = array_merge( is_array( $stored['estimate'] ?? null ) ? $stored['estimate'] : array(), $p['doc'] );
			update_option( self::DOC_OPT, $stored );
			if ( class_exists( 'ZDZ_Doc_Conventions' ) ) {
				ZDZ_Doc_Conventions::flush();
			}
		}
		if ( class_exists( 'ZEST_Line_Options' ) ) {
			ZEST_Line_Options::flush();
		}
		if ( class_exists( 'ZEST_Followup' ) ) {
			ZEST_Followup::reset();
		}
		if ( class_exists( 'ZEST_Follow_Clock' ) ) {
			ZEST_Follow_Clock::reset();
		}
		$n    = count( $p['writes'] ) + count( $p['doc'] );
		$msgs = $n ? array( sprintf( _n( 'Estimates: %d setting applied.', 'Estimates: %d settings applied.', $n, 'zorderz' ), $n ) ) : array();
		foreach ( $p['refused'] as $r ) {
			/* translators: 1: a pack path, 2: why */
			$msgs[] = sprintf( __( 'Estimates: %1$s left as it was: %2$s', 'zorderz' ), $r['path'], $r['why'] );
		}
		return $msgs;
	}

	const OPTIONS = array( 'zest_deposit_house_limit', 'zest_deposit_product_words', 'zest_deposit_rate_words', 'zest_payment_schedule', 'zest_payment_notes_mode', 'zest_test_fixture', 'zest_postal_cities', 'zest_sale_form', ZEST_Side_Notes::OPT, 'zest_reassign_from_codes', 'zest_line_options_pack', self::DOC_OPT, 'zest_followup_line_mode', self::IMPORT_RULES_OPT, 'zest_follow_rhythm', 'zest_reach_voice', 'zest_tools_for', 'zest_free_lines', 'zest_change_notes_mode', 'zest_outside_watch', 'zest_outside_watch_for', 'zest_outside_watch_notes', 'zest_outside_watch_hours', 'zest_extra_piece_limits', self::LINK_DAYS_OPT, self::PAY_NAMES_OPT, ZEST_Rights::ROLES_OPT, ZEST_Rights::BLIND_OPT, ZEST_Rights::OFFICE_OPT, ZEST_Rights::SHARED_OPT, 'zest_away_mode', 'zest_reach_sold' );

	/** What to keep before a pack writes: each option as it was, or that there was none. */
	public static function snapshot( ...$unused ) {
		$out = array();
		foreach ( array_merge( self::OPTIONS, ZEST_Making::OPTIONS ) as $o ) {
			$v         = get_option( $o, null );
			$out[ $o ] = array( 'had' => null !== $v, 'value' => $v );
		}
		return $out;
	}

	public static function restore( $kept ) {
		foreach ( is_array( $kept ) ? $kept : array() as $o => $k ) {
			if ( ! in_array( $o, array_merge( self::OPTIONS, ZEST_Making::OPTIONS ), true ) || ! is_array( $k ) ) {
				continue;
			}
			if ( ! empty( $k['had'] ) ) {
				update_option( $o, $k['value'], false );
			} else {
				delete_option( $o );
			}
		}
		if ( class_exists( 'ZDZ_Doc_Conventions' ) ) {
			ZDZ_Doc_Conventions::flush();
		}
		if ( class_exists( 'ZEST_Followup' ) ) {
			ZEST_Followup::reset();
		}
		if ( class_exists( 'ZEST_Follow_Clock' ) ) {
			ZEST_Follow_Clock::reset();
		}
		return array();
	}
}
