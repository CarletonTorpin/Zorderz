<?php
/**
 * ZRCPT_Words_Page: Receipts → Words, for administrators: what a receipt says, in the business's own words.
 *
 *   - every sentence and label of the page, the closing line, and the name of the receipt's line on an invoice
 *     (zrcpt_wording); a box shows what is printed now, the neutral words until somebody writes others;
 *   - the words for where the work was (zrcpt_line_words);
 *   - the material cards (zrcpt_cards).
 *
 * An Identity Pack writes the same three settings. Both go through the receipt's own checks (ZRCPT_Receipt_Builder:
 * sentence(), where_row(), card()), so nothing can be kept here that a receipt would not print.
 *
 * All or nothing: with one thing that cannot be kept, nothing is, and the page comes back with everything that was typed
 * and the reason beside it. The same when somebody else changed the words since the page was opened: then a second press
 * replaces theirs.
 *
 * A list is one row a line, its columns apart by "|" ("\|" is that sign itself).
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRCPT_Words_Page {

	const SLUG   = 'zrcpt-words';
	const ACTION = 'zrcpt_save_words';
	const BLANKS = 3; // empty rows at the end of the words for where

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 11 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'update_option_' . ZRCPT_Receipt_Builder::WORDING_OPTION, array( 'ZRCPT_Receipt_Builder', 'remember_label' ), 10, 2 );
		add_action( 'delete_option', static function ( $option ) { // before it is gone
			if ( ZRCPT_Receipt_Builder::WORDING_OPTION === $option ) {
				ZRCPT_Receipt_Builder::remember_label( get_option( ZRCPT_Receipt_Builder::WORDING_OPTION, array() ) );
			}
		} );
	}

	public static function menu(): void {
		if ( ! ZRCPT_Privacy_View::on() ) {
			add_submenu_page( 'edit.php?post_type=' . ZRCPT_Receipt::POST_TYPE, __( 'What receipts say', 'zorderz' ), __( 'Words', 'zorderz' ), 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
		}
	}

	public static function url( array $more = array() ): string {
		return add_query_arg( array( 'post_type' => ZRCPT_Receipt::POST_TYPE, 'page' => self::SLUG ) + $more, admin_url( 'edit.php' ) );
	}

	/** The sentences by where they stand on the paper: heading => ( key => what it is ). */
	public static function groups(): array {
		return array(
			__( 'At the top', 'zorderz' )                     => array(
				'document_heading'   => __( 'What the document is called', 'zorderz' ),
				'headline'           => __( 'The count', 'zorderz' ),
				'headline_where'     => __( 'The count, with where the work was', 'zorderz' ),
				'headline_where_one' => __( 'The same, when it was in one place only', 'zorderz' ),
				'headline_no_count'  => __( 'When the invoice has no count', 'zorderz' ),
				'intro'              => __( 'The sentence under it', 'zorderz' ),
				'intro_materials'    => __( 'The same, with the materials used', 'zorderz' ),
				'colour'             => __( 'The color that the shop recorded', 'zorderz' ),
			),
			__( 'What was done, and the materials', 'zorderz' ) => array(
				'work_heading'           => __( 'Heading of what was done', 'zorderz' ),
				'also_heading'           => __( 'Heading of the other items', 'zorderz' ),
				'documents_heading'      => __( 'On a card: its papers', 'zorderz' ),
				'specifications_heading' => __( 'On a card: its specifications', 'zorderz' ),
				'about_heading'          => __( 'On a card: about it', 'zorderz' ),
				'grades_heading'         => __( 'When more than one grade was used: heading of the second card', 'zorderz' ),
				'grades_note'            => __( 'The line under it', 'zorderz' ),
				'grade_main'             => __( 'Beside the main grade', 'zorderz' ),
				'grade_also'             => __( 'Beside each other grade', 'zorderz' ),
				'grades_named_heading'   => __( 'When the records do not name the same grade: heading of the second card', 'zorderz' ),
				'grades_named_note'      => __( 'The line under it', 'zorderz' ),
				'grade_named'            => __( 'Beside each of these grades', 'zorderz' ),
				'warranty_heading'       => __( 'Heading of the warranty', 'zorderz' ),
				'warranty'               => __( 'The warranty', 'zorderz' ),
			),
			__( 'Photos', 'zorderz' )                         => array(
				'photos_link'            => __( 'The link down to the photos', 'zorderz' ),
				'photos_heading'         => __( 'Heading of the photos', 'zorderz' ),
				'photos_hint'            => __( 'The line under them', 'zorderz' ),
				'photos_fewer'           => __( 'Beside it, with fewer photos than units', 'zorderz' ),
				'photos_none'            => __( 'On a receipt made without photos', 'zorderz' ),
				'fullsize_gallery_label' => __( 'Heading of the photos in full size', 'zorderz' ),
				'before_heading'         => __( 'Heading of the before photos', 'zorderz' ),
				'before_note'            => __( 'The line under it', 'zorderz' ),
				'after_heading'          => __( 'Heading of the after photos', 'zorderz' ),
			),
			__( 'The invoice', 'zorderz' )                    => array(
				'paid_invoice_heading'   => __( 'Heading, when it is confirmed as paid', 'zorderz' ),
				'unpaid_invoice_heading' => __( 'Heading, when it is not', 'zorderz' ),
				'invoice_number_label'   => __( 'Before its number', 'zorderz' ),
				'invoice_numbers_label'  => __( 'Before several numbers', 'zorderz' ),
				'open_invoice_label'     => __( 'The button that opens it', 'zorderz' ),
				'scan_invoice_label'     => __( 'Under its QR code', 'zorderz' ),
				'link_label'             => __( 'The name of the line on the invoice that holds the receipt\'s link', 'zorderz' ),
			),
			__( 'At the end', 'zorderz' )                     => array(
				'closing_line' => __( 'A closing line, such as "Tax included."', 'zorderz' ),
				'thanks'       => __( 'A thank-you line', 'zorderz' ),
				'questions'    => __( 'Whom to ask', 'zorderz' ),
				'footer_note'  => __( 'What the document is', 'zorderz' ),
			),
		);
	}

	/** What a sentence says until the business writes its own. */
	public static function neutral( string $key ): string {
		return (string) ( ZRCPT_Finalize::LABELS[ $key ] ?? ZRCPT_Receipt_Builder::wording_defaults()[ $key ] ?? '' );
	}

	/** A mark of the three settings as they are, to see whether somebody changed them meanwhile. */
	private static function seen(): string {
		return hash( 'sha256', (string) wp_json_encode( array( get_option( ZRCPT_Receipt_Builder::WORDING_OPTION, array() ), get_option( ZRCPT_Receipt_Builder::WHERE_OPTION, array() ), get_option( ZRCPT_Receipt_Builder::CARDS_OPTION, array() ) ) ) );
	}

	/* ================================================================== lists as lines */

	/** Rows as lines of text, their columns apart by " | "; empty columns at the end are left off. */
	public static function to_lines( array $rows ): string {
		return implode( "\n", array_map( static function ( $row ) {
			$cells = array_map( static function ( $c ) { return str_replace( '|', '\\|', (string) $c ); }, array_values( $row ) );
			while ( $cells && '' === end( $cells ) ) {
				array_pop( $cells );
			}
			return implode( ' | ', $cells );
		}, $rows ) );
	}

	/** Lines of text as rows of $n columns, or null when a line has more; a line with nothing on it is passed over. */
	public static function from_lines( string $text, int $n ): ?array {
		$out = array();
		foreach ( preg_split( '/\R/u', $text ) as $line ) {
			$cells = array_map( static function ( $c ) { return trim( str_replace( '\\|', '|', $c ) ); }, preg_split( '/(?<!\\\\)\|/', $line ) );
			while ( $cells && '' === end( $cells ) ) {
				array_pop( $cells );
			}
			if ( count( $cells ) > $n ) {
				return null;
			}
			if ( $cells ) {
				$out[] = array_pad( $cells, $n, '' );
			}
		}
		return $out;
	}

	private static function words_of( string $text ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', $text ) ), 'strlen' ) );
	}

	/** The boxes for a material that comes in grades or colours: [ grades, colours, details ] of a kept card as rows of text. */
	private static function grade_rows( array $c ): array {
		$out = array( array(), array(), array() );
		foreach ( array( 'grades', 'colours' ) as $n => $list ) {
			foreach ( $c[ $list ] ?? array() as $one ) {
				foreach ( $one['specifications'] ?: array( array( 'label' => '', 'value' => '', 'url' => '' ) ) as $r ) {
					$out[ $n ][] = array( $one['id'], $one['title'], implode( ', ', $one['match'] ), $r['label'], $r['value'], $r['url'] );
				}
				foreach ( $one['details'] ?? array() as $r ) {
					$out[2][] = array( $one['id'], $r['label'], $r['value'], $r['url'] );
				}
			}
		}
		return $out;
	}

	/**
	 * Those boxes as the keys of a card (ZRCPT_Grades::read() judges them). Lines of the same name belong together; its
	 * title and its words are taken from the first line that has them. Null, with the reason, when a line cannot be read.
	 */
	private static function grades_from( array $b, &$why ): ?array {
		$out = array();
		foreach ( array( 'grades', 'colours' ) as $list ) {
			$of = array();
			foreach ( self::from_lines( $b[ $list ], 6 ) ?? array( null ) as $r ) {
				if ( null === $r || '' === $r[0] || ( '' === $r[3] ) !== ( '' === $r[4] ) || ( '' !== $r[5] && ! preg_match( '#^https?://[^\s"<>]+$#i', $r[5] ) ) ) {
					$why = __( 'A line of the grades or the colors is: name | what the receipt calls it | its words | label | value | web address. It needs the name, and a label with its value.', 'zorderz' );
					return null;
				}
				$k        = ZRCPT_Receipt_Builder::lower( $r[0] );
				$of[ $k ] = $of[ $k ] ?? array( 'id' => $r[0], 'title' => '', 'match' => array(), 'specifications' => array() );
				$of[ $k ]['title'] = '' !== $of[ $k ]['title'] ? $of[ $k ]['title'] : $r[1];
				$of[ $k ]['match'] = $of[ $k ]['match'] ?: self::words_of( $r[2] );
				if ( '' !== $r[3] ) {
					$of[ $k ]['specifications'][] = array( 'label' => $r[3], 'value' => $r[4], 'url' => $r[5] );
				}
			}
			$out[ $list ] = $of;
		}
		foreach ( self::from_lines( $b['details'], 4 ) ?? array( null ) as $r ) {
			$k = null === $r ? '' : ZRCPT_Receipt_Builder::lower( $r[0] );
			if ( ! isset( $out['grades'][ $k ] ) || '' === $r[1] || '' === $r[2] ) {
				$why = __( 'A line of what is said only with more than one grade is: the name of a grade above | label | value | web address.', 'zorderz' );
				return null;
			}
			$out['grades'][ $k ]['details'][] = array( 'label' => $r[1], 'value' => $r[2], 'url' => $r[3] );
		}
		return array( 'grades' => array_values( $out['grades'] ), 'colours' => array_values( $out['colours'] ), 'usual_grade' => $b['usual_grade'], 'usual_colour' => $b['usual_colour'] );
	}

	/** A kept card as the boxes of the page. */
	public static function card_boxes( array $c ): array {
		$pairs = array();
		foreach ( $c['pairs'] as $p ) {
			foreach ( $p['rows'] as $r ) {
				$pairs[] = array( implode( ', ', $p['match'] ), implode( ', ', $p['assume'] ), $r['label'], $r['value'], $r['url'] );
			}
		}
		list( $grades, $colours, $details ) = self::grade_rows( $c );
		return array(
			'grades' => self::to_lines( $grades ), 'usual_grade' => $c['usual_grade'] ?? '', 'details' => self::to_lines( $details ), 'colours' => self::to_lines( $colours ), 'usual_colour' => $c['usual_colour'] ?? '',
			'title' => $c['title'], 'always' => $c['always'] ? '1' : '', 'item' => $c['item'], 'match' => implode( ', ', $c['match'] ), 'subtitle' => $c['subtitle'], 'url' => $c['url'], 'badge' => $c['badge'], 'about' => $c['about'], 'note' => $c['note'],
			'documents' => self::to_lines( $c['documents'] ), 'specifications' => self::to_lines( $c['specifications'] ), 'pairs' => self::to_lines( $pairs ),
		);
	}

	/** The boxes of one card as a card, by the receipt's own check; null, with the reason. */
	public static function card_from( array $b, &$why = '' ): ?array {
		$docs  = self::from_lines( $b['documents'], 2 );
		$specs = self::from_lines( $b['specifications'], 3 );
		$with  = self::from_lines( $b['pairs'], 5 );
		if ( null === $docs || null === $specs || null === $with ) {
			$why = __( 'A line of a list has more columns than it can have.', 'zorderz' );
			return null;
		}
		$row   = static function ( array $r ): array { return array( 'label' => $r[0], 'value' => $r[1], 'url' => $r[2] ); };
		$short = array_filter( $specs, static function ( $r ) { return '' === $r[0] || '' === $r[1]; } ) || array_filter( $with, static function ( $r ) { return '' === $r[2] || '' === $r[3] || '' === $r[0] . $r[1]; } ) || array_filter( $docs, static function ( $r ) { return '' === $r[0]; } );
		if ( $short ) {
			$why = __( 'A line of a list needs all of its first columns: a name, or a label and a value.', 'zorderz' );
			return null;
		}
		foreach ( array_merge( array_column( $specs, 2 ), array_column( $with, 4 ) ) as $u ) {
			if ( '' !== $u && ! preg_match( '#^https?://[^\s"<>]+$#i', $u ) ) {
				$why = __( 'The last column of a line is a web address (https).', 'zorderz' );
				return null;
			}
		}
		$pairs = array(); // lines with the same words belong together
		foreach ( $with as $r ) {
			$k = $r[0] . '|' . $r[1];
			$pairs[ $k ] = $pairs[ $k ] ?? array( 'match' => self::words_of( $r[0] ), 'assume' => self::words_of( $r[1] ), 'rows' => array() );
			$pairs[ $k ]['rows'][] = $row( array_slice( $r, 2 ) );
		}
		if ( count( $pairs ) > 8 || max( array_merge( array( 0, count( $docs ), count( $specs ) ), array_map( static function ( $p ) { return count( $p['rows'] ); }, $pairs ) ) ) > ZRCPT_Receipt_Builder::MAX_ROWS ) {
			/* translators: 1: how many lines, 2: how many groups of words */
			$why = sprintf( __( 'A list of a card has at most %1$d lines, and what goes with it at most %2$d groups of words.', 'zorderz' ), ZRCPT_Receipt_Builder::MAX_ROWS, 8 );
			return null;
		}
		$grades = self::grades_from( $b, $why );
		if ( null === $grades ) {
			return null;
		}
		return ZRCPT_Receipt_Builder::card( $grades + array(
			'title' => $b['title'], 'always' => '1' === $b['always'], 'item' => $b['item'], 'match' => self::words_of( $b['match'] ), 'subtitle' => $b['subtitle'], 'url' => $b['url'], 'badge' => $b['badge'], 'about' => $b['about'], 'note' => $b['note'],
			'documents' => array_map( static function ( $r ) { return array( 'name' => $r[0], 'note' => $r[1] ); }, $docs ), 'specifications' => array_map( $row, $specs ), 'pairs' => array_values( $pairs ),
		), $why );
	}

	/* ================================================================== saving */

	const CARD_BOXES = array( 'title', 'always', 'item', 'match', 'subtitle', 'url', 'badge', 'about', 'note', 'documents', 'specifications', 'pairs', 'grades', 'usual_grade', 'details', 'colours', 'usual_colour' );

	/** What was typed, as text: { wording: key => text, where: [ { match, say } ], cards: [ boxes ] }. */
	public static function typed( array $post ): array {
		$text = static function ( $v ): string { return is_scalar( $v ) ? trim( str_replace( "\r", '', wp_check_invalid_utf8( (string) $v ) ) ) : ''; };
		$out  = array( 'wording' => array(), 'where' => array(), 'cards' => array() );
		foreach ( array_keys( ZRCPT_Receipt_Builder::WORDING ) as $key ) {
			$out['wording'][ $key ] = $text( $post['wording'][ $key ] ?? '' );
		}
		foreach ( is_array( $post['where'] ?? null ) ? $post['where'] : array() as $r ) {
			$out['where'][] = array( 'match' => $text( $r['match'] ?? '' ), 'say' => $text( $r['say'] ?? '' ) );
		}
		foreach ( is_array( $post['cards'] ?? null ) ? $post['cards'] : array() as $c ) {
			$card = array();
			foreach ( self::CARD_BOXES as $b ) {
				$card[ $b ] = $text( $c[ $b ] ?? '' );
			}
			$card['gone'] = empty( $c['gone'] ) ? '' : '1';
			$out['cards'][] = $card;
		}
		return $out;
	}

	/** Check what was typed: { wording, where, cards } ready to be kept, and errors: where => why. */
	public static function read( array $typed ): array {
		$out = array( 'wording' => array(), 'where' => array(), 'cards' => array(), 'errors' => array() );
		foreach ( $typed['wording'] as $key => $v ) {
			$neutral = self::neutral( $key );
			$is_label = isset( ZRCPT_Finalize::LABELS[ $key ] ) || in_array( $key, array( 'link_label', 'document_heading' ), true );
			if ( $v === $neutral || ( '' === $v && $is_label ) ) {
				continue; // the neutral words, which stay the platform's to improve; a label is never empty
			}
			$s = ZRCPT_Receipt_Builder::sentence( $key, $v, $why );
			if ( null === $s ) {
				$out['errors'][ "wording.$key" ] = $why;
			} else {
				$out['wording'][ $key ] = $s;
			}
		}
		foreach ( $typed['where'] as $i => $r ) {
			if ( '' === $r['match'] . $r['say'] ) {
				continue;
			}
			$row = ZRCPT_Receipt_Builder::where_row( array( 'match' => self::words_of( $r['match'] ), 'say' => $r['say'] ), $why );
			if ( null === $row ) {
				$out['errors'][ "where.$i" ] = $why;
			} else {
				$out['where'][] = $row;
			}
		}
		foreach ( $typed['cards'] as $i => $b ) {
			if ( '' !== $b['gone'] || '' === implode( '', array_diff_key( $b, array( 'gone' => 1 ) ) ) ) {
				continue;
			}
			$card = self::card_from( $b, $why );
			if ( null === $card ) {
				$out['errors'][ "cards.$i" ] = $why;
			} else {
				$out['cards'][] = $card;
			}
		}
		foreach ( array( 'where' => ZRCPT_Receipt_Builder::MAX_WHERE, 'cards' => ZRCPT_Receipt_Builder::MAX_CARDS ) as $list => $most ) {
			if ( count( $out[ $list ] ) > $most ) {
				$out['errors'][ $list ] = sprintf( /* translators: %d: a number */ __( 'At most %d.', 'zorderz' ), $most );
			}
		}
		return $out;
	}

	/** Keep what was read. A list that is empty and never was one stays unset, so an Identity Pack sees nothing to change. */
	private static function keep( array $read ): void {
		if ( $read['wording'] || null !== get_option( ZRCPT_Receipt_Builder::WORDING_OPTION, null ) ) {
			update_option( ZRCPT_Receipt_Builder::WORDING_OPTION, $read['wording'] );
		}
		if ( $read['where'] || null !== get_option( ZRCPT_Receipt_Builder::WHERE_OPTION, null ) ) {
			update_option( ZRCPT_Receipt_Builder::WHERE_OPTION, $read['where'] );
		}
		if ( $read['cards'] || null !== get_option( ZRCPT_Receipt_Builder::CARDS_OPTION, null ) ) {
			update_option( ZRCPT_Receipt_Builder::CARDS_OPTION, $read['cards'] );
		}
	}

	private static function draft_name( int $uid ): string {
		return 'zrcpt_words_typed_' . $uid;
	}

	public static function handle(): void {
		$uid = (int) get_current_user_id();
		if ( ! current_user_can( 'manage_options' ) || ZRCPT_Privacy_View::on() || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), self::ACTION ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'zorderz' ), '', array( 'response' => 403 ) );
		}
		$typed = self::typed( (array) wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- typed() takes the page's own boxes as text; read() lets the receipt's checks clean and judge each
		$read  = self::read( $typed );
		if ( empty( $_POST['all'] ) ) {
			$read['errors']['page'] = __( 'The page did not arrive whole, so nothing was saved. Your server takes too few fields at once (max_input_vars).', 'zorderz' );
		} elseif ( ! hash_equals( self::seen(), sanitize_text_field( wp_unslash( $_POST['seen'] ?? '' ) ) ) ) {
			$read['errors']['page'] = __( 'Somebody changed these words after you opened this page, so nothing was saved. What you typed is below. Save again to put it in place of theirs.', 'zorderz' );
		}
		if ( $read['errors'] ) {
			set_transient( self::draft_name( $uid ), array( 'typed' => $typed, 'errors' => $read['errors'] ), HOUR_IN_SECONDS );
			wp_safe_redirect( self::url( array( 'kept' => 'typed' ) ) );
			exit;
		}
		delete_transient( self::draft_name( $uid ) );
		self::keep( $read );
		wp_safe_redirect( self::url( array( 'kept' => 'yes' ) ) );
		exit;
	}

	/* ================================================================== the page */

	/** What the boxes show: what was typed and could not be saved, else what is kept. */
	private static function boxes(): array {
		$kept  = ZRCPT_Receipt_Builder::configured_wording();
		$boxes = array( 'wording' => array(), 'where' => array(), 'cards' => array(), 'errors' => array() );
		$draft = 'typed' === sanitize_key( wp_unslash( $_GET['kept'] ?? '' ) ) ? get_transient( self::draft_name( (int) get_current_user_id() ) ) : false; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only says which of this person's own texts to show
		if ( is_array( $draft ) ) {
			return $draft['typed'] + array( 'errors' => $draft['errors'] );
		}
		foreach ( array_keys( ZRCPT_Receipt_Builder::WORDING ) as $key ) {
			$boxes['wording'][ $key ] = isset( $kept[ $key ] ) && ( '' !== $kept[ $key ] || ! isset( ZRCPT_Finalize::LABELS[ $key ] ) ) ? $kept[ $key ] : self::neutral( $key );
		}
		foreach ( ZRCPT_Receipt_Builder::configured_where() as $r ) {
			$boxes['where'][] = array( 'match' => implode( ', ', $r['match'] ), 'say' => $r['say'] );
		}
		$cards = get_option( ZRCPT_Receipt_Builder::CARDS_OPTION, array() ); // those kept here; a filter may print others
		foreach ( is_array( $cards ) ? $cards : array() as $c ) {
			$c = ZRCPT_Receipt_Builder::card( $c );
			if ( $c ) {
				$boxes['cards'][] = self::card_boxes( $c ) + array( 'gone' => '' );
			}
		}
		return $boxes;
	}

	private static function error( array $errors, string $at ): string {
		return isset( $errors[ $at ] ) ? '<p class="zrcpt-words-error" role="alert"><strong>' . esc_html( $errors[ $at ] ) . '</strong></p>' : '';
	}

	private static function box( string $name, string $label, string $value, int $lines = 1, string $hint = '', string $empty = '' ): string {
		$id = 'zrcpt-' . trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $name ) ), '-' );
		$as = ' id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . ( '' !== $empty ? ' placeholder="' . esc_attr( $empty ) . '"' : '' ) . ( '' !== $hint ? ' aria-describedby="' . esc_attr( $id ) . '-hint"' : '' );
		return '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>'
			. ( $lines > 1 ? '<textarea class="large-text" rows="' . $lines . '"' . $as . '>' . esc_textarea( $value ) . '</textarea>' : '<input type="text" class="large-text" value="' . esc_attr( $value ) . '"' . $as . '>' )
			. ( '' !== $hint ? '<span class="description" id="' . esc_attr( $id ) . '-hint">' . esc_html( $hint ) . '</span>' : '' ) . '</p>';
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) || ZRCPT_Privacy_View::on() ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'zorderz' ) );
		}
		$b = self::boxes();
		$e = $b['errors'];
		echo '<div class="wrap" id="zrcpt-words"><h1>' . esc_html__( 'What receipts say', 'zorderz' ) . '</h1>'
			. '<style>#zrcpt-words form{max-width:820px}#zrcpt-words label{display:block;font-weight:600;margin-bottom:4px}#zrcpt-words label.zrcpt-words-tick{font-weight:400}#zrcpt-words details{background:#fff;border:1px solid #c3c4c7;padding:10px 14px;margin:10px 0}#zrcpt-words summary{cursor:pointer;font-weight:600;min-height:28px}#zrcpt-words .zrcpt-words-error{color:#b32d2e}#zrcpt-words .zrcpt-words-pair{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:0 14px}</style>';
		if ( $e ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Nothing was saved yet. What you typed is below, with the reason beside it.', 'zorderz' ) . '</p>' . self::error( $e, 'page' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in error()
		} elseif ( 'yes' === sanitize_key( wp_unslash( $_GET['kept'] ?? '' ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only says which line to show
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Saved. Receipts made from now on say it so; those that are made already stay as they are.', 'zorderz' ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="seen" value="' . esc_attr( self::seen() ) . '"><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '">';

		echo '<h2>' . esc_html__( 'Sentences and headings', 'zorderz' ) . '</h2><p>' . esc_html__( 'Each box shows what is printed now. Names in {braces} are filled in for each receipt. Empty a sentence and nothing is printed in its place; empty a heading or a label and the neutral one comes back.', 'zorderz' ) . '</p>';
		foreach ( self::groups() as $title => $keys ) {
			$open = array_filter( array_keys( $keys ), static function ( $k ) use ( $e ) { return isset( $e[ "wording.$k" ] ); } );
			echo '<details' . ( $open ? ' open' : '' ) . '><summary>' . esc_html( $title ) . '</summary>';
			foreach ( $keys as $key => $label ) {
				$names = ZRCPT_Receipt_Builder::WORDING[ $key ];
				/* translators: %s: names in braces, for example "{date}, {business}" */
				echo self::error( $e, "wording.$key" ) . self::box( "wording[$key]", $label, (string) ( $b['wording'][ $key ] ?? '' ), 1, $names ? sprintf( __( 'It may use %s.', 'zorderz' ), '{' . implode( '}, {', $names ) . '}' ) : '', 'document_heading' === $key ? ZRCPT_Receipt::heading() : '' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in error() and box()
			}
			echo '</details>';
		}

		echo '<h2>' . esc_html__( 'Where the work was', 'zorderz' ) . '</h2><p>' . esc_html__( 'Words of an invoice\'s line on the left, apart by commas; on the right, how the receipt says that place. Empty a row to remove it.', 'zorderz' ) . '</p>' . self::error( $e, 'where' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in error()
		foreach ( array_merge( $b['where'], array_fill( 0, self::BLANKS, array( 'match' => '', 'say' => '' ) ) ) as $i => $r ) {
			echo self::error( $e, "where.$i" ) . '<div class="zrcpt-words-pair">' . self::box( "where[$i][match]", __( 'Words of the line', 'zorderz' ), $r['match'] ) . self::box( "where[$i][say]", __( 'The receipt says', 'zorderz' ), $r['say'] ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in error() and box()
		}

		echo '<h2>' . esc_html__( 'Material cards', 'zorderz' ) . '</h2><p>' . esc_html__( 'What a receipt prints about a material: its papers, its specifications, and a few words about it.', 'zorderz' ) . '</p>' . self::error( $e, 'cards' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in error()
		$blank = array_fill_keys( self::CARD_BOXES, '' ) + array( 'gone' => '' );
		foreach ( array_merge( $b['cards'], array( $blank ) ) as $i => $c ) {
			self::card( $i, $c + $blank, $e, $i < count( $b['cards'] ) );
		}
		echo '<input type="hidden" name="all" value="1">'; // the last field: it is missing when the server cut the form short
		submit_button( __( 'Save', 'zorderz' ) );
		echo '</form></div>';
	}

	private static function card( int $i, array $c, array $e, bool $kept ): void {
		$n = "cards[$i]";
		echo '<details' . ( isset( $e[ "cards.$i" ] ) ? ' open' : '' ) . '><summary>' . esc_html( $kept ? ( '' !== $c['title'] ? $c['title'] : __( 'A card without a title', 'zorderz' ) ) : __( 'Add a card', 'zorderz' ) ) . '</summary>' . self::error( $e, "cards.$i" ) // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in error()
			. self::box( "{$n}[title]", __( 'What the material is called', 'zorderz' ), $c['title'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in box()
		echo '<p><label class="zrcpt-words-tick"><input type="checkbox" name="' . esc_attr( "{$n}[always]" ) . '" value="1"' . checked( '1', $c['always'], false ) . '> ' . esc_html__( 'Print it on every receipt', 'zorderz' ) . '</label></p>';
		$items = class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'all' ) ? ZDZ_Item_Engine::all() : array();
		if ( '' !== $c['item'] && ! isset( $items[ $c['item'] ] ) ) {
			$items[ $c['item'] ] = array( 'display_name' => $c['item'] );
		}
		if ( $items ) {
			echo '<p><label for="zrcpt-card-item-' . (int) $i . '">' . esc_html__( 'Or when the invoice has this item of your catalog', 'zorderz' ) . '</label><select id="zrcpt-card-item-' . (int) $i . '" name="' . esc_attr( "{$n}[item]" ) . '"><option value="">' . esc_html__( 'None', 'zorderz' ) . '</option>';
			foreach ( $items as $id => $item ) {
				echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $c['item'], (string) $id, false ) . '>' . esc_html( (string) ( ( $item['display_name'] ?? '' ) ?: $id ) ) . '</option>';
			}
			echo '</select></p>';
		}
		// phpcs:disable WordPress.Security.EscapeOutput -- escaped in box()
		echo self::box( "{$n}[match]", __( 'Or when a line of the invoice has one of these words', 'zorderz' ), $c['match'], 1, __( 'Apart by commas.', 'zorderz' ) )
			. self::box( "{$n}[subtitle]", __( 'A line under its name', 'zorderz' ), $c['subtitle'] )
			. self::box( "{$n}[url]", __( 'Web address', 'zorderz' ), $c['url'] )
			. self::box( "{$n}[badge]", __( 'A few words in a frame, such as "New this year"', 'zorderz' ), $c['badge'] )
			. self::box( "{$n}[documents]", __( 'Its papers', 'zorderz' ), $c['documents'], 3, __( 'One a line: name | what is said beside it', 'zorderz' ) )
			. self::box( "{$n}[specifications]", __( 'Its specifications', 'zorderz' ), $c['specifications'], 4, __( 'One a line: label | value | web address (or nothing)', 'zorderz' ) )
			. self::box( "{$n}[pairs]", __( 'More specifications, for what goes with it', 'zorderz' ), $c['pairs'], 3, __( 'One a line: words of a line or a note | words of a line only | label | value | web address. It is added when one of the words is there.', 'zorderz' ) )
			. self::box( "{$n}[about]", __( 'About it', 'zorderz' ), $c['about'], 3 )
			. self::box( "{$n}[note]", __( 'A closing line', 'zorderz' ), $c['note'], 2 );
		$open = '' !== $c['grades'] . $c['colours'] . $c['usual_grade'] . $c['usual_colour'] . $c['details'];
		echo '<details' . ( $open ? ' open' : '' ) . '><summary>' . esc_html__( 'It comes in more than one grade or color', 'zorderz' ) . '</summary><p>' . esc_html__( 'Then the form asks for them, or reads them from the job: what the shop cut, the invoice, and the notes. Write here, and not above, what depends on the grade or the color: when nothing says which it was, the receipt leaves it out, and whoever made it is told.', 'zorderz' ) . '</p>'
			. self::box( "{$n}[grades]", __( 'Its grades', 'zorderz' ), $c['grades'], 4, __( 'One a line: name (as in Prep) | what the receipt calls it | words that name it, apart by commas | label | value | web address. Several lines with the same name belong together.', 'zorderz' ) )
			. self::box( "{$n}[usual_grade]", __( 'The usual grade', 'zorderz' ), $c['usual_grade'], 1, __( 'Its name. The receipt states it when nothing names another. Empty: it is never assumed.', 'zorderz' ) )
			. self::box( "{$n}[details]", __( 'Said only when more than one grade was used', 'zorderz' ), $c['details'], 3, __( 'One a line: name of the grade | label | value | web address', 'zorderz' ) )
			. self::box( "{$n}[colours]", __( 'Its colors', 'zorderz' ), $c['colours'], 3, __( 'The same as the grades: name (as in Prep) | what the receipt calls it | words that name it | label | value | web address', 'zorderz' ) )
			. self::box( "{$n}[usual_colour]", __( 'The usual color', 'zorderz' ), $c['usual_colour'], 1, __( 'Its name, or nothing.', 'zorderz' ) )
			. '</details>';
		// phpcs:enable WordPress.Security.EscapeOutput
		if ( $kept ) {
			echo '<p><label class="zrcpt-words-tick"><input type="checkbox" name="' . esc_attr( "{$n}[gone]" ) . '" value="1"' . checked( '1', $c['gone'], false ) . '> ' . esc_html__( 'Remove this card', 'zorderz' ) . '</label></p>';
		}
		echo '</details>';
	}
}
