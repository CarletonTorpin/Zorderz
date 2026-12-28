<?php
/**
 * ZEST_Desk_Writing - the Document desk's part that writes: saving an estimate or an invoice, starting one from an
 * estimate the app already has, the reference, and the price list the editor searches.
 *
 * One press of Save makes one document. The page draws the document's number once and sends it with every press, so a press
 * repeated after an answer that never came finds the document it already made, never makes a second.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Writing {

	/* ------------------------------------------------------------------ the reference */

	/**
	 * What the reference is made with: the shape the document conventions write ('' for none), [ word, code ] pairs in reading
	 * order, and `coded`: is there a reference only where a line names a product with a code?
	 */
	private static function reference_rules(): array {
		$write = null;
		$sep   = '-';
		$words = array();
		if ( class_exists( 'ZDZ_Doc_Conventions' ) ) {
			$write = ZDZ_Doc_Conventions::get( 'reference_code.write_template' );
			$sep   = (string) ZDZ_Doc_Conventions::get( 'reference_code.separator', $sep );
			foreach ( (array) ZDZ_Doc_Conventions::get( 'reference_code.categories', array() ) as $word => $code ) {
				$words[] = array( self::lower( trim( (string) $word ) ), trim( is_scalar( $code ) ? (string) $code : '' ) );
			}
		}
		foreach ( self::catalogue() as $it ) {   // a product may name its own code (attribute reference_code)
			$code = trim( self::str_of( $it['attributes']['reference_code'] ?? '' ) );
			if ( '' === $code ) {
				continue;
			}
			foreach ( array_merge( array( $it['display_name'] ), self::alias_words( $it ) ) as $w ) {
				$words[] = array( self::lower( trim( (string) $w ) ), $code );
			}
		}
		$words = array_values( array_filter( $words, static function ( $w ) {
			return self::mb_len( $w[0] ) >= 2 && '' !== $w[1] && strlen( $w[1] ) <= 40;
		} ) );
		$coded = null === $write;   // no template of its own: the postal code and the product's code, and nothing without a code
		return array( 'write' => $coded ? ( $words ? '{postal}' . $sep . '{category}' : '' ) : (string) $write, 'sep' => $sep, 'words' => array_slice( $words, 0, 400 ), 'coded' => $coded );
	}

	/** The postal code as a reference starts with it: five digits (a longer US code is cut to them), or a code all of digits. */
	private static function reference_postal( string $zip ): string {
		if ( preg_match( '/^\s*(\d{5})(?:\D|\z)/', $zip, $m ) ) {
			return $m[1];
		}
		return preg_match( '/^\s*(\d{3,10})\s*\z/', $zip, $m ) ? $m[1] : '';
	}

	/**
	 * The reference Estimates would write for this work: the customer's postal code and the code of the first product a line
	 * names (reference_rules()), skipping the lines that say where and when. '' without a postal code of digits. The editor's
	 * script follows the same rule on the same words. '' too where the business has neither a template nor a code for what is
	 * sold. Filter: zest_desk_reference ( $reference, $customer, $lines ).
	 */
	public static function suggest_reference( array $customer, array $lines ): string {
		$postal = self::reference_postal( (string) ( $customer['zip'] ?? '' ) );
		$ref    = '';
		if ( '' !== $postal ) {
			$rules = self::reference_rules();
			$code  = '';
			foreach ( $lines as $ln ) {
				$d = is_array( $ln ) ? self::lower( (string) ( $ln['name'] ?? '' ) . ' ' . (string) ( $ln['description'] ?? '' ) ) : '';
				if ( '' === trim( $d ) || preg_match( '/\b(location|appt)/', $d ) ) {
					continue;
				}
				foreach ( $rules['words'] as $w ) {
					if ( false !== strpos( $d, $w[0] ) ) {
						$code = $w[1];
						break 2;
					}
				}
			}
			$ref = class_exists( 'ZDZ_Doc_Conventions' )
				? ZDZ_Doc_Conventions::format_reference( array( 'postal' => $postal, 'category' => $code ) )
				: ( '' !== $code ? $postal . '-' . $code : '' );
		}
		$ref = apply_filters( 'zest_desk_reference', $ref, $customer, $lines );
		$ref = self::reference_clean( is_scalar( $ref ) ? (string) $ref : '' );
		return self::temp_like( $ref ) ? '' : $ref;
	}

	/** A reference as it is kept: no character that does not show, and at most 100 bytes (a billing system's own limit). */
	private static function reference_clean( string $s ): string {
		$s = self::line( (string) preg_replace( '/[\p{Cc}\p{Cf}\x{2028}\x{2029}]+/u', '', $s ), 200 );
		return trim( function_exists( 'mb_strcut' ) ? (string) mb_strcut( $s, 0, 100, 'UTF-8' ) : substr( $s, 0, 100 ) );
	}

	/**
	 * Does this hold one of the desk's own numbers anywhere, in any case? It is what the billing system is searched for
	 * before a document is sent there again, so one in a reference would make two documents look like the same.
	 */
	private static function temp_like( string $s ): bool {
		return 1 === preg_match( '/DESK-(?:E|I)-\d{4}-[' . ZEST_Docs_Gate::ALPHABET . ']{4}/i', $s );
	}

	/* ------------------------------------------------------------------ the price list the editor searches */

	/** A scalar as trimmed text ('' for anything else). */
	private static function str_of( $v ): string {
		return is_scalar( $v ) && ! is_bool( $v ) ? trim( (string) $v ) : '';
	}

	/** The Item Engine's active items: id => item. */
	private static function catalogue(): array {
		return class_exists( 'ZDZ_Item_Engine' ) ? (array) ZDZ_Item_Engine::all() : array();
	}

	/** An item's other names, as text. */
	private static function alias_words( array $item ): array {
		return array_values( array_filter( array_map( static function ( $a ) {
			return self::str_of( is_array( $a ) ? ( $a['value'] ?? '' ) : $a );
		}, (array) ( $item['aliases'] ?? array() ) ), 'strlen' ) );
	}

	/** An amount as the screens print it. */
	private static function shown_money( float $v ): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::money( $v ) : '$' . number_format( $v, 2 );
	}

	/** A name that is a Privacy View code (it can only have come from there): never offered. */
	private static function coded( string $s ): bool {
		return 1 === preg_match( '/\x{27E6}|\x{27E7}/u', $s ) || ( class_exists( 'ZEST_Privacy_View' ) && method_exists( 'ZEST_Privacy_View', 'coded' ) && ZEST_Privacy_View::coded( $s ) );
	}

	/** A pricing scheme as the list shows it: [ minor units or null, hint ]. A rate by the hour or the area is a hint, never a price. */
	private static function scheme_price( ?array $scheme, array $item ): array {
		$p    = is_array( $scheme['params'] ?? null ) ? $scheme['params'] : array();
		$rate = (float) ( $p['rate'] ?? ( $p['amount'] ?? 0 ) );
		$unit = self::str_of( $item['unit_noun_singular'] ?? '' );
		$cost = $rate > 0 ? (int) round( $rate * 100 ) : null;
		$hint = array();
		switch ( (string) ( $scheme['method'] ?? '' ) ) {
			case 'flat':
				$rate = (float) ( $p['amount'] ?? ( $p['rate'] ?? 0 ) );
				return array( $rate > 0 ? (int) round( $rate * 100 ) : null, '' );
			case 'per_unit':
				/* translators: %s: what is counted, e.g. unit */
				$hint[] = '' !== $unit ? sprintf( __( 'per %s', 'zorderz' ), $unit ) : '';
				break;
			case 'per_visit':
				$hint[] = __( 'per visit', 'zorderz' );
				break;
			case 'per_hour':
				$cost = null;
				/* translators: %s: an amount of money */
				$hint[] = $rate > 0 ? sprintf( __( '%s an hour', 'zorderz' ), self::shown_money( $rate ) ) : '';
				break;
			case 'per_area':
				$cost  = null;
				$basis = str_replace( '_', ' ', self::str_of( $p['area_basis'] ?? '' ) );
				/* translators: 1: an amount of money, 2: a unit of area */
				$hint[] = $rate > 0 ? sprintf( __( '%1$s per %2$s', 'zorderz' ), self::shown_money( $rate ), '' !== $basis ? $basis : __( 'unit of area', 'zorderz' ) ) : '';
				/* translators: %s: an amount of money */
				$hint[] = (float) ( $p['min_charge'] ?? 0 ) > 0 ? sprintf( __( '%s at least', 'zorderz' ), self::shown_money( (float) $p['min_charge'] ) ) : '';
				break;
			default:
				return array( null, '' );
		}
		return array( $cost, implode( " \u{00B7} ", array_filter( $hint, 'strlen' ) ) );
	}

	/** The catalogue's rows ("guide"): what is sold by itself, with a plain price where its scheme has one. */
	private static function guide_rows(): array {
		$schemes = method_exists( 'ZDZ_Item_Engine', 'pricing_schemes' ) ? (array) ZDZ_Item_Engine::pricing_schemes() : array();
		$groups  = array();
		foreach ( (array) ZDZ_Item_Engine::subtypes() as $s ) {
			$groups[ (string) $s['slug'] ] = (string) $s['label'];
		}
		$out = array();
		foreach ( self::catalogue() as $it ) {
			$scheme = $schemes[ (string) $it['pricing_scheme_id'] ] ?? null;
			if ( 'component' === $it['sellable'] || ( 'grid' === ( $scheme['method'] ?? '' ) && '' !== self::str_of( $it['attributes']['price_book_family'] ?? '' ) ) ) {
				continue;   // a part of something else; or a family of the price book, whose own rows follow
			}
			$name = self::str_of( $it['attributes']['line_item'] ?? '' );
			$name = '' !== $name ? $name : self::str_of( $it['display_name'] );
			if ( '' === $name || strlen( $name ) > 200 || self::coded( $name ) ) {
				continue;
			}
			list( $cents, $hint ) = self::scheme_price( $scheme, $it );
			$out[]                = array(
				'src'         => 'guide',
				'group'       => self::mb_cut( (string) ( $groups[ (string) $it['subtype'] ] ?? '' ), 200 ),
				'item'        => self::mb_cut( $name, 200 ),
				'desc'        => self::mb_cut( self::str_of( $it['attributes']['line_description'] ?? '' ), 400 ),
				'words'       => self::mb_cut( implode( ' ', array_merge( array( self::str_of( $it['display_name'] ) ), self::alias_words( $it ) ) ), 400 ),
				'price_cents' => $cents,
				'hint'        => self::mb_cut( $hint, 400 ),
			);
		}
		return $out;
	}

	/** The published price book's rows ("book"): prices only, and never words that hold the item's own cost. */
	private static function book_rows( array $book ): array {
		$out = array();
		foreach ( (array) $book['items'] as $sku => $it ) {
			if ( ! is_array( $it ) || ! is_numeric( $it['price'] ?? null ) ) {
				continue;   // quoted by hand: no price to offer
			}
			$label = self::str_of( $it['label'] ?? '' );
			$name  = self::str_of( $it['line_item'] ?? '' );
			$name  = '' !== $name ? $name : $label;
			if ( '' === $name || self::coded( $name ) ) {
				continue;
			}
			$cost = method_exists( 'ZDZ_Price_Book', 'cost' ) ? ZDZ_Price_Book::cost( $sku ) : null;
			if ( is_numeric( $cost ) && (float) $cost > 0 ) {
				foreach ( array( number_format( (float) $cost, 2, '.', '' ), number_format( (float) $cost, 2 ) ) as $figure ) {
					if ( false !== strpos( $label . ' ' . $name, $figure ) ) {
						continue 2;
					}
				}
			}
			$pair  = $it['double_price'] ?? null;
			$out[] = array(
				'src'         => 'book',
				'group'       => self::mb_cut( self::str_of( $book['families'][ (string) ( $it['family'] ?? '' ) ]['label'] ?? '' ), 200 ),
				'item'        => self::mb_cut( $name, 200 ),
				'desc'        => self::mb_cut( $label, 400 ),
				'words'       => '',
				'sku'         => self::mb_cut( self::str_of( $it['sku'] ?? $sku ), 200 ),
				'price_cents' => (int) round( (float) $it['price'] * 100 ),
				/* translators: %s: an amount of money */
				'hint'        => is_numeric( $pair ) && (float) $pair > 0 ? sprintf( __( 'Pair %s', 'zorderz' ), self::shown_money( (float) $pair ) ) : '',
			);
		}
		return $out;
	}

	/**
	 * The catalogue and the published price book as the editor searches them: { guide, book, items }. Prices only: never a
	 * cost, where a price came from, a warning or a size. `guide` is null when there is no catalogue to read.
	 */
	private static function price_list(): array {
		$items = array();
		$guide = null;
		$book  = null;
		if ( class_exists( 'ZDZ_Item_Engine' ) ) {
			$items = self::guide_rows();
			$guide = array( 'version' => (string) ZDZ_Item_Engine::version(), 'updated' => '' );
		}
		if ( class_exists( 'ZDZ_Price_Book' ) && method_exists( 'ZDZ_Price_Book', 'published' ) ) {
			$pub = ZDZ_Price_Book::published();
			if ( is_array( $pub ) ) {
				$book  = array( 'version' => self::mb_cut( (string) ( $pub['version'] ?? '' ), 200 ) );
				$items = array_merge( $items, self::book_rows( $pub ) );
			}
		}
		return array( 'guide' => $guide, 'book' => $book, 'items' => array_slice( $items, 0, self::PRICES_MAX ) );
	}

	/** zest_desk_prices: the price list, once per page. Anything that goes wrong is an empty list, and the editor works without. */
	public static function ajax_prices(): void {
		$uid = self::gate();
		$out = array( 'guide' => null, 'book' => null, 'items' => array() );
		if ( ! class_exists( 'ZEST_Access' ) || ! empty( ZEST_Access::field_permissions( $uid )['view_pricing'] ) ) {
			try {
				$out = self::price_list();
				if ( method_exists( 'ZEST_Desk_Paper', 'fill_ins' ) ) {
					self::fill_ins_seen( ZEST_Desk_Paper::fill_ins( self::list_texts( $out ) ) );   // what was served is remembered (see fill_in_tokens())
				}
			} catch ( \Throwable $e ) {
				self::log( 'the price list could not be read (' . get_class( $e ) . ').' );
			}
		}
		self::answer( $out );
	}

	/* ------------------------------------------------------------------ the lines */

	/**
	 * How this business writes a number, after a refusal: " Type it like 1.234,50." (an amount, or a quantity). '' for one
	 * that writes "1,234.56".
	 */
	private static function type_it_like( bool $amount ): string {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'type_it_like' ) ? ZDZ_Business_Profile::type_it_like( $amount ) : '';
	}

	/**
	 * The lines from the form, cleaned: [ lines, total in minor units, the posted index of each ]. At most limit( 'lines' ) of the
	 * person's own, and the app's own closing line besides. Prices and quantities come as they were typed, in the business's
	 * own number format, and leave as they are stored. Ends the request when one of them cannot be read.
	 */
	private static function lines_from( string $raw ): array {
		$ls = json_decode( $raw, true );
		if ( ! is_array( $ls ) || ! $ls ) {
			self::fail( __( 'Add at least one line.', 'zorderz' ) );
		}
		/* translators: %d: a number of lines */
		$max  = self::limit( 'lines' );
		$many = sprintf( __( 'A document can have at most %d lines.', 'zorderz' ), $max );
		if ( count( $ls ) > $max + 1 ) {
			self::fail( $many );
		}
		$out = array();
		$at  = array();
		foreach ( array_values( $ls ) as $i => $ln ) {
			$ln   = is_array( $ln ) ? $ln : array();
			$name = self::line( $ln['name'] ?? '', 200 );
			$desc = self::text( $ln['description'] ?? '', 2000 );
			if ( '' === $name && '' === $desc ) {
				$rate = is_scalar( $ln['rate'] ?? null ) ? trim( (string) $ln['rate'] ) : '';
				if ( '' !== $rate && 0 !== ZEST_Docs_Gate::typed_cents( $rate ) ) {   // left out, the total would be lower than the page showed, without a word
					/* translators: %d: a line's number */
					self::fail( sprintf( __( 'Line %d has a price and no words. Write what it is, then try again.', 'zorderz' ), $i + 1 ), 200, 'line_words' );
				}
				continue;   // an empty row the person left
			}
			$qty  = trim( is_scalar( $ln['qty'] ?? null ) ? (string) $ln['qty'] : '1' );
			$qty  = '' === $qty ? '1' : ZEST_Docs_Gate::typed_qty( $qty );
			$rate = ZEST_Docs_Gate::typed_cents( is_scalar( $ln['rate'] ?? null ) ? $ln['rate'] : '0' );
			if ( null === $rate || $rate < 0 || $rate > self::money_max( 'line' ) ) {
				/* translators: %d: a line's number */
				self::fail( sprintf( __( 'Line %d: the price does not look right.', 'zorderz' ), $i + 1 ) . ( null === $rate ? self::type_it_like( true ) : '' ) );
			}
			if ( null === $qty || null === ZEST_Docs_Gate::line_cents( $qty, $rate ) ) {
				/* translators: %d: a line's number */
				self::fail( sprintf( __( 'Line %d: the quantity does not look right.', 'zorderz' ), $i + 1 ) . self::type_it_like( false ) );
			}
			$out[] = array( 'name' => '' !== $name ? $name : self::line( $desc, 60 ), 'description' => $desc, 'qty' => $qty, 'rate_cents' => $rate );
			$at[]  = $i;
		}
		if ( ! $out ) {
			self::fail( __( 'Add at least one line.', 'zorderz' ) );
		}
		$own = array_filter( $out, static function ( $l ) {
			return 0 === $l['rate_cents'] && class_exists( 'ZEST_Desk_Paper' ) && ZEST_Desk_Paper::is_tax_line( $l );
		} );
		if ( count( $out ) - count( $own ) > $max ) {
			self::fail( $many );
		}
		$total = self::total_of( $out );
		if ( $total > self::money_max( 'total' ) ) {
			/* translators: %s: an amount of money */
			self::fail( sprintf( __( 'The total is over %s. Check the lines.', 'zorderz' ), self::shown_money( self::money_max( 'total' ) / 100 ) ) );
		}
		return array( $out, $total, $at );
	}

	/** What a document with these lines comes to, in minor units: the lines, and the tax that comes on top of them. */
	private static function doc_total( array $lines ): int {
		return self::total_of( $lines ) + ( class_exists( 'ZEST_Tax' ) ? ZEST_Tax::added( $lines ) : 0 );
	}

	/** The lines with the tax each carries (ZEST_Tax). Ends the request when the prices have the tax inside and a billing system adds it. */
	private static function taxed( array $lines ): array {
		if ( ! class_exists( 'ZEST_Tax' ) ) {
			return $lines;
		}
		if ( '' !== ZEST_Tax::blocked() ) {
			self::fail( ZEST_Tax::blocked(), 200, 'tax_inside' );
		}
		$lines = ZEST_Tax::stamp( $lines );
		if ( ZEST_Tax::on() && self::doc_total( $lines ) > self::money_max( 'total' ) ) {
			/* translators: %s: an amount of money */
			self::fail( sprintf( __( 'The total is over %s. Check the lines.', 'zorderz' ), self::shown_money( self::money_max( 'total' ) / 100 ) ) );
		}
		return $lines;
	}

	/** zest_desk_tax: what the lines in the editor come to with their tax: { taxes: [ { label, amount } ], total }. It reads and writes nothing. */
	public static function ajax_tax(): void {
		self::gate();
		$lines = self::taxed( self::lines_from( self::arg( 'lines', 200000 ) )[0] );
		$rows  = class_exists( 'ZEST_Tax' ) ? ZEST_Tax::rows( $lines )['rows'] : array();
		self::answer( array( 'taxes' => self::tax_lines( $rows ), 'total' => ZEST_Docs_Gate::money( self::doc_total( $lines ) ) ) );
	}

	/** The lines of these added up, in minor units, without any tax. */
	private static function total_of( array $lines ): int {
		$t = 0;
		foreach ( $lines as $l ) {
			$t += is_array( $l ) ? (int) ZEST_Docs_Gate::line_cents( (string) ( $l['qty'] ?? '1' ), (int) ( $l['rate_cents'] ?? 0 ) ) : 0;
		}
		return $t;
	}

	/** The app's own warranty lines these lines' products have (they are taken off long notes and put back). */
	private static function warranty_lines( array $lines ): array {
		if ( ! class_exists( 'ZEST_Warranty_Note' ) || ! ZEST_Warranty_Note::enabled() ) {
			return array();
		}
		$families = ZEST_Warranty_Note::families_in( $lines ); // phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.famRemoved -- a method of this app's own class; the sniff reads its first letters as the old "fam" extension
		return array_values( array_filter( array_map( array( 'ZEST_Warranty_Note', 'line_for' ), $families ), 'strlen' ) );
	}

	/**
	 * A document's lines, notes and terms as Estimates' own paper has them, in its order: the business's closing line
	 * (last, once), the payment schedule (an estimate, when its switches say so), the warranty line. The notes a person typed
	 * are cut to NOTES_MAX; what the app adds comes on top of that, so a document saved again is the same document.
	 *
	 * Answers [ lines, notes, terms, rewritten ]. `rewritten`: the person changed the app's payment schedule in the notes, or
	 * took it out, and the app wrote it again (the save says so). It is not said for a block they did not type: one that is
	 * still as in $not_typed (the notes stored before, the notes the page itself last set) only changed with the prices.
	 */
	private static function paper_of( string $kind, array $lines, string $notes, string $terms, array $customer, array $not_typed = array() ): array {
		$lines = self::taxed( $lines );
		if ( ! class_exists( 'ZEST_Desk_Paper' ) ) {
			return array( $lines, self::mb_cut( $notes, self::NOTES_MAX ), $terms, false );
		}
		$lines = ZEST_Desk_Paper::tax_line( $lines );
		$doc   = ZEST_Desk_Paper::fb_doc( $kind, '', array( 'customer' => $customer, 'lines' => $lines, 'notes' => $notes, 'terms' => $terms ) );
		$sched = 'estimate' === $kind && class_exists( 'ZEST_Terms_Note' ) && ZEST_Desk_Paper::schedule_wanted( $doc );
		$block = static function ( $n ): ?string {
			return is_string( $n ) && '' !== $n && ZEST_Terms_Note::has_block( $n ) ? ZEST_Terms_Note::block_text( $n ) : null;
		};
		$long     = self::mb_len( $notes ) > self::NOTES_MAX;
		$took_out = $sched && ! $long && null === $block( $notes );
		if ( $long ) {
			foreach ( array_reverse( self::warranty_lines( $lines ) ) as $w ) {   // warranty() below writes them again
				$notes = $notes === $w ? '' : ( substr( $notes, - strlen( "\n\n" . $w ) ) === "\n\n" . $w ? substr( $notes, 0, - strlen( "\n\n" . $w ) ) : $notes );
			}
			$notes = self::mb_cut( $sched ? ZEST_Terms_Note::take_out( $notes ) : $notes, self::NOTES_MAX );
		}
		$rewritten = false;
		if ( $sched ) {
			$posted                = $block( $notes );
			list( $notes, $terms ) = ZEST_Desk_Paper::schedule_notes( $notes, $terms, $doc );
			$written               = $block( $notes );
			$before                = array_filter( array_map( $block, $not_typed ), 'is_string' );
			if ( null !== $posted ) {
				$rewritten = ! ZEST_Terms_Note::same( $posted, (string) $written ) && ! array_filter( $before, static function ( $b ) use ( $posted ) {
					return ZEST_Terms_Note::same( $posted, $b );
				} );
			} elseif ( $took_out && null !== $written ) {
				$rewritten = (bool) $before;
			}
		}
		return array( $lines, ZEST_Desk_Paper::warranty( $notes, $lines ), $terms, $rewritten );
	}

	/** A line named like the business's own closing line, but priced: refused. The app adds that line itself, at no charge. */
	private static function refuse_priced_tax( array $lines ): void {
		$i = class_exists( 'ZEST_Desk_Paper' ) ? ZEST_Desk_Paper::priced_tax_line( $lines ) : -1;
		if ( $i >= 0 ) {
			self::fail( sprintf( ZEST_Desk_Words::say( 'TAX_PRICED_WORDS' ), self::cut( (string) ( $lines[ $i ]['name'] ?? '' ) ), ZEST_Desk_Paper::tax_line_name() ), 200, 'tax_line_priced' );
		}
	}

	/* ------------------------------------------------------------------ the deposit limit and the payment schedule */

	/** One finding of the deposit rule as the screens read it. */
	private static function finding_out( $f ): array {
		$f = is_array( $f ) ? $f : array();
		return array(
			'where'   => (string) ( $f['where'] ?? '' ),
			'words'   => (string) ( $f['words'] ?? '' ),
			'why'     => (string) ( $f['why'] ?? '' ),
			'sure'    => ! empty( $f['sure'] ),
			'fixable' => ! empty( $f['fixable'] ),
		);
	}

	/** What the region's deposit limit says of a document, for the team's screens; null when it could not be read (never a refusal here). */
	private static function deposit_answer( string $kind, string $number, array $body, int $job = 0, string $estimate = '' ): ?array {
		if ( ! class_exists( 'ZEST_Desk_Paper' ) ) {
			return null;
		}
		try {
			$d = ZEST_Desk_Paper::findings( $kind, $number, $body, $job, $estimate );
		} catch ( \Throwable $e ) {
			self::log( 'the deposit wording of ' . self::safe_number( $number ) . ' could not be checked (' . get_class( $e ) . ').' );
			return null;
		}
		return array(
			'findings' => array_values( array_map( array( __CLASS__, 'finding_out' ), (array) $d['findings'] ) ),
			'blocking' => count( (array) $d['blocking'] ),
			'limit'    => (string) $d['limit'],
		);
	}

	/** An Estimates row's price before tax, as the deposit rule measures it, and its id in the billing system: [ minor units, id ]. */
	private static function job_of_row( array $row ): array {
		$id    = trim( (string) ( $row['billing_doc_id'] ?? '' ) );
		$items = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		$lines = array();
		foreach ( is_array( $items ) && class_exists( 'ZEST_Payment_Plan' ) ? $items : array() as $it ) {
			$p = ZEST_Payment_Plan::line( $it );
			if ( null !== $p ) {
				$lines[] = $p[5];   // the line as a billing system has it
			}
		}
		$job = $lines && class_exists( 'ZEST_Deposit_Rule' ) ? max( 0, (int) ZEST_Deposit_Rule::base( array( 'lines' => $lines ) ) ) : 0;
		return array( $job, self::fb_id_ok( $id ) ? $id : '' );
	}

	/**
	 * The price a stored invoice's deposit is measured on: [ minor units, estimate id, unread ]. The desk estimate it was made
	 * from, else the billing system's estimate it names (Estimates' own row); only when its measure needs one. `unread`: that
	 * estimate could not be read just now, so the price is not known (Email then refuses). One that is gone counts as none.
	 */
	private static function job_of_stored( array $row, array $body ): array {
		$none = array( 0, '', false );
		if ( 'invoice' !== ( $row['kind'] ?? '' ) || self::is_linked_row( $row ) || ! class_exists( 'ZEST_Desk_Paper' ) || ! class_exists( 'ZEST_Deposit_Rule' ) ) {
			return $none;
		}
		$number = self::safe_number( (string) ( $row['number'] ?? '' ) );
		try {
			if ( ! ZEST_Deposit_Rule::needs_estimate( ZEST_Desk_Paper::fb_doc( 'invoice', '', $body, '1' ) ) ) {
				return $none;
			}
			$from = (string) ( $row['from_doc'] ?? '' );
			if ( 1 === preg_match( self::ID_RE, $from ) ) {
				$g = ZEST_Docs_Gate::call( 'doc.get', array( 'id' => $from ) );
				if ( empty( $g['ok'] ) && ! in_array( (string) ( $g['error'] ?? '' ), array( 'not_found', 'body_missing' ), true ) ) {
					self::log( 'the estimate behind ' . $number . ' did not come back from the store (' . self::safe_code( (string) ( $g['error'] ?? '' ) ) . '); its deposit limit is not known.' );
					return array( 0, '', true );
				}
				$b = ! empty( $g['ok'] ) ? ZEST_Docs_Gate::unseal( (string) ( $g['result']['body'] ?? '' ) ) : null;
				return is_array( $b ) && 'estimate' === (string) ( $g['result']['doc']['kind'] ?? '' ) ? array( ZEST_Desk_Paper::job_pretax( 'estimate', $b ), '', false ) : $none;
			}
			$from = trim( (string) ( $body['from_fb'] ?? '' ) );
			if ( '' !== $from ) {
				$r = self::estimate_by_number( $from, $unread );
				if ( $unread ) {
					self::log( 'the estimate row behind ' . $number . ' could not be read; its deposit limit is not known.' );
					return array( 0, '', true );
				}
				return null !== $r ? array_merge( self::job_of_row( $r ), array( false ) ) : $none;
			}
		} catch ( \Throwable $e ) {
			self::log( 'the estimate behind ' . $number . ' could not be read for its deposit limit (' . get_class( $e ) . ').' );
			return array( 0, '', true );
		}
		return $none;
	}

	/**
	 * What Email would say now of this estimate's payment schedule, for the screens: { on, code, message }. An invoice, a
	 * linked record, or a site without the schedule: on false.
	 */
	private static function schedule_view( array $row, array $body, int $uid = 0 ): array {
		$out = array( 'on' => false, 'code' => '', 'message' => '' );
		if ( 'estimate' !== ( $row['kind'] ?? '' ) || self::is_linked_row( $row ) || ! class_exists( 'ZEST_Desk_Paper' ) ) {
			return $out;
		}
		$doc = ZEST_Desk_Paper::fb_doc( 'estimate', (string) ( $row['number'] ?? '' ), $body );
		if ( ! ZEST_Desk_Paper::schedule_wanted( $doc ) ) {
			return $out;
		}
		$out['on'] = true;
		$no        = self::approved( $row ) ? null : ZEST_Desk_Paper::schedule_refusal( $doc );
		if ( null !== $no ) {
			$why            = $uid > 0 ? self::why_not_changed( $uid, $row ) : '';
			$out['code']    = (string) $no[0];
			$out['message'] = self::with_true_end( (string) $no[1], $why, self::maker_for_end( $why, $row ) );
		}
		return $out;
	}

	/** A refusal whose last words say what this person can truly do: never "save it again" to someone who cannot. */
	private static function with_true_end( string $message, string $why, string $maker ): string {
		return '' !== $why && method_exists( 'ZEST_Desk_Paper', 'with_end' ) ? ZEST_Desk_Paper::with_end( $message, ZEST_Desk_Paper::state_end( $why, $maker ) ) : $message;
	}

	/** The customer the deposit preview reads (who it is, for the payment schedule's own test rule); never refused for a missing name. */
	private static function fix_customer( string $raw ): array {
		$c = '' !== $raw ? json_decode( $raw, true ) : null;
		if ( ! is_array( $c ) ) {
			return array();
		}
		$out = array();
		foreach ( array( 'name', 'first', 'last', 'company' ) as $k ) {
			$out[ $k ] = self::line( $c[ $k ] ?? '', self::CUSTOMER_FIELDS[ $k ] );
		}
		$name = trim( $out['first'] . ' ' . $out['last'] );
		if ( '' !== $name ) {
			$out['name'] = $name;
		}
		return $out;
	}

	/** The editor's lines with the closing line Save adds, put last and nothing else moved ("Line 2" stays the person's line 2). */
	private static function plus_tax( array $lines ): array {
		foreach ( $lines as $l ) {
			if ( ZEST_Desk_Paper::is_tax_line( $l ) ) {
				return $lines;
			}
		}
		return count( ZEST_Desk_Paper::tax_line( $lines ) ) > count( $lines )
			? array_merge( $lines, array( array( 'name' => ZEST_Desk_Paper::tax_line_name(), 'description' => '', 'qty' => '1', 'rate_cents' => 0 ) ) )
			: $lines;
	}

	/**
	 * zest_desk_dep_fix: "Fix the deposit wording" on what the editor holds, saved or not. A preview: it reads no document
	 * and writes nothing. An invoice's words are never changed (its notes can be a record of what was paid).
	 */
	public static function ajax_dep_fix(): void {
		self::gate();
		$kind                = 'invoice' === self::arg( 'kind', 10 ) ? 'invoice' : 'estimate';
		list( $lines, , $at ) = self::lines_from( self::arg( 'lines', 200000 ) );
		$notes               = self::text( self::arg( 'notes', 6000 ), 6000 );
		$terms               = self::text( self::arg( 'terms', 3000 ), 2000 );
		$out                 = array( 'changed' => false, 'notes' => $notes, 'terms' => $terms, 'lines' => array(), 'removed' => array(), 'wrote' => '' );
		if ( 'invoice' === $kind ) {
			self::answer( $out + array( 'message' => ZEST_Desk_Words::say( 'FIX_INVOICE' ) ) );
		}
		if ( ! class_exists( 'ZEST_Deposit_Rule' ) || ! class_exists( 'ZEST_Desk_Paper' ) ) {
			self::answer( $out );
		}
		$who = self::sent( 'customer' ) ? array( 'customer' => self::fix_customer( self::arg( 'customer', 100000 ) ) ) : array();
		// the estimate as Save writes it: with the closing line, and with the payment schedule when it will carry one
		$body = static function ( array $ls, string $n, string $t ) use ( $who ): array {
			return $who + array( 'lines' => self::taxed( $who ? self::plus_tax( $ls ) : $ls ), 'notes' => $n, 'terms' => $t );
		};
		$doc  = ZEST_Desk_Paper::fb_doc( 'estimate', '', $body( $lines, $notes, $terms ) );
		if ( $who && ZEST_Desk_Paper::schedule_wanted( $doc ) ) {
			list( $notes, $terms ) = ZEST_Desk_Paper::schedule_notes( $notes, $terms, $doc );
			$out                   = array_merge( $out, array( 'notes' => $notes, 'terms' => $terms ) );
			$doc                   = ZEST_Desk_Paper::fb_doc( 'estimate', '', $body( $lines, $notes, $terms ) );
		}
		$editor = array();
		foreach ( $lines as $l ) {
			$editor[] = array( 'name' => $l['name'], 'description' => $l['description'], 'qty' => $l['qty'], 'rate' => ZEST_Docs_Gate::money( $l['rate_cents'] ) );
		}
		list( $new_notes, $new_terms, $new_lines, $removed, $wrote ) = ZEST_Deposit_Rule::fix_doc( $doc, $editor );
		if ( ! $removed ) {
			self::answer( $out + array( 'after' => self::deposit_answer( 'estimate', '', $body( $lines, $notes, $terms ) ) ) );
		}
		$changed = array();
		foreach ( $new_lines as $i => $l ) {
			if ( isset( $editor[ $i ] ) && array( $l['name'], $l['description'] ) !== array( $editor[ $i ]['name'], $editor[ $i ]['description'] ) ) {
				$lines[ $i ]['name']        = (string) $l['name'];
				$lines[ $i ]['description'] = (string) $l['description'];
				$changed[]                  = array( 'i' => (int) ( $at[ $i ] ?? $i ), 'name' => (string) $l['name'], 'description' => (string) $l['description'] );
			}
		}
		self::answer( array(
			'changed' => true,
			'notes'   => (string) $new_notes,
			'terms'   => (string) $new_terms,
			'lines'   => $changed,
			'removed' => array_values( array_map( array( __CLASS__, 'cut_text' ), array_map( 'strval', (array) $removed ) ) ),
			'wrote'   => self::cut( (string) $wrote ),
			'after'   => self::deposit_answer( 'estimate', '', $body( $lines, (string) $new_notes, (string) $new_terms ) ),
		) );
	}

	/* ------------------------------------------------------------------ saving */

	/** What the business calls a postal code, inside a sentence. */
	private static function postcode_word(): string {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'postcode_word' ) ? (string) ZDZ_Business_Profile::postcode_word() : __( 'postal code', 'zorderz' );
	}

	/** The store's sealed label: what the list shows of a document without opening it. */
	private static function label_of( array $customer, int $for_uid, string $due, string $origin ): string {
		$l = array( 'name' => self::label_name( $customer ), 'email' => (string) ( $customer['email'] ?? '' ) );
		if ( $for_uid > 0 ) {
			$l['for'] = $for_uid;
		}
		if ( '' !== $due ) {
			$l['due'] = $due;
		}
		$l['from_old'] = self::origin_seal( $origin, true );
		return ZEST_Docs_Gate::seal( $l );
	}

	/** The customer's name as the label keeps it (the body keeps the whole of it). */
	private static function label_name( array $customer ): string {
		return self::mb_cut( (string) ( $customer['name'] ?? '' ), 200 );
	}

	/**
	 * Is this stored document the same press again: the same person, kind, first version, total and customer? A page that
	 * used a number again for other work gets a new number, never someone's earlier document in place of its own.
	 */
	private static function same_press( $own, int $uid, string $kind, int $total, array $customer ): bool {
		if ( ! is_array( $own ) || (int) ( $own['created_by'] ?? 0 ) !== $uid || (string) ( $own['kind'] ?? '' ) !== $kind
			|| 1 !== (int) ( $own['version'] ?? 0 ) || (int) ( $own['total_cents'] ?? -1 ) !== $total ) {
			return false;
		}
		$l = ZEST_Docs_Gate::unseal( (string) ( $own['label'] ?? '' ) );
		return is_array( $l ) && (string) ( $l['name'] ?? '' ) === self::label_name( $customer ) && (string) ( $l['email'] ?? '' ) === (string) ( $customer['email'] ?? '' );
	}

	/** The document the store has under this number: [ row or null, could it be asked ]. */
	private static function find_number( string $number ): array {
		$f = ZEST_Docs_Gate::call( 'doc.find', array( 'number' => $number ) );
		return array( ! empty( $f['ok'] ) && is_array( $f['result']['doc'] ?? null ) ? $f['result']['doc'] : null, ! empty( $f['ok'] ) );
	}

	/** What a document already in the store holds, for the answer to a press repeated: { fb_client (null: not read), for }. */
	private static function stored_kept( array $row ): array {
		$g = ZEST_Docs_Gate::call( 'doc.get', array( 'id' => (string) ( $row['id'] ?? '' ) ) );
		$b = ! empty( $g['ok'] ) ? ZEST_Docs_Gate::unseal( (string) ( $g['result']['body'] ?? '' ) ) : null;
		if ( is_array( $b ) ) {
			return array( 'fb_client' => (string) ( $b['fb_client'] ?? '' ), 'for' => self::for_info( self::for_of( $b ) ) );
		}
		$l = ZEST_Docs_Gate::unseal( (string) ( $row['label'] ?? '' ) );
		return array( 'fb_client' => null, 'for' => self::for_info( is_array( $l ) ? self::for_of( $l ) : 0 ) );
	}

	/** The save may have gone through and its answer been lost: nothing more is tried, and the person is told where to look. */
	private static function fail_unsure( string $number ): void {
		/* translators: %s: the document's number */
		self::fail( sprintf( __( 'It may have been saved as %s. Look in the list before saving it again.', 'zorderz' ), $number ), 200, 'unsure', array( 'number' => $number ) );
	}

	/** The number the page drew for this document, when it is one of ours, of this kind, of today or yesterday; else ''. */
	private static function asked_number( string $kind ): string {
		$n = strtoupper( self::line( self::arg( 'number', 40 ), 40 ) );
		return ZEST_Docs_Gate::is_temp_number( $n ) && ! ZEST_Docs_Gate::looks_like_code( $n )
			&& ( 'invoice' === $kind ? 'I' : 'E' ) === $n[5]
			&& in_array( substr( $n, 7, 4 ), array( self::day( 'md' ), self::day( 'md', time() - DAY_IN_SECONDS ) ), true ) ? $n : '';
	}

	/** zest_desk_save: a new document, or a change to one that nobody else has yet. */
	public static function ajax_save(): void {
		$uid  = self::gate();
		$form = array(
			'issued'    => self::day(),   // read once: the paper's date and the due date's check agree across midnight
			'customer'  => self::customer_from( self::arg( 'customer', 100000 ) ),
			'lines'     => self::lines_from( self::arg( 'lines', 200000 ) )[0],
			'notes'     => self::text( self::arg( 'notes', 6000 ), 6000 ),
			'notes_set' => self::text( self::arg( 'notes_set', 12000 ), 12000 ),
			'terms'     => self::text( self::arg( 'terms', 3000 ), 2000 ),
			'reference' => self::reference_clean( self::arg( 'reference', 200 ) ),
			'for'       => self::for_asked(),
			'due'       => self::sent( 'due' ) ? self::arg( 'due', 20 ) : null,
		);
		if ( self::temp_like( $form['reference'] ) ) {
			$sample = self::suggest_reference( $form['customer'], $form['lines'] );
			self::fail( sprintf( ZEST_Desk_Words::say( 'REF_INVALID' ), self::postcode_word(), '' !== $sample ? $sample : '00000-AB' ), 200, 'reference_invalid' );
		}
		if ( '' === $form['reference'] ) {
			$form['reference'] = self::suggest_reference( $form['customer'], $form['lines'] );
		}
		$id = self::arg( 'id', 40 );
		if ( '' !== $id ) {
			self::save_edit( $uid, $id, $form );
		} else {
			self::save_new( $uid, $form );
		}
	}

	/** A change to a stored document: by its maker or someone who sees everything, only while nobody else has it. */
	private static function save_edit( int $uid, string $id, array $form ): void {
		list( $row, $body ) = self::open_doc( $uid, $id );
		if ( self::of_estimates( $body ) ) {
			self::fail( __( 'This estimate is changed in Estimates: open it there. What you change there is on this document too.', 'zorderz' ), 200, 'in_estimates' );
		}
		if ( self::approved( $row ) ) {
			self::fail( ZEST_Docs_Gate::message_for( 'approved' ), 200, 'approved' );
		}
		if ( ! self::editable( $row ) ) {
			self::fail( ZEST_Docs_Gate::message_for( 'locked' ), 200, 'locked' );
		}
		if ( ! self::sees_all( $uid ) && (int) ( $row['created_by'] ?? 0 ) !== $uid ) {
			self::not_found();
		}
		$kind   = 'invoice' === ( $row['kind'] ?? '' ) ? 'invoice' : 'estimate';
		$origin = self::origin_of( $body );
		$issued = null !== self::real_date( (string) ( $body['issued'] ?? '' ) ) ? (string) $body['issued'] : $form['issued'];
		$due    = null !== $form['due'] ? self::due_checked( $form['due'], $kind, $issued ) : self::due_of( $body );
		$terms  = self::terms_for_due( $form['terms'], $kind, $due, self::due_of( $body ) );

		// Who it is for stays, unless someone else is chosen from the list. The choice is checked against the person in effect
		// (an administrator's choice first) and against the document's own, so neither can be changed around the other.
		$asked = $form['for'];
		$was   = self::for_of( $body );
		if ( 0 !== $asked && ( $asked !== self::for_now( $id, $body ) || $asked !== $was ) ) {
			if ( $asked < 0 || ! self::person_for( $asked ) ) {
				self::fail_for_invalid();
			}
			self::may_hand_on_or_fail( $uid, $origin );
		}
		$for = $asked > 0 ? $asked : $was;
		// The editor says whom it started from (for_seen). When that is no longer the salesperson in effect, nothing is saved
		// and the page reads the document again; the same press repeated (it already made this person the one) goes on.
		$override = self::override_of( $id );
		$seen     = -1;
		if ( 0 !== $asked ) {
			$seen = trim( self::arg( 'for_seen', 20 ) );
			$seen = preg_match( '/^\d{1,10}\z/', $seen ) ? (int) $seen : -1;
			$now  = self::salesperson_of( $id, $body['for'] ?? null, $body['made_by'] ?? null );
			$now  = null === $now ? 0 : $now['uid'];
			if ( $seen !== $now && $asked !== $now ) {
				self::fail( ZEST_Desk_Words::say( 'FOR_SEEN_CHANGED' ), 200, 'for_changed' );
			}
		}

		$kept = (string) ( $body['fb_client'] ?? '' );
		$pick = self::sent( 'fb_client' ) ? trim( self::arg( 'fb_client', 30 ) ) : $kept;
		$pick = '' !== $pick ? self::picked_client( $pick, $form['customer'], $uid, $pick !== $kept ) : '';
		$base = (int) self::arg( 'base_version', 10 );
		self::refuse_priced_tax( $form['lines'] );
		list( $lines, $notes, $terms, $rewritten ) = self::paper_of( $kind, $form['lines'], $form['notes'], $terms, $form['customer'], array( (string) ( $body['notes'] ?? '' ), $form['notes_set'] ) );
		if ( (int) ( $row['version'] ?? 1 ) === $base && ! self::old_link_off( $row, $body, (string) ( $form['customer']['email'] ?? '' ), $uid ) ) {
			self::fail( __( 'The link that went to the old email address could not be turned off just now, so nothing was saved. Try again in a minute.', 'zorderz' ), 200, 'link_on' );
		}
		$body = array_merge( $body, array(
			'customer'  => $form['customer'],
			'lines'     => $lines,
			'notes'     => $notes,
			'terms'     => $terms,
			'reference' => $form['reference'],
			'edited_by' => array( 'id' => $uid, 'name' => self::name_of( $uid ) ),
			'from_old'  => self::origin_seal( $origin, false ),
		) );
		foreach ( array( 'for' => $for > 0 ? array( 'uid' => $for ) : null, 'fb_client' => $pick, 'due' => $due ) as $k => $v ) {
			if ( null === $v || '' === $v ) {
				unset( $body[ $k ] );
			} else {
				$body[ $k ] = $v;
			}
		}
		$r = self::must( ZEST_Docs_Gate::call( 'doc.update', array(
			'id'           => $id,
			'base_version' => $base,
			'total_cents'  => self::doc_total( $lines ),
			'label'        => self::label_of( $form['customer'], $for, $due, $origin ),
			'body'         => ZEST_Docs_Gate::seal( $body ),
			'updated_by'   => $uid,
		) ) );
		// The person changed what the page showed them: the later, plainer choice, so an administrator's choice gives way to
		// it. What was shown and only sent again never clears it; a newer choice made meanwhile stays.
		$cleared = $asked > 0 && $seen >= 0 && $asked !== $seen && $override > 0 ? self::clear_override( $id, $override ) : 0;
		self::log_for_change( $uid, (string) $row['number'], $was, $for, $cleared );
		list( $job, $estimate ) = self::job_of_stored( $row, $body );
		self::answer( array(
			'id'        => $id,
			'number'    => (string) $row['number'],
			'version'   => (int) ( $r['version'] ?? $base + 1 ),
			'fb_client' => $pick,
			'for'       => self::for_info( $for ),
			'deposit'   => self::deposit_answer( $kind, (string) $row['number'], $body, $job, $estimate ),
		) + ( $rewritten ? array( 'schedule_rewritten' => true ) : array() ) );
	}

	/**
	 * What a new document is made from, checked for this person: { origin (see origin_of()), from_id, from_fb, from_number,
	 * client (kept for the same customer), job, estimate, billing (the source estimate's id in the billing system), whole (what the
	 * desk's estimate comes to, in cents; null for one of the billing system), row (the estimate of this app it stands for, 0 for none) }.
	 */
	private static function made_from( int $uid, string $kind, array $customer, int $for_uid ): array {
		$out = array( 'origin' => '', 'from_id' => self::arg( 'from_id', 40 ), 'from_fb' => '', 'from_number' => '', 'client' => '', 'job' => 0, 'estimate' => '', 'billing' => '', 'whole' => null, 'row' => 0 );

		// An estimate of the billing system the app has a row of: only one this person may open.
		$asked = trim( self::arg( 'from_fb', 40 ) );
		$erow  = self::fb_number_ok( $asked ) ? self::estimate_by_number( $asked ) : null;
		if ( null !== $erow && ( self::owns_row( $uid, $erow ) || self::may_open_old( $uid, (string) ( $erow['billing_doc_id'] ?? '' ) ) ) ) {
			$out['from_fb'] = $asked;
			$out['row']     = (int) ( $erow['id'] ?? 0 );
			$out['origin']  = self::fb_id_ok( $erow['billing_doc_id'] ?? '' ) ? (string) $erow['billing_doc_id'] : '?';
			$out['billing'] = '?' === $out['origin'] ? '' : $out['origin'];
			if ( 'invoice' === $kind ) {
				list( $out['job'], $out['estimate'] ) = self::job_of_row( $erow );
			}
		}
		// The same by its id (one that has no number there), from "Make a new estimate from it".
		$old_id = trim( self::arg( 'from_old', 64 ) );
		if ( '' === $out['origin'] && '' === $out['from_id'] && '' !== $old_id && self::may_open_old( $uid, $old_id ) ) {
			$out['origin']  = $old_id;
			$out['billing'] = $old_id;
		}
		if ( '' === $out['from_id'] ) {
			return $out;
		}

		// A desk estimate, turned into an invoice: it passes on what it was itself made from.
		list( $frow, $fbody ) = self::open_doc( $uid, $out['from_id'] );
		if ( 'estimate' !== ( $frow['kind'] ?? '' ) || 'invoice' !== $kind ) {
			self::fail( __( 'An invoice can be made from an estimate only.', 'zorderz' ) );
		}
		if ( self::of_estimates( $fbody ) && class_exists( 'ZEST_Away' ) && ZEST_Away::holds_back( $frow, $fbody ) ) {
			self::fail( __( 'This estimate was changed since. Wait a minute, open it again, and make the invoice from it as it is now.', 'zorderz' ), 200, 'changed_since' );
		}
		$out['origin']      = self::origin_of( $fbody );
		$out['from_number'] = (string) ( $frow['number'] ?? '' );
		$out['whole']       = (int) ( $frow['total_cents'] ?? 0 );
		$out['row']         = self::of_estimates( $fbody ) ? (int) $fbody['est']['row'] : $out['row'];
		$out['billing']     = self::billing_estimate_of( $frow, $fbody );
		$src_for            = self::for_now( $out['from_id'], $fbody );
		if ( class_exists( 'ZEST_Desk_Old' ) ) {
			$old   = self::is_linked_row( $frow ) ? ZEST_Desk_Old::old_of_body( $fbody ) : null;
			$fbody = ZEST_Desk_Old::view_body( $fbody );
			if ( null !== $old && 'estimate' === (string) $old['kind'] ) {
				$number             = (string) ( $old['number'] ?? '' );
				$out['origin']      = (string) $old['id'];
				$out['from_number'] = '' !== $number ? $number : $out['from_number'];
				if ( self::same_customer( $customer, is_array( $fbody['customer'] ?? null ) ? $fbody['customer'] : array() ) ) {
					// the same customer: the invoice keeps that estimate's client and number, so it is never billed to a second one
					$out['client']  = (string) ( $old['client_id'] ?? '' );
					$out['from_fb'] = '' === $out['from_fb'] && self::fb_number_ok( $number ) ? $number : $out['from_fb'];
				}
			}
		}
		$out['job'] = class_exists( 'ZEST_Desk_Paper' ) ? ZEST_Desk_Paper::job_pretax( 'estimate', $fbody ) : 0;
		if ( $for_uid > 0 && $for_uid !== $src_for ) {
			self::may_hand_on_or_fail( $uid, $out['origin'] );
		}
		return $out;
	}

	/** The billing system's id of a desk estimate: a linked one's own, or the one it was given there; '' when it has none yet. */
	private static function billing_estimate_of( array $row, array $body ): string {
		$old = self::is_linked_row( $row ) && class_exists( 'ZEST_Desk_Old' ) ? ZEST_Desk_Old::old_of_body( $body ) : null;
		$id  = null !== $old ? $old['id'] : ( 'done' === (string) ( $row['fb_state'] ?? '' ) ? ( $row['fb_id'] ?? '' ) : '' );
		return self::fb_id_ok( $id ) ? (string) $id : '';
	}

	/**
	 * The invoice the billing system has already for this estimate of its own (ZEST_Desk_Old::invoiced()), as this person may know it:
	 * its number only for someone who may see that estimate, else that there is one. null: none, or not known.
	 */
	private static function billing_invoice_of( int $uid, string $fb_id ): ?array {
		$f = '' !== $fb_id && class_exists( 'ZEST_Desk_Old' ) && method_exists( 'ZEST_Desk_Old', 'invoiced' ) ? ZEST_Desk_Old::invoiced( $fb_id ) : null;
		return null === $f || true === ZEST_Desk_Old::may_see_estimate( $uid, $fb_id ) ? $f : array( 'number' => '', 'key' => $fb_id . ':' );
	}

	/**
	 * The newest invoice the desk has of this estimate ($from: made_from()) that the billing system does not have yet, when what is
	 * invoiced already and this one ($total, cents) come to more than the estimate: { number, key, total, ours, keys }; else null.
	 * A deposit and the rest never do. Among the 200 invoices changed last; $not: the number this very press was given, which it may
	 * have stored already. A store that does not answer asks nothing: the save itself will say so.
	 */
	private static function desk_invoice_of( int $uid, array $from, int $total, string $not ): ?array {
		if ( '' === $from['from_id'] && '' === $from['from_fb'] ) {
			return null;
		}
		$r    = ZEST_Docs_Gate::call( 'doc.list', array( 'kind' => 'invoice', 'open_only' => 1, 'limit' => 200 ) );
		$sum  = 0;
		$last = null;
		$keys = array();
		foreach ( ! empty( $r['ok'] ) ? (array) ( $r['result']['docs'] ?? array() ) : array() as $d ) {
			$of = is_array( $d ) && ( ( '' !== $from['from_id'] && $from['from_id'] === (string) ( $d['from_doc'] ?? '' ) ) || ( '' !== $from['from_fb'] && $from['from_fb'] === (string) ( $d['from_fb'] ?? '' ) ) );
			if ( $of && 'void' !== (string) ( $d['status'] ?? '' ) && 'done' !== (string) ( $d['fb_state'] ?? '' ) && $not !== (string) ( $d['number'] ?? '' ) ) {
				$sum   += (int) ( $d['total_cents'] ?? 0 );
				$last   = $last ?? $d;
				$keys[] = 'desk:' . (string) ( $d['id'] ?? '' );   // a yes that named any of them stands
			}
		}
		if ( null === $last ) {
			return null;
		}
		$whole = $from['whole'] ?? ( '' !== $from['billing'] && class_exists( 'ZEST_Desk_Old' ) ? (int) ( ZEST_Desk_Old::doc( $uid, 'estimate', $from['billing'] )['amount_cents'] ?? 0 ) : 0 );
		return $sum + $total <= $whole ? null : array(
			'number' => (string) ( $last['number'] ?? '' ),
			'key'    => $keys[0],
			'total'  => self::dollars( ZEST_Docs_Gate::money( (int) ( $last['total_cents'] ?? 0 ) ) ),
			'ours'   => true,
			'keys'   => $keys,
		);
	}

	/** The invoice this site made of that estimate of its own (ZEST_Sheet::own_invoice()): { number, key, total, here }, or null. */
	private static function site_invoice_of( int $row_id ): ?array {
		$row = $row_id > 0 ? ZEST_Access::row( $row_id ) : null;
		$id  = (int) ( $row['converted_invoice_id'] ?? 0 );
		if ( $id <= 0 ) {
			return null;
		}
		global $wpdb;
		$inv = $wpdb->get_row( $wpdb->prepare( 'SELECT invoice_number, total_amount, status FROM ' . ZEST_DB::invoices_table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table name; the id is a placeholder
		return ! is_array( $inv ) || 'void' === (string) $inv['status'] ? null : array(
			'number' => (string) $inv['invoice_number'],
			'key'    => 'site:' . $id,
			'total'  => self::dollars( number_format( (float) $inv['total_amount'], 2, '.', '' ) ),
			'here'   => true,
		);
	}

	/** The same customer: the same email; without one on either side, the same name. */
	private static function same_customer( array $a, array $b ): bool {
		$k = static function ( array $c, string $f ): string {
			return self::lower( trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $c[ $f ] ?? '' ) ) ) );
		};
		if ( '' !== $k( $a, 'email' ) || '' !== $k( $b, 'email' ) ) {
			return $k( $a, 'email' ) === $k( $b, 'email' );
		}
		return '' !== $k( $a, 'name' ) && $k( $a, 'name' ) === $k( $b, 'name' );
	}

	/** May this person open this estimate of the billing system on the desk's Earlier tab? */
	private static function may_open_old( int $uid, string $fb_id ): bool {
		return self::fb_id_ok( $fb_id ) && class_exists( 'ZEST_Desk_Old' ) && ZEST_Desk_Old::allowed( $uid ) && null !== ZEST_Desk_Old::doc( $uid, 'estimate', $fb_id );
	}

	/** A new document. */
	private static function save_new( int $uid, array $form ): void {
		$kind = self::arg( 'kind', 10 );
		if ( ! in_array( $kind, array( 'estimate', 'invoice' ), true ) ) {
			self::fail( __( 'Choose an estimate or an invoice.', 'zorderz' ) );
		}
		self::refuse_priced_tax( $form['lines'] );
		$asked = $form['for'];
		if ( $asked < 0 || ( $asked > 0 && ! self::person_for( $asked ) ) ) {
			self::fail_for_invalid();
		}
		$for = $asked > 0 ? $asked : ( self::person_for( $uid ) ? $uid : 0 );
		if ( $for <= 0 && self::uses_codes() ) {
			self::fail( ZEST_Desk_Words::say( 'FOR_REQUIRED' ), 200, 'for_required' );
		}
		$due   = self::due_checked( (string) $form['due'], $kind, $form['issued'] );
		$terms = self::terms_for_due( $form['terms'], $kind, $due, '' );
		$from  = self::made_from( $uid, $kind, $form['customer'], $for );
		// A second invoice of one estimate only once this person has confirmed it. Asked of the site's copies now, whatever the page knew
		// when the form was opened: the page says which invoice it means, never "none".
		$has = 'invoice' === $kind ? self::billing_invoice_of( $uid, $from['billing'] ) : null;
		if ( null !== $has && $has['key'] !== self::arg( 'second_invoice', 120 ) ) {
			self::fail( '' !== $has['number'] ? sprintf( self::old_words( 'INVOICED' ), $has['number'] ) : self::old_words( 'INVOICED_ANY' ), 200, 'invoiced', array( 'fb_invoice' => $has ) );
		}
		$pick  = self::picked_client( self::arg( 'fb_client', 30 ), $form['customer'], $uid );
		if ( '' === $pick && '' !== $from['client'] ) {
			$pick = self::picked_client( $from['client'], $form['customer'], $uid, false );
		}
		list( $lines, $notes, $terms, $rewritten ) = self::paper_of( $kind, $form['lines'], $form['notes'], '' !== $terms ? $terms : self::default_terms(), $form['customer'], array( $form['notes_set'] ) );
		$total = self::doc_total( $lines );
		$body  = array(
			'v'           => 1,
			'kind'        => $kind,
			'number'      => '',
			'issued'      => $form['issued'],
			'customer'    => $form['customer'],
			'lines'       => $lines,
			'notes'       => $notes,
			'terms'       => $terms,
			'reference'   => $form['reference'],
			'from_fb'     => $from['from_fb'],
			'from_number' => $from['from_number'],
			'made_by'     => array( 'id' => $uid, 'name' => self::name_of( $uid ) ),
			'from_old'    => self::origin_seal( $from['origin'], false ),
		) + ( $for > 0 ? array( 'for' => array( 'uid' => $for ) ) : array() )   // none where nobody has a code: its maker counts
			+ ( '' !== $due ? array( 'due' => $due ) : array() ) + ( '' !== $pick ? array( 'fb_client' => $pick ) : array() );
		$args  = array(
			'kind'        => $kind,
			'total_cents' => $total,
			'label'       => self::label_of( $form['customer'], $for, $due, $from['origin'] ),
			'created_by'  => $uid,
		) + ( '' !== $from['from_id'] ? array( 'from_doc' => $from['from_id'] ) : array() ) + ( '' !== $from['from_fb'] ? array( 'from_fb' => $from['from_fb'] ) : array() );

		$kept    = array( 'fb_client' => $pick, 'for' => self::for_info( $for ) );
		$deposit = static function ( string $number ) use ( $kind, $body, $from ): array {
			return array( 'deposit' => self::deposit_answer( $kind, $number, $body, $from['job'], $from['estimate'] ) );
		};
		$asked   = self::asked_number( $kind );
		$ours    = 'invoice' === $kind && null === $has ? self::desk_invoice_of( $uid, $from, $total, $asked ) : null;
		$here    = 'invoice' === $kind && null === $has ? self::site_invoice_of( $from['row'] ) : null;
		$sure    = in_array( self::arg( 'second_invoice', 120 ), array_merge( $ours['keys'] ?? array(), null !== $here ? array( $here['key'] ) : array() ), true );   // a yes to one of them is a yes to a second invoice
		if ( null !== $here && ! $sure ) {
			/* translators: 1: an invoice's number, 2: an amount */
			self::fail( sprintf( __( 'This estimate already has invoice #%1$s on this site, for %2$s, so nothing was saved. To make a second one all the same, reload the app and save it again.', 'zorderz' ), $here['number'], $here['total'] ), 200, 'invoiced', array( 'fb_invoice' => $here ) );
		}
		if ( null !== $ours && ! $sure ) {
			unset( $ours['keys'] );
			/* translators: 1: an invoice's number, 2: an amount */
			self::fail( sprintf( __( 'This estimate already has invoice %1$s on the desk, for %2$s, so nothing was saved. To make a second one all the same, reload the app and save it again.', 'zorderz' ), $ours['number'], $ours['total'] ), 200, 'invoiced', array( 'fb_invoice' => $ours ) );
		}
		for ( $try = 0; $try < 3; $try++ ) {
			$own            = 0 === $try && '' !== $asked;
			$number         = $own ? $asked : ZEST_Docs_Gate::new_number( $kind );
			$body['number'] = $number;
			$args['number'] = $number;
			$args['body']   = ZEST_Docs_Gate::seal( $body );
			$r              = ZEST_Docs_Gate::call( 'doc.create', $args );
			if ( ZEST_Docs_Gate::maybe_saved( $r ) ) {
				// It may be saved and only its answer lost. Asked once more under the SAME number: "taken" by a document this very
				// press made is that document. Without a sure answer nothing more is tried: never a second over a first.
				$r = ZEST_Docs_Gate::call( 'doc.create', $args );
				if ( 'number_taken' === ( $r['error'] ?? '' ) ) {
					list( $doc, $answered ) = self::find_number( $number );
					if ( ! $answered ) {
						self::fail_unsure( $number );
					}
					if ( self::same_press( $doc, $uid, $kind, $total, $form['customer'] ) ) {
						$r    = array( 'ok' => true, 'result' => array( 'id' => (string) $doc['id'] ) );
						$kept = self::stored_kept( $doc );
					}
				} elseif ( ZEST_Docs_Gate::maybe_saved( $r ) ) {
					self::fail_unsure( $number );
				}
				$own = false;   // looked up already
			}
			if ( ! empty( $r['ok'] ) ) {
				self::log( $number . ' made by user ' . $uid . '.' );
				self::answer( array( 'id' => (string) ( $r['result']['id'] ?? '' ), 'number' => $number, 'version' => 1 ) + $kept + $deposit( $number )
					+ ( $rewritten ? array( 'schedule_rewritten' => true ) : array() ) );
			}
			if ( 'number_taken' !== ( $r['error'] ?? '' ) ) {
				self::must( $r );   // a plain refusal, as it is
			}
			if ( $own ) {
				// The page's number is taken: by this very press (repeated after a lost answer) it is that document; by anything
				// else, a new number is drawn.
				list( $doc, $answered ) = self::find_number( $number );
				if ( ! $answered ) {
					self::fail_unsure( $number );
				}
				if ( self::same_press( $doc, $uid, $kind, $total, $form['customer'] ) ) {
					self::answer( array( 'id' => (string) $doc['id'], 'number' => $number, 'version' => (int) ( $doc['version'] ?? 1 ), 'again' => true ) + self::stored_kept( $doc ) + $deposit( $number ) );
				}
			}
		}
		self::fail( __( 'It could not be saved. Try again.', 'zorderz' ), 200, 'number_taken' );
	}

	/* ------------------------------------------------------------------ starting from an estimate the app has */

	/**
	 * The newest Estimates row with this document number, or null: never a test row. $unread is set to true when the table
	 * could not be read (which is not "no such row").
	 */
	private static function estimate_by_number( string $number, &$unread = false ): ?array {
		$unread = false;
		if ( ! class_exists( 'ZEST_Access' ) ) {
			return null;
		}
		global $wpdb;
		$row = ZEST_Access::row_by_number( $number );
		if ( null === $row && '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			$unread = true;
		}
		return null !== $row && empty( $row['pv_test'] ) ? $row : null;
	}

	/** Who a document started from this row is for: the salesperson the row names, else its maker (never the office); 0 when nobody on the list. */
	private static function prefill_for( array $row ): int {
		if ( ! class_exists( 'ZEST_Salesperson' ) ) {
			return 0;
		}
		foreach ( (array) ( ZEST_Salesperson::for_row( $row )['salesperson_uids'] ?? array() ) as $u ) {
			if ( self::person_for( (int) $u ) ) {
				return (int) $u;
			}
		}
		$maker = (int) ( $row['created_by'] ?? 0 );
		return $maker > 0 && self::person_for( $maker ) && ! in_array( 'zdz_operator', self::roles_of( $maker ), true ) ? $maker : 0;
	}

	/**
	 * An Estimates row's lines as the desk has them, worded as Estimates sends them to the billing system, gate codes cut.
	 * $whole: the whole text, uncut, for comparing two versions of it.
	 */
	public static function row_lines( array $items, bool $whole = false ): array {
		$out = array();
		foreach ( $items as $it ) {
			$p = class_exists( 'ZEST_Payment_Plan' ) ? ZEST_Payment_Plan::line( $it ) : null;
			if ( null === $p || ZEST_Whole_Lines::is_blank( $it ) ) {
				continue;
			}
			$unit  = is_array( $it['unit_cost'] ?? null ) ? ( $it['unit_cost']['amount'] ?? 0 ) : ( $it['unit_cost'] ?? ( $it['rate'] ?? ( $it['unit_price'] ?? 0 ) ) );
			$rate  = ZEST_Docs_Gate::cents( number_format( is_numeric( $unit ) ? (float) $unit : 0.0, 2, '.', '' ) );
			$out[] = array(
				'name'        => self::cut( self::line( $p[0], $whole ? self::WHOLE : 200 ) ),
				'description' => self::cut( self::text( $p[1] === $p[0] ? '' : $p[1], $whole ? self::WHOLE : 2000 ) ),
				'qty'         => ZEST_Payment_Plan::qty( $p[2] ),
				'rate'        => ZEST_Docs_Gate::money( (int) $rate ),
			) + ( class_exists( 'ZEST_Tax' ) ? ZEST_Tax::marks( $it ) : array() );
		}
		return $out;
	}

	/** The answer to "start from this estimate". Its notes are left out: internal words live there. */
	private static function send_prefill( int $uid, array $row, string $number, array $extra = array() ): void {
		$items = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		self::audit( $uid, 'prefill', 'started from estimate #' . self::safe_number( $number ), array( 'number' => self::safe_number( $number ) ) );
		self::answer( array(
			'customer'  => self::customer_of_row( $row ),
			'lines'     => self::row_lines( is_array( $items ) ? $items : array() ),
			'notes'     => '',
			'terms'     => self::default_terms(),
			'reference' => self::cut( (string) ( $row['reference'] ?? '' ) ),
			'from_fb'   => self::fb_number_ok( $number ) ? $number : '',
			'for_uid'   => self::prefill_for( $row ),
		) + $extra );
	}

	/** zest_desk_prefill: the customer and the lines of an estimate the app has, by its number, or by its id from the Earlier tab. */
	public static function ajax_prefill(): void {
		$uid = self::gate();
		$id  = trim( self::arg( 'fb_id', 64 ) );
		if ( '' !== $id ) {
			// The rule that showed the button decides (ZEST_Desk_Old::doc()).
			$old = self::fb_id_ok( $id ) && class_exists( 'ZEST_Desk_Old' ) && ZEST_Desk_Old::allowed( $uid ) ? ZEST_Desk_Old::doc( $uid, 'estimate', $id ) : null;
			if ( ! is_array( $old ) || ! is_array( $old['row'] ?? null ) ) {
				self::fail( __( 'The app has no such estimate that you can open. Type the customer and lines in yourself, or ask the person whose estimate it is.', 'zorderz' ) );
			}
			self::send_prefill( $uid, $old['row'], trim( (string) ( $old['row']['billing_doc_num'] ?? '' ) ), array( 'from_old' => $id ) );
		}
		$number = ltrim( trim( self::line( self::arg( 'fb_number', 40 ), 40 ) ), '#' );
		if ( '' === $number || ! self::fb_number_ok( $number ) ) {
			self::fail( __( 'Type the estimate\'s number.', 'zorderz' ) );
		}
		$row = self::estimate_by_number( $number );
		if ( null === $row || ! self::owns_row( $uid, $row ) ) {
			/* translators: %s: an estimate's number */
			self::fail( sprintf( __( 'The app has no estimate #%s that you can open. Type the customer and lines in yourself, or ask the person whose estimate it is.', 'zorderz' ), $number ) );
		}
		self::send_prefill( $uid, $row, $number );
	}
}
