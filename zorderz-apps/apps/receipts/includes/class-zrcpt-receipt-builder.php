<?php
/**
 * ZRCPT_Receipt_Builder -- the receipt's words, made here from the job's own facts.
 *
 * No Ai and no network: a receipt says what the invoice says. This class turns the facts the generator collected (the
 * address, the work date, the unit count, the invoice's lines, the photos) into the words of the page, and hands them
 * to ZRCPT_Writer, which lays out and stores every receipt. Only an invoice that arrives as a picture is read by the
 * Ai first (ZRCPT_Invoice_Reader); its fields then go through this class like a looked-up job's.
 *
 * WHAT A RECEIPT SAYS
 *   headline     the unit count with its own unit word, by kind when the kinds make up the whole count, and where the
 *                work was (the business's own words for that, below). No count on the invoice: the headline gives none,
 *                and the reviewer is told to check. A count is never estimated.
 *   intro        the date, the business and the materials it used.
 *   what was done   the names of the invoice's lines. Never a price, a discount, a tax, a link, a phone number, an
 *                email address or an access code, and never a note from the customer's record.
 *   cards        what the business prints about a material: care instructions, specifications, a few words about it.
 *                A card is shown for the receipt's own item, or for an item the invoice's lines name. A note may add a
 *                detail to such an item; it never adds an item. A material that comes in grades or colours says which one
 *                was fitted, and with two grades a second card says both (ZRCPT_Grades).
 *   the rest     the colour the shop recorded, a warranty and a thank-you line when the business wrote them, whom to
 *                ask, and what the document is.
 *
 * THE BUSINESS'S WORDS (options an Identity Pack writes; empty on a new install, where neutral words are used)
 *   zrcpt_wording      key => sentence, with {placeholders} (WORDING lists the keys and what each may use)
 *   zrcpt_cards        the material cards (card() is the shape)
 *   zrcpt_line_words   words in an invoice line => how the receipt says where the work was
 *
 * Every decision here is a plain function of its input, so each one has a unit test. Nothing here is markup: the words
 * are escaped where the page is laid out.
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zrcpt-grades.php';

final class ZRCPT_Receipt_Builder {

	const WORDING_OPTION = 'zrcpt_wording';
	const CARDS_OPTION   = 'zrcpt_cards';
	const WHERE_OPTION   = 'zrcpt_line_words';

	const MAX_SENTENCE = 400;  // characters of one configured sentence
	const MAX_TEXT     = 900;  // characters of a card's longer text
	const MAX_LINE     = 160;  // characters of one invoice line's name on the page
	const MAX_LINES    = 12;   // invoice lines listed
	const MAX_CARDS    = 12;   // cards a business may keep
	const MAX_ROWS     = 24;   // rows of one card's list
	const MAX_WORDS    = 40;   // words one match list may hold
	const MAX_WHERE    = 40;   // rows of zrcpt_line_words
	const MAX_ADDRESS  = 160;

	/** Every sentence a receipt is made of, and the {placeholders} it may use. */
	const WORDING = array(
		'headline'               => array( 'count', 'units', 'address', 'date', 'business' ),
		'headline_where'         => array( 'count', 'units', 'where', 'address', 'date', 'business' ),
		'headline_where_one'     => array( 'count', 'units', 'where', 'address', 'date', 'business' ),
		'headline_no_count'      => array( 'units', 'address', 'date', 'business' ),
		'intro'                  => array( 'address', 'date', 'business' ),
		'intro_materials'        => array( 'materials', 'address', 'date', 'business' ),
		'photos_link'            => array( 'photos' ),
		'work_heading'           => array(),
		'also_heading'           => array(),
		'colour'                 => array( 'colour' ),
		'documents_heading'      => array(),
		'specifications_heading' => array(),
		'about_heading'          => array(),
		'grades_heading'         => array( 'material' ),
		'grades_note'            => array( 'material', 'grade' ),
		'grade_main'             => array(),
		'grade_also'             => array(),
		'grades_named_heading'   => array( 'material' ),
		'grades_named_note'      => array( 'material', 'grades' ),
		'grade_named'            => array(),
		'photos_heading'         => array(),
		'photos_hint'            => array(),
		'photos_fewer'           => array( 'units', 'business' ),
		'photos_none'            => array( 'date', 'business' ),
		'warranty_heading'       => array(),
		'warranty'               => array( 'date', 'business' ),
		'thanks'                 => array( 'business' ),
		'questions'              => array( 'business' ),
		'footer_note'            => array( 'address', 'date', 'business' ),
		'document_heading'       => array(),
		'closing_line'           => array(),
		'link_label'             => array(),
		// the labels of the invoice panel, the photos of before the work, and the full-size photos (ZRCPT_Finalize)
		'fullsize_gallery_label' => array(),
		'before_heading'         => array(),
		'before_note'            => array(),
		'after_heading'          => array(),
		'paid_invoice_heading'   => array(),
		'unpaid_invoice_heading' => array(),
		'invoice_number_label'   => array(),
		'invoice_numbers_label'  => array(),
		'open_invoice_label'     => array(),
		'scan_invoice_label'     => array(),
	);

	/** The name of the receipt's line on an invoice until the business gives it another, and one that older invoices carry: their line is found by it. */
	const LINK_LABELS = array( 'Receipt - Link', 'Installation Receipt - Link' );

	/** The names the business gave the line earlier: the option that remembers them. */
	const FORMER_LABELS_OPTION = 'zrcpt_link_labels';

	/** Words that mark an invoice line as paperwork, not work: such a line is never listed. */
	const PAPERWORK = array( 'discount', 'refund', 'credit', 'fee', 'tip', 'gratuity', 'receipt', 'location', 'tax', 'taxes', 'deposit', 'balance', 'payment' );

	/* ================================================================== the business's words */

	/** The neutral sentences. '' = printed only once the business writes it. */
	public static function wording_defaults(): array {
		return array(
			/* translators: {count} is the count with its unit word, for example "12 units" */
			'headline'               => __( 'Completed for this job: {count}.', 'zorderz' ),
			/* translators: {where} is where on the property, in the business's own words */
			'headline_where'         => __( 'Completed for this job: {count} ({where}).', 'zorderz' ),
			'headline_where_one'     => '',
			'headline_no_count'      => __( 'The work for this job is complete.', 'zorderz' ),
			'intro'                  => __( 'On {date}, {business} completed this work.', 'zorderz' ),
			/* translators: {materials} is a list of material names */
			'intro_materials'        => __( 'On {date}, {business} completed this work with {materials}.', 'zorderz' ),
			/* translators: {photos} is the number of photos */
			'photos_link'            => __( 'See the photos ({photos})', 'zorderz' ),
			'work_heading'           => __( 'What was done', 'zorderz' ),
			'also_heading'           => __( 'Also used on this job', 'zorderz' ),
			'colour'                 => __( 'Material color: {colour}.', 'zorderz' ),
			'documents_heading'      => __( 'Documents', 'zorderz' ),
			'specifications_heading' => __( 'Specifications', 'zorderz' ),
			'about_heading'          => __( 'About this material', 'zorderz' ),
			/* translators: {material} is what a material is called */
			'grades_heading'         => __( '{material}: the grades used', 'zorderz' ),
			/* translators: {material} is what a material is called, {grade} its main grade */
			'grades_note'            => __( 'More than one grade of {material} was used on this job. The specifications above are those of the main one, {grade}.', 'zorderz' ),
			'grade_main'             => __( 'Main grade', 'zorderz' ),
			'grade_also'             => __( 'Also used on this job', 'zorderz' ),
			/* translators: {material} is what a material is called */
			'grades_named_heading'   => __( '{material}: the grades on record', 'zorderz' ),
			/* translators: {material} is what a material is called, {grades} its grades, for example "Heavy and Light" */
			'grades_named_note'      => __( 'Our records of this job name more than one grade of {material}: {grades}.', 'zorderz' ),
			'grade_named'            => __( 'On record for this job', 'zorderz' ),
			'photos_heading'         => __( 'Photos of the work', 'zorderz' ),
			'photos_hint'            => __( 'Tap a photo to see it larger.', 'zorderz' ),
			'photos_fewer'           => '', // beside the hint, on a receipt with fewer photos than units
			'photos_none'            => __( 'This receipt was made without photos of the finished work.', 'zorderz' ),
			'warranty_heading'       => __( 'Warranty', 'zorderz' ),
			'warranty'               => '',
			'thanks'                 => '',
			'questions'              => __( 'Questions about this work? Contact {business}.', 'zorderz' ),
			'footer_note'            => __( 'This document is a receipt for the work completed at this address.', 'zorderz' ),
			'document_heading'       => '', // made from the item receipts are for, else "Completed Work" (ZRCPT_Receipt::heading())
			'closing_line'           => '',
			'link_label'             => self::LINK_LABELS[0], // the same in every language: the line is found again by it
			// ZRCPT_Finalize keeps the neutral words of its own labels
			'fullsize_gallery_label' => '',
			'before_heading'         => '',
			'before_note'            => '',
			'after_heading'          => '',
			'paid_invoice_heading'   => '',
			'unpaid_invoice_heading' => '',
			'invoice_number_label'   => '',
			'invoice_numbers_label'  => '',
			'open_invoice_label'     => '',
			'scan_invoice_label'     => '',
		);
	}

	/** The sentences this business wrote, checked: key => sentence. Anything that cannot be read is left out. */
	public static function configured_wording(): array {
		$raw = get_option( self::WORDING_OPTION, array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $key => $v ) {
			$s = self::sentence( (string) $key, $v );
			if ( null !== $s ) {
				$out[ (string) $key ] = $s;
			}
		}
		return $out;
	}

	/**
	 * One configured sentence, checked: a known key, plain text of at most MAX_SENTENCE characters, only the placeholders
	 * that key may use. The heading of an invoice nobody confirmed as paid may not say that it is. Null, with the reason
	 * in $why, when it is not that.
	 */
	public static function sentence( string $key, $value, &$why = '' ): ?string {
		$why = '';
		if ( ! isset( self::WORDING[ $key ] ) ) {
			$why = __( 'Not a sentence of the receipt.', 'zorderz' );
			return null;
		}
		if ( ! is_string( $value ) ) {
			$why = __( 'A sentence.', 'zorderz' );
			return null;
		}
		$s = trim( (string) preg_replace( '/\s+/u', ' ', strip_tags( $value ) ) );
		if ( self::length( $s ) > self::MAX_SENTENCE ) {
			$why = sprintf( /* translators: %d: a number */ __( 'At most %d characters.', 'zorderz' ), self::MAX_SENTENCE );
			return null;
		}
		preg_match_all( '/\{([a-z_]+)\}/', $s, $m );
		$other = array_diff( $m[1], self::WORDING[ $key ] );
		if ( $other ) {
			$allowed = self::WORDING[ $key ];
			$why     = $allowed
				/* translators: 1: a placeholder the sentence uses, 2: the placeholders it may use */
				? sprintf( __( 'It uses {%1$s}. It may use {%2$s}.', 'zorderz' ), reset( $other ), implode( '}, {', $allowed ) )
				/* translators: %s: a placeholder the sentence uses */
				: sprintf( __( 'It uses {%s}. It takes no placeholder.', 'zorderz' ), reset( $other ) );
			return null;
		}
		if ( 'link_label' === $key && ( self::length( $s ) > 60 || ! preg_match( '/\p{L}/u', $s ) ) ) {
			$why = __( 'The name of a line on an invoice: at most 60 characters, with a letter in it.', 'zorderz' );
			return null;
		}
		if ( 'unpaid_invoice_heading' === $key && preg_match( '/\bpaid\b|\bpayment in full\b/i', $s ) ) {
			$why = __( 'This heading is for an invoice that is not confirmed as paid: it may not say that it is.', 'zorderz' );
			return null;
		}
		return $s;
	}

	/** One sentence of the receipt, the business's or the neutral one, with its placeholders filled. Plain text. */
	public static function say( string $key, array $vars = array() ): string {
		$mine = self::configured_wording();
		$text = array_key_exists( $key, $mine ) ? $mine[ $key ] : (string) ( self::wording_defaults()[ $key ] ?? '' );
		$text = (string) apply_filters( 'zrcpt_receipt_wording', $text, $key, $vars );
		return self::fill( $text, $vars );
	}

	/** Fill {placeholders}. One without a value disappears; a value is never read as a template again. */
	public static function fill( string $template, array $vars ): string {
		$out = (string) preg_replace_callback( '/\{([a-z_]+)\}/', static function ( $m ) use ( $vars ) {
			return isset( $vars[ $m[1] ] ) ? (string) $vars[ $m[1] ] : '';
		}, $template );
		return trim( (string) preg_replace( array( '/\(\s*\)/u', '/\s+/u', '/\s+([.,])/u' ), array( '', ' ', '$1' ), $out ) );
	}

	/** Is this name of an invoice's line the one of the receipt's own link line: its name now, or one it had before? */
	public static function is_link_label( string $name ): bool {
		$now    = function_exists( 'zrcpt_document_convention' ) ? (string) zrcpt_document_convention( 'receipt_link_label' ) : self::say( 'link_label' );
		$former = get_option( self::FORMER_LABELS_OPTION, array() );
		$name   = trim( $name );
		return '' !== $name && in_array( $name, array_merge( array( $now ), self::LINK_LABELS, is_array( $former ) ? $former : array() ), true );
	}

	/**
	 * When the business's words change, whoever changes them (Receipts → Words, or an Identity Pack), the name that the
	 * link's line had is remembered: invoices written until then still have it.
	 */
	public static function remember_label( $before, $after = array() ): void {
		$was = is_array( $before ) ? trim( (string) ( $before['link_label'] ?? '' ) ) : '';
		$now = is_array( $after ) ? trim( (string) ( $after['link_label'] ?? '' ) ) : '';
		$all = get_option( self::FORMER_LABELS_OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		if ( '' !== $was && $was !== $now && ! in_array( $was, $all, true ) ) {
			$all[] = $was;
			update_option( self::FORMER_LABELS_OPTION, array_slice( $all, -20 ), false );
		}
	}

	/** Answers `zrcpt_receipt_section_text`: the labels ZRCPT_Finalize prints, where the business wrote its own. */
	public static function section_text( $text, $key = '' ) {
		$mine = self::configured_wording();
		$key  = (string) $key;
		return isset( $mine[ $key ] ) && '' !== $mine[ $key ] ? $mine[ $key ] : $text;
	}

	/** "a", "a and b", "a, b and c". */
	public static function join( array $items ): string {
		$items = array_values( array_filter( array_map( 'strval', $items ), 'strlen' ) );
		$n     = count( $items );
		if ( $n < 2 ) {
			return $n ? $items[0] : '';
		}
		$last = array_pop( $items );
		/* translators: 1: the items before the last, separated by commas 2: the last item */
		return sprintf( __( '%1$s and %2$s', 'zorderz' ), implode( ', ', $items ), $last );
	}

	/* ================================================================== where the work was */

	/** The business's words for where: a list of array( 'match' => string[], 'say' => string ). */
	public static function configured_where(): array {
		$raw = get_option( self::WHERE_OPTION, array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			$r = self::where_row( $row );
			if ( null !== $r && count( $out ) < self::MAX_WHERE ) {
				$out[] = $r;
			}
		}
		return $out;
	}

	/** One row of zrcpt_line_words, checked; null, with the reason in $why, when it cannot be read. */
	public static function where_row( $raw, &$why = '' ): ?array {
		$why = '';
		if ( ! is_array( $raw ) ) {
			$why = __( 'match (words of an invoice line) and say (how the receipt puts it).', 'zorderz' );
			return null;
		}
		$match = self::words( $raw['match'] ?? array(), $why );
		if ( null === $match ) {
			return null;
		}
		$say = is_scalar( $raw['say'] ?? null ) ? trim( strip_tags( (string) $raw['say'] ) ) : '';
		if ( ! $match || '' === $say || self::length( $say ) > 60 ) {
			$why = __( 'At least one word to match, and say: at most 60 characters.', 'zorderz' );
			return null;
		}
		return array( 'match' => $match, 'say' => $say );
	}

	/** Where the work was, in the order the business listed it: every `say` whose words are in the lines. */
	public static function where( string $line_text, array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			if ( self::has_word( $line_text, (array) $row['match'] ) && ! in_array( $row['say'], $out, true ) ) {
				$out[] = $row['say'];
			}
		}
		return $out;
	}

	/* ================================================================== the material cards */

	/** The cards this business prints, checked, through the filter a knowledge source may answer. */
	public static function configured_cards(): array {
		$raw = apply_filters( 'zrcpt_receipt_cards', get_option( self::CARDS_OPTION, array() ) );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			$c = self::card( $row );
			if ( null !== $c && count( $out ) < self::MAX_CARDS ) {
				$out[] = $c;
			}
		}
		return $out;
	}

	/**
	 * One card, checked:
	 *
	 *   title           what the material is called (required)
	 *   always          true: on every receipt
	 *   item            a catalog item id: shown when the receipt is about it, or a line names it
	 *   match           words of an invoice line that also show it
	 *   subtitle, url (a web address), badge, about, note      text
	 *   documents       [ { name, note } ]           its papers, such as a care sheet
	 *   specifications  [ { label, value, url } ]
	 *   pairs           [ { match, assume, rows } ]  what goes with it: rows are added to the specifications when the lines
	 *                                                or the notes name it (match), or when the lines carry an `assume` word
	 *   grades, usual_grade, colours, usual_colour     for a material that comes in more than one (ZRCPT_Grades::read());
	 *                                                a card without them has none of these keys
	 *
	 * Null, with the reason in $why, when it cannot be read.
	 */
	public static function card( $raw, &$why = '' ): ?array {
		$why = '';
		if ( ! is_array( $raw ) ) {
			$why = __( 'A map with at least a title.', 'zorderz' );
			return null;
		}
		$title = self::line( $raw['title'] ?? '', 120 );
		if ( '' === $title ) {
			$why = __( 'A card needs a title.', 'zorderz' );
			return null;
		}
		$url = self::web_address( $raw['url'] ?? '' );
		if ( '' === $url && ! empty( $raw['url'] ) ) {
			$why = __( 'url is a web address (https).', 'zorderz' );
			return null;
		}
		$match = self::words( $raw['match'] ?? array(), $why );
		if ( null === $match ) {
			return null;
		}
		$item   = is_scalar( $raw['item'] ?? '' ) ? strtolower( trim( (string) ( $raw['item'] ?? '' ) ) ) : '';
		$item   = (string) preg_replace( '/[^a-z0-9_\-]/', '', $item );
		$always = in_array( $raw['always'] ?? false, array( true, 1, '1' ), true );
		if ( ! $always && '' === $item && ! $match ) {
			$why = __( 'Say when it is shown: always, item or match.', 'zorderz' );
			return null;
		}
		$pairs = array();
		foreach ( is_array( $raw['pairs'] ?? null ) ? array_slice( $raw['pairs'], 0, 8 ) : array() as $p ) {
			$pm = is_array( $p ) ? self::words( $p['match'] ?? array() ) : null;
			$pa = is_array( $p ) ? self::words( $p['assume'] ?? array() ) : null;
			$pr = is_array( $p ) ? self::rows( $p['rows'] ?? array() ) : array();
			if ( null === $pm || null === $pa || ( ! $pm && ! $pa ) || ! $pr ) {
				$why = __( 'A pair needs words (match or assume) and rows.', 'zorderz' );
				return null;
			}
			$pairs[] = array( 'match' => $pm, 'assume' => $pa, 'rows' => $pr );
		}
		$documents = array();
		foreach ( is_array( $raw['documents'] ?? null ) ? array_slice( $raw['documents'], 0, self::MAX_ROWS ) : array() as $d ) {
			$name = self::line( is_array( $d ) ? ( $d['name'] ?? '' ) : $d, 120 );
			if ( '' !== $name ) {
				$documents[] = array( 'name' => $name, 'note' => self::line( is_array( $d ) ? ( $d['note'] ?? '' ) : '', 200 ) );
			}
		}
		$grades = ZRCPT_Grades::read( $raw, $why );
		if ( null === $grades ) {
			return null;
		}
		return array(
			'title'          => $title,
			'always'         => $always,
			'item'           => $item,
			'match'          => $match,
			'subtitle'       => self::line( $raw['subtitle'] ?? '', 300 ),
			'url'            => $url,
			'badge'          => self::line( $raw['badge'] ?? '', 120 ),
			'documents'      => $documents,
			'specifications' => self::rows( $raw['specifications'] ?? array() ),
			'about'          => self::line( $raw['about'] ?? '', self::MAX_TEXT ),
			'note'           => self::line( $raw['note'] ?? '', self::MAX_TEXT ),
			'pairs'          => $pairs,
		) + $grades;
	}

	/** Specification rows: [ { label, value, url } ]; a row with no label or value is dropped. */
	public static function rows( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? array_slice( $raw, 0, self::MAX_ROWS ) : array() as $r ) {
			$label = is_array( $r ) ? self::line( $r['label'] ?? '', 80 ) : '';
			$value = is_array( $r ) ? self::line( $r['value'] ?? '', 240 ) : '';
			if ( '' !== $label && '' !== $value ) {
				$out[] = array( 'label' => $label, 'value' => $value, 'url' => self::web_address( $r['url'] ?? '' ) );
			}
		}
		return $out;
	}

	/**
	 * The cards this receipt shows, in the business's order, each with the rows of what goes with it.
	 *
	 * @param array    $cards     configured_cards()
	 * @param string   $item      the receipt's own item ('' = any completed job)
	 * @param string[] $items     ids of the catalog items the lines name
	 * @param string   $line_text the invoice's lines: the only thing that shows an item was used
	 * @param string   $note_text notes: may add a pair's rows to a card already shown, never a card
	 * @param array    $picks     ZRCPT_Grades::picks(): the grade and colour somebody picked, by card
	 * @param array    $cut       what the shop cut (ZRCPT_Grades::decide())
	 * @param string[] $by_line   the same lines, one text each: a grade belongs to the material its own line names; without
	 *                            them $line_text is one line
	 * @param string   $older     the customer's other notes: they add a pair's rows as well, and no grade beside what is said of the job
	 * @return array the cards; one of a material in grades or colours also has `blocks` (its second card), `material` (what
	 *               was decided), and `told` (ZRCPT_Grades::told(): the same in words, and what somebody has to look at)
	 */
	public static function pick_cards( array $cards, string $item, array $items, string $line_text, string $note_text = '', array $picks = array(), array $cut = array(), array $by_line = array(), string $older = '' ): array {
		$item = strtolower( $item );
		$ids  = array_map( 'strtolower', array_map( 'strval', $items ) );
		$out  = array();
		$here = array_filter( $cards, static function ( $c ) use ( $item, $ids, $line_text ) {
			return $c['always']
				|| ( '' !== $c['item'] && ( $c['item'] === $item || in_array( $c['item'], $ids, true ) ) )
				|| ( $c['match'] && self::has_word( $line_text, $c['match'] ) );
		} );
		foreach ( $here as $n => $c ) {
			if ( ! empty( $c['grades'] ) || ! empty( $c['colours'] ) ) {
				$of = ZRCPT_Grades::about( $c, array_diff_key( $here, array( $n => 1 ) ), $by_line ? $by_line : array( $line_text ) );
				$is = ZRCPT_Grades::decide( $c, (array) ( $picks[ ZRCPT_Grades::key( $c ) ] ?? array() ), $cut, $of, $note_text, $older );
				$c  = array( 'material' => $is, 'told' => ZRCPT_Grades::told( $c, $is ) ) + ZRCPT_Grades::apply( $c, $is );
			}
			foreach ( $c['pairs'] as $p ) {
				if ( ( $p['match'] && self::has_word( $line_text . ' ' . $note_text . ' ' . $older, $p['match'] ) ) || ( $p['assume'] && self::has_word( $line_text, $p['assume'] ) ) ) {
					$c['specifications'] = array_merge( $c['specifications'], $p['rows'] );
				}
			}
			unset( $c['pairs'], $c['match'], $c['always'] );
			$out[] = $c;
		}
		return $out;
	}

	/* ================================================================== the invoice's lines */

	/** What one line is called: its name, or the first sentence of its description when it has none. */
	public static function line_name( $line ): string {
		$name = is_array( $line ) ? trim( (string) ( $line['name'] ?? '' ) ) : '';
		if ( '' !== $name ) {
			return $name;
		}
		$text = is_array( $line ) ? trim( (string) ( $line['description'] ?? '' ) ) : trim( (string) $line );
		return trim( (string) ( preg_split( '/(?<=[.;!?])\s+|\R/u', $text )[0] ?? '' ) );
	}

	/** Every word of the lines that are work, for matching. */
	public static function line_text( array $lines ): string {
		return implode( ' ', self::line_texts( $lines ) );
	}

	/** The same, one text for each line. @return string[] */
	public static function line_texts( array $lines ): array {
		$out = array();
		foreach ( $lines as $l ) {
			$s = is_array( $l ) ? trim( (string) ( $l['name'] ?? '' ) . ' ' . (string) ( $l['description'] ?? '' ) ) : trim( (string) $l );
			if ( '' !== $s && ! self::is_paperwork( $l ) && ! self::not_done( $l ) ) {
				$out[] = $s;
			}
		}
		return $out;
	}

	/**
	 * Is this line paperwork (a discount, a tax, a receipt link, a place) and not work? Asked of what the line is called,
	 * so "Two lamps" described as "tax included" stays work, and by whole words, so "tax" is not in "taxi". A line with a
	 * negative amount is an adjustment whatever it is called.
	 */
	public static function is_paperwork( $line ): bool {
		if ( self::is_link_label( is_array( $line ) ? (string) ( $line['name'] ?? '' ) : (string) $line ) ) {
			return true;
		}
		if ( is_array( $line ) ) {
			foreach ( array( $line['unit_cost'] ?? null, $line['amount'] ?? null ) as $m ) {
				$m = is_array( $m ) ? ( $m['amount'] ?? null ) : $m;
				if ( is_numeric( $m ) && (float) $m < 0 ) {
					return true;
				}
			}
		}
		$words = array_filter( array_map( 'trim', array_map( 'strval', (array) apply_filters( 'zrcpt_paperwork_words', self::PAPERWORK ) ) ), 'strlen' );
		return self::has_word( self::line_name( $line ), $words );
	}

	/** Is this an option nobody took, or a thing taken back: a line whose quantity is a number, and not above 0? */
	public static function not_done( $line ): bool {
		$qty = is_array( $line ) ? ( $line['qty'] ?? null ) : null;
		return is_numeric( $qty ) && (float) $qty <= 0;
	}

	/** What was done: what the lines are called, once each, as the customer's own invoice has them. */
	public static function work_items( array $lines ): array {
		$out = array();
		foreach ( $lines as $l ) {
			$s = self::is_paperwork( $l ) || self::not_done( $l ) ? '' : self::public_text( self::line_name( $l ) );
			if ( '' !== $s && ! in_array( $s, $out, true ) ) {
				$out[] = $s;
			}
			if ( count( $out ) >= self::MAX_LINES ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * One line's words as a public page may show them, or ''. A price, a link, an email address and a phone number are
	 * cut out; a line that carries an access code, or a customer detail still in its code, is not shown.
	 */
	public static function public_text( string $s ): string {
		$s = trim( (string) preg_replace( '/\s+/u', ' ', strip_tags( $s ) ) );
		if ( '' === $s || false !== strpos( $s, '⟦' ) ) {
			return '';
		}
		if ( class_exists( 'ZDZ_Sealed' ) && method_exists( 'ZDZ_Sealed', 'has_code' ) && ZDZ_Sealed::has_code( $s ) ) {
			return '';
		}
		// The prices first, each whole, in any currency, whichever side its sign is on: "1 250 0000" would read as a phone number.
		$s = class_exists( 'ZDZ_Money_Text' ) ? ZDZ_Money_Text::without( $s, true ) : (string) preg_replace( '/(?:[$€£¥]|\b(?:USD|CAD|AUD|NZD|GBP|EUR)\b)\s?\d[\d.,]*|\d[\d.,]*\s?(?:[€£¥]|\b(?:USD|CAD|AUD|NZD|GBP|EUR)\b)/u', '', $s );
		$s = (string) preg_replace( array(
			'#\bhttps?://\S+|\bwww\.\S+#iu',
			'/[^\s@<>()]+@[^\s@<>()]+\.[^\s@<>()]+/u',
			'/(?<![\p{L}\p{N}.])(?:\+?\d{1,3}[\s.\-]?)?(?:\(?\d{2,4}\)?[\s.\-]?)?\d{3}[\s.\-]\d{4}(?!\d)/u',
		), '', $s );
		$s = trim( (string) preg_replace( array( '/\(\s*\)/u', '/\s+/u', '/\s+([.,])/u' ), array( '', ' ', '$1' ), $s ), " \t-,;:|/@" );
		return preg_match( '/\p{L}{2}/u', $s ) ? self::cut( $s, self::MAX_LINE ) : '';
	}

	/* ================================================================== the address */

	/** The street line: what comes before the first comma or line break. */
	public static function street( string $address ): string {
		return self::line( preg_split( '/[,\r\n]/u', trim( $address ) )[0] ?? '', self::MAX_ADDRESS );
	}

	/* ================================================================== the build */

	/**
	 * Build one receipt.
	 *
	 * @param array $f {
	 *   heading        the document's heading
	 *   install_date   the work date, as printed
	 *   address        the job's address: its street is printed, the whole of it tells two houses apart
	 *   count          units on the invoice; 0 when none was found
	 *   count_words    that count with its unit word ("12 units")
	 *   parts          string[] the count by kind, as phrases; given only when the kinds make up the whole count
	 *   units          the unit word, plural
	 *   lines          the invoice's lines: array( name, description ), or strings
	 *   list_lines     bool, list what the lines are called (default yes)
	 *   item           the receipt's own catalog item ('' = any completed job)
	 *   items          [ { id, label, own } ] the catalog items the lines name; own: what the receipt is about
	 *   notes          the notes of the work: they may add a detail to an item the lines name
	 *   older_notes    the customer's other notes, the same
	 *   beside_lines   string[] what else the invoice says: its reference and its description
	 *   where          string[] where the work was, when it is known otherwise (an invoice picture)
	 *   colour         the colour the shop recorded; '' = not stated
	 *   picks          ZRCPT_Grades::picks(): the grade and colour somebody picked for a material
	 *   cut            what the shop cut: { grade: string[], color: string[], sure, doubt } (ZRCPT_Grades::decide())
	 *   photo_urls     string[] the checked photos, in order
	 *   no_photos      bool, somebody chose to make it without a photo
	 *   invoice_links  number => customer-facing link
	 *   closing_line   the business's closing line
	 *   picture        bool, the facts were read from an uploaded invoice
	 * }
	 * @return array|WP_Error the record ZRCPT_Writer::receipt() makes, plus address_full, total_units, photo_count, materials
	 */
	public static function build( array $f ) {
		try {
			return self::assemble( $f );
		} catch ( \Throwable $e ) {
			// refused with a code of where it stopped, never a fatal error in the person's request
			$why = strtolower( str_replace( '\\', '_', get_class( $e ) ) ) . '_line_' . (int) $e->getLine();
			return new WP_Error( 'zrcpt_build_error', '', array( 'why' => $why ) );
		}
	}

	private static function assemble( array $f ) {
		$ok = self::check( $f );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$words  = self::words_for( $f );
		$record = ZRCPT_Writer::receipt( $words, array(
			'heading'       => (string) ( $f['heading'] ?? '' ),
			'install_date'  => trim( (string) $f['install_date'] ),
			'photo_urls'    => array_values( (array) $f['photo_urls'] ),
			'invoice_links' => (array) ( $f['invoice_links'] ?? array() ),
			'closing_line'  => (string) ( $f['closing_line'] ?? '' ),
			'contact'       => self::contact(),
		) );
		$record['address_full'] = trim( (string) $f['address'] );
		$record['total_units']  = self::count_of( $f );
		$record['photo_count']  = count( (array) $f['photo_urls'] );
		$record['materials']    = array_values( array_filter( array_column( $words['cards'], 'told' ) ) );
		return $record;
	}

	/**
	 * What no receipt is made without: a work date, a photo (unless `no_photos` says that somebody chose to make it without:
	 * the page then says so), and a street that gives the page a name of its own. A page
	 * with no name would be matched to somebody else's receipt. From an invoice picture the street needs a house number
	 * too: "Example Road" alone would match an earlier receipt on the same road, with no invoice number to tell them apart.
	 *
	 * @return true|WP_Error
	 */
	public static function check( array $f ) {
		$picture = ! empty( $f['picture'] );
		if ( '' === trim( (string) ( $f['install_date'] ?? '' ) ) ) {
			return new WP_Error( 'zrcpt_no_date', '', array( 'why' => 'install_date', 'picture' => $picture ) );
		}
		if ( empty( $f['no_photos'] ) && ! array_filter( (array) ( $f['photo_urls'] ?? array() ) ) ) {
			return new WP_Error( 'zrcpt_no_photos', '', array( 'why' => 'photos', 'picture' => $picture ) );
		}
		$street = self::street( (string) ( $f['address'] ?? '' ) );
		if ( '' === $street || '' === ZRCPT_Writer::slug( $street ) ) {
			return new WP_Error( 'zrcpt_no_address', '', array( 'why' => '' === $street ? 'address' : 'address_slug', 'picture' => $picture ) );
		}
		if ( $picture && ! preg_match( '/\d/u', $street ) ) {
			return new WP_Error( 'zrcpt_no_address', '', array( 'why' => 'house_number', 'picture' => true ) );
		}
		return true;
	}

	/** The units a job had: a whole number, or a fraction (2.5 yards); 0 when none was found. */
	private static function count_of( array $f ) {
		$n = max( 0, round( (float) ( $f['count'] ?? 0 ), 2 ) );
		return floor( $n ) === $n ? (int) $n : $n;
	}

	/** The words of the page (ZRCPT_Writer::page() is the shape). */
	public static function words_for( array $f ): array {
		$street    = self::street( (string) ( $f['address'] ?? '' ) );
		$count     = self::count_of( $f );
		$photos    = count( (array) ( $f['photo_urls'] ?? array() ) );
		$parts     = array_values( array_filter( array_map( 'strval', (array) ( $f['parts'] ?? array() ) ), 'strlen' ) );
		$lines     = (array) ( $f['lines'] ?? array() );
		$line_text = self::line_text( $lines );
		$items     = array_values( array_filter( (array) ( $f['items'] ?? array() ), 'is_array' ) );
		$cards     = self::pick_cards( self::configured_cards(), (string) ( $f['item'] ?? '' ), array_column( $items, 'id' ), $line_text, (string) ( $f['notes'] ?? '' ), (array) ( $f['picks'] ?? array() ), (array) ( $f['cut'] ?? array() ), array_merge( self::line_texts( $lines ), array_filter( array_map( 'strval', (array) ( $f['beside_lines'] ?? array() ) ), 'strlen' ) ), (string) ( $f['older_notes'] ?? '' ) );

		$where = array_filter( array_map( array( __CLASS__, 'public_text' ), array_map( 'strval', (array) ( $f['where'] ?? array() ) ) ), 'strlen' );
		$where = array_values( array_unique( array_merge( $where, self::where( $line_text, self::configured_where() ) ) ) );

		$count_words = count( $parts ) > 1 ? self::join( $parts ) : trim( (string) ( $f['count_words'] ?? '' ) );
		if ( $count <= 0 ) {
			$count_words = '';
		} elseif ( '' === $count_words ) {
			$count_words = (string) $count;
		}
		$vars = array(
			'count'     => $count_words,
			'units'     => (string) ( $f['units'] ?? '' ),
			'where'     => self::join( $where ),
			'materials' => self::join( array_column( $cards, 'title' ) ),
			'address'   => $street,
			'date'      => trim( (string) ( $f['install_date'] ?? '' ) ),
			'business'  => self::business(),
			'colour'    => self::colour_said( $cards, trim( (string) ( $f['colour'] ?? '' ) ) ),
		);

		return array(
			'address_short' => $street,
			'headline'      => self::headline( $count, $where, $vars ),
			'intro'         => self::say( $cards ? 'intro_materials' : 'intro', $vars ),
			'unit_summary'  => '' === $count_words ? '' : $count_words . ( $where ? ' (' . implode( ', ', $where ) . ')' : '' ),
			'sections'      => self::sections( $f, $lines, $items, $cards, $vars ),
			'colour'        => '' !== $vars['colour'] ? self::say( 'colour', $vars ) : '',
			'cards'         => $cards,
			'card_headings' => array(
				'documents'      => self::say( 'documents_heading' ),
				'specifications' => self::say( 'specifications_heading' ),
				'about'          => self::say( 'about_heading' ),
			),
			'photos_link'   => self::photos_link( (string) $photos ),
			'photos_head'   => self::say( 'photos_heading' ),
			'photos_none'   => $photos ? '' : self::say( 'photos_none', $vars ),
			'photos_note'   => trim( self::say( 'photos_hint' ) . ' ' . ( $count > $photos ? self::say( 'photos_fewer', $vars ) : '' ) ),
			'warranty'      => array( self::say( 'warranty_heading', $vars ), self::say( 'warranty', $vars ) ),
			'thanks'        => self::say( 'thanks', $vars ),
			'questions'     => self::say( 'questions', $vars ),
			'footer_note'   => self::say( 'footer_note', $vars ),
		);
	}

	/** The colour the sentence states: that of the cards, so that no two places of a receipt name another one, else the one the shop recorded. */
	private static function colour_said( array $cards, string $recorded ): string {
		$of = array_values( array_unique( array_filter( array_map( static function ( $c ) { return (string) ( $c['told']['colour'] ?? '' ); }, $cards ), 'strlen' ) ) );
		return $of ? self::join( $of ) : $recorded;
	}

	private static function headline( $count, array $where, array $vars ): string {
		if ( $count <= 0 ) {
			return self::say( 'headline_no_count', $vars );
		}
		if ( ! $where ) {
			return self::say( 'headline', $vars );
		}
		$one = 1 === count( $where ) ? self::say( 'headline_where_one', $vars ) : '';
		return '' !== $one ? $one : self::say( 'headline_where', $vars );
	}

	/** What was done, and the other items the lines name that have no card of their own. */
	private static function sections( array $f, array $lines, array $items, array $cards, array $vars ): array {
		$out  = array();
		$work = false === ( $f['list_lines'] ?? true ) ? array() : self::work_items( $lines );
		if ( $work ) {
			$out[] = array( 'heading' => self::say( 'work_heading', $vars ), 'items' => $work );
		}
		$carded = array_filter( array_column( $cards, 'item' ), 'strlen' );
		$also   = array();
		foreach ( $items as $it ) {
			$label = trim( (string) ( $it['label'] ?? '' ) );
			if ( '' !== $label && empty( $it['own'] ) && ! in_array( strtolower( (string) ( $it['id'] ?? '' ) ), $carded, true ) && ! in_array( $label, array_merge( $also, $work ), true ) ) {
				$also[] = $label;
			}
		}
		if ( $also ) {
			$out[] = array( 'heading' => self::say( 'also_heading', $vars ), 'items' => $also );
		}
		return $out;
	}

	/** The link to the photos, its number apart (before, number, after): removing a photo rewrites only the number. */
	private static function photos_link( string $n ): array {
		$mark = "\x01";
		$text = self::say( 'photos_link', array( 'photos' => $mark ) );
		$at   = strpos( $text, $mark );
		return false === $at ? array( $text, '', '' ) : array( substr( $text, 0, $at ), $n, substr( $text, $at + 1 ) );
	}

	private static function business(): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::name() : (string) get_bloginfo( 'name' );
	}

	/**
	 * How the customer reaches the business: phone, email address and web site, as the Business Profile has them. An
	 * email address the business never set (the profile then answers with the site administrator's) is not printed.
	 */
	public static function contact(): array {
		if ( ! class_exists( 'ZDZ_Business_Profile' ) ) {
			return array( 'phone' => '', 'email' => '', 'web' => '' );
		}
		$email = trim( (string) ZDZ_Business_Profile::get( 'contact.email', '' ) );
		if ( '' !== $email && 0 === strcasecmp( $email, trim( (string) get_option( 'admin_email', '' ) ) ) ) {
			$email = '';
		}
		$web = trim( (string) ZDZ_Business_Profile::get( 'web.marketing_domain', '' ) );
		if ( '' !== $web && ! preg_match( '#^https?://#i', $web ) ) {
			$web = 'https://' . $web;
		}
		return array(
			'phone' => trim( (string) ZDZ_Business_Profile::get( 'contact.phone', '' ) ),
			'email' => is_email( $email ) ? $email : '',
			'web'   => self::web_address( $web ),
		);
	}

	/* ================================================================== refusals, said plainly */

	/** What the person reads when no receipt was made. Never a technical text; a reference for the one that is a fault. */
	public static function refusal( WP_Error $e ): string {
		$data    = $e->get_error_data();
		$picture = is_array( $data ) && ! empty( $data['picture'] );
		switch ( (string) $e->get_error_code() ) {
			case 'zrcpt_no_date':
				return __( 'Type the date the work was done, then press Generate again.', 'zorderz' );
			case 'zrcpt_no_photos':
				return __( 'No photos were found for this receipt. Add the photos, then press Generate again.', 'zorderz' );
			case 'zrcpt_no_address':
				return $picture
					? __( 'No street address was read from the invoice picture, so no receipt was made. Find the job by lookup instead, or try a clearer picture.', 'zorderz' )
					: __( 'This invoice has no street address the receipt can use, so no receipt was made. Check the customer\'s address in the billing system, then press Generate again.', 'zorderz' );
			default:
				/* translators: %s: an error code to pass on */
				return sprintf( __( 'The receipt could not be built. Press Generate again. If it happens again, tell your administrator (reference: %s).', 'zorderz' ), (string) $e->get_error_code() );
		}
	}

	/**
	 * One log line per refusal: where, which kind and why, as codes, and who asked. Never a customer detail, and never a
	 * message's text (it can carry one).
	 */
	public static function refusal_line( string $path, WP_Error $e, int $user_id, string $version ): string {
		$data = $e->get_error_data();
		$code = static function ( $s ): string {
			return (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $s ) );
		};
		return sprintf( 'ZRCPT %s refused: path=%s kind=%s why=%s user=%d', $version, $code( $path ), $code( $e->get_error_code() ), $code( is_array( $data ) ? ( $data['why'] ?? '' ) : '' ), $user_id );
	}

	/**
	 * What the reviewer should check before approving: a fact the receipt could not be sure of is said, never guessed.
	 *
	 * @param array $record build()'s answer
	 * @param array $checks what the invoice reader wants checked
	 * @param array $may    which sources the reviewer may be told of (ZRCPT_Grades::may_see())
	 */
	public static function warnings( array $record, bool $picture, array $checks = array(), array $may = array() ): array {
		$w = array_values( array_filter( array_map( 'strval', $checks ), 'strlen' ) );
		foreach ( (array) ( $record['materials'] ?? array() ) as $m ) {
			$w = array_merge( $w, ZRCPT_Grades::checks( (array) $m, $may ) );
		}
		if ( ! $picture && (float) ( $record['total_units'] ?? 0 ) <= 0 ) {
			$w[] = __( 'No count was found on this invoice, so the receipt gives none. Check it before sending.', 'zorderz' );
		}
		return array_values( array_unique( $w ) );
	}

	/* ================================================================== small helpers */

	/** A match list, checked: words or phrases of 2 to 80 characters, at most MAX_WORDS, lower-cased. Null + $why when not. */
	public static function words( $raw, &$why = '' ): ?array {
		$why = '';
		if ( is_string( $raw ) ) {
			$raw = explode( ',', $raw );
		}
		if ( ! is_array( $raw ) ) {
			$why = __( 'A list of words.', 'zorderz' );
			return null;
		}
		$out = array();
		foreach ( $raw as $w ) {
			$w = is_scalar( $w ) ? self::lower( trim( (string) preg_replace( '/\s+/u', ' ', (string) $w ) ) ) : '';
			if ( '' === $w ) {
				continue;
			}
			if ( self::length( $w ) < 2 || self::length( $w ) > 80 ) {
				$why = __( 'Each word is 2 to 80 characters.', 'zorderz' );
				return null;
			}
			$out[ $w ] = $w;
		}
		if ( count( $out ) > self::MAX_WORDS ) {
			$why = sprintf( /* translators: %d: a number */ __( 'At most %d words.', 'zorderz' ), self::MAX_WORDS );
			return null;
		}
		return array_values( $out );
	}

	/** Is one of these words in the text, as a word of its own (a plural s aside)? */
	public static function has_word( string $text, array $words ): bool {
		foreach ( $words as $w ) {
			if ( self::words_at( $text, (string) $w ) ) {
				return true;
			}
		}
		return false;
	}

	/** Where such a word stands in the text (in bytes), each time; none inside another word of any alphabet. @return int[] */
	public static function words_at( string $text, string $word ): array {
		return '' !== $word && preg_match_all( '/(?<![\p{L}\p{N}\p{M}])' . preg_quote( $word, '/' ) . 's?(?![\p{L}\p{N}\p{M}])/iu', $text, $m, PREG_OFFSET_CAPTURE ) ? array_map( 'intval', array_column( $m[0], 1 ) ) : array();
	}

	/** One line of plain text, at most $max characters. */
	public static function line( $v, int $max ): string {
		return is_scalar( $v ) ? self::cut( trim( (string) preg_replace( '/\s+/u', ' ', strip_tags( (string) $v ) ) ), $max ) : '';
	}

	/** A web address (https or http), or ''. */
	private static function web_address( $v ): string {
		$v = is_scalar( $v ) ? trim( (string) $v ) : '';
		return preg_match( '#^https?://[^\s"<>]+$#i', $v ) && self::length( $v ) <= 500 ? $v : '';
	}

	private static function cut( string $s, int $max ): string {
		return self::length( $s ) > $max ? rtrim( function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max - 1, 'UTF-8' ) : substr( $s, 0, $max - 3 ) ) . '…' : $s;
	}

	public static function length( string $s ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $s, 'UTF-8' ) : strlen( $s );
	}

	public static function lower( string $s ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/** The first letter as a capital. */
	public static function first_upper( string $s ): string {
		return function_exists( 'mb_substr' ) ? mb_strtoupper( mb_substr( $s, 0, 1, 'UTF-8' ), 'UTF-8' ) . mb_substr( $s, 1, null, 'UTF-8' ) : ucfirst( $s );
	}
}
