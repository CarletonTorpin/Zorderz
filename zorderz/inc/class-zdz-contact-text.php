<?php
/**
 * ZDZ_Contact_Text: phone numbers and street addresses in running text, written the way countries outside North America
 * write them. ZDZ_Private, ZDZ_Ask_Context::redact(), Charts, and Email all hide a person's details before words leave
 * for a model; each has its own rule for "(555) 010-0142" and "1450 Oak St", and asks this class for the rest.
 *
 *   phones( $text, $fn )     "+49 30 1234567" everywhere. With a business outside North America also "030 1234567",
 *                            "(020) 7946 0000", and the shapes of its own country ("612 345 678"), from
 *                            data/phone-shapes.php. Not the number of an item ("Artikel 0815 4711 300").
 *   addresses( $text, $fn )  by the country of the business and, where their postal codes say one, of its customers (lands()):
 *                            "14 Example Close", "1420, rue Exemple", "C/Ejemplo 14", "BEISPIELWEG 14", "Am Beispiel 14"; and a
 *                            postcode that names a few homes (Great Britain, Ireland, the Netherlands). A name written as one is
 *                            read in every way a country outside North America has, small letters and capitals only in the ways of
 *                            these countries. The words are in data/street-words.php. What is sold or counted stays ("3 Racing Green
 *                            chairs"): ZDZ_Contact_Reader::is_count() knows the business's words.
 *
 * $fn gets the text found and gives what stands there instead. A date, a size, a time, and an amount of money are never a
 * phone. Text that is not UTF-8 comes back as it was: the callers have cleaned it already.
 *
 * DIGITS OF OTHER SCRIPTS ("٠٥٥", "９８７") are read as 0 to 9, here and in ZDZ_Contact_Reader, and $fn gets what stands there
 * (in_plain_digits()).
 */
defined( 'ABSPATH' ) || exit;

class ZDZ_Contact_Text {

	/** Countries that write numbers and addresses the North American way: the callers' own rules read them. */
	const NORTH_AMERICA = array( 'US', 'CA', 'PR', 'VI', 'GU', 'AS', 'MP' );

	/** What follows an amount, a size, or a time: the number before it is no phone, and no house. */
	const UNIT = '(?:€|£|¥|\$|₹|%|°|(?:EUR|GBP|CHF|USD|AUD|NZD|SEK|NOK|DKK|PLN|CZK|HUF|RON|TRY|BRL|MXN|KES|ZAR|INR|JPY|CNY|kr|zł|Kč|Ft|R|RUB|руб|mm|cm|km|m|m²|m2|kg|g|l|h|Uhr|Stk|Stück|stuks|pcs|szt|uds)(?![\p{L}\p{N}]))';

	/** Words that say the number behind them is an item's, in the languages of data/street-words.php. */
	const ITEM = 'artikel|article|art[ií]culo|articolo|artigo|art(?:[ .\-]{0,2}(?:nr|no|n[º°o]))|bestellnummer|bestell-?nr|teile?nummer|teile-?nr|pi[eè]ce|pieza|modell|modelo|modello|mod[eè]le|c[oó]digo|codice';

	/** ... and a paper's or an account's, when it says "number" as well ("Kunden-Nr. 0123456789"). */
	const PAPER = '(?:kunden|rechnungs?|auftrags?|angebots?|konto|client|facture|commande|devis|cliente|factura|pedido|fattura|ordine|fatura|encomenda|klant|factuur|order)[ .\-]{0,2}(?:nr|nummer|no|n[º°o]|num[eé]ro|n[uú]mero|num)';

	/** The next group of digits is a count of something: "0412 345 678 3 lamps". */
	const NO_COUNT = '(?![ ]\d[ ]\p{L})';

	/** A letter that belongs to the word beside it: not one of a script that is written without blanks ("電話は090-1234-5678まで"). */
	const LETTER = '(?![\p{Han}\p{Hiragana}\p{Katakana}ー\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}])\p{L}';

	/** A digit of another script, and the signs that stand between such digits in East Asian text. */
	const OTHER_DIGIT = '(?:(?![0-9])\p{Nd}|[－＋（）])';

	/** A piece of text that is read by itself when a pattern gives up on the whole (in_pieces()). */
	const PIECE = 2000;

	/** @var array|null country => shape */
	private static $shapes = null;

	/** @var array what ways() made for one set of countries and one list of the region's words */
	private static $ways = array();

	/** The business's country, two letters, or ''. */
	public static function country(): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? strtoupper( (string) ZDZ_Business_Profile::country() ) : '';
	}

	/** Does the business write phones and addresses another way than North America does? Not known counts as no. */
	public static function abroad(): bool {
		$c = self::country();
		return '' !== $c && ! in_array( $c, self::NORTH_AMERICA, true );
	}

	/**
	 * The countries whose own ways of writing a street count: the business's (Canada for its French), and those its customers'
	 * postal codes name (none while its own text is read: ZDZ_Contact_Reader::as_own_text()).
	 *
	 * @return string[]
	 */
	public static function lands(): array {
		$c   = self::country();
		$out = 'CA' === $c || self::abroad() ? array( $c ) : array();
		if ( class_exists( 'ZDZ_Contact_Reader' ) ) {
			$out = array_merge( $out, ZDZ_Contact_Reader::customers()['lands'] ?? array() );
		}
		return array_values( array_unique( $out ) );
	}

	/** The country a postal code names by its letters, or ''. */
	public static function land_of( string $code ): string {
		$code = trim( $code );
		foreach ( array( 'CA' => '[a-z]\d[a-z][ \-]?\d[a-z]\d', 'GB' => '(?:' . self::british() . ')\d[a-z\d]?[ ]?\d[abd-hjlnp-uw-z]{2}', 'IE' => '[ac-fhknprtv-y]\d[\dw][ ]?[\dac-fhknprtv-y]{4}', 'NL' => '[1-9]\d{3}[ ]?[a-z]{2}' ) as $land => $re ) {
			if ( preg_match( '/^(?:' . $re . ')$/iD', $code ) ) {
				return $land;
			}
		}
		return '';
	}

	/** The letters a British postal code begins with, as a piece of a pattern. */
	private static function british(): string {
		return str_replace( ' ', '|', self::street_words()['gb_areas'] );
	}

	private static function street_words(): array {
		static $w = null;
		return $w ?? $w = (array) require __DIR__ . '/data/street-words.php';
	}

	/* ------------------------------------------------------------------ digits of other scripts */

	/**
	 * Does $text write numbers in the digits of another script? Then $read( words, $fn ) reads it with 0 to 9 in their places, and
	 * the caller's $fn gets each piece found as it stands in $text. null: it has no such digit, and nothing was read.
	 */
	public static function in_plain_digits( string $text, callable $fn, callable $read ): ?string {
		$bits = self::plain_digits( $text );
		if ( null === $bits ) {
			return null;
		}
		$plain = implode( '', $bits['plain'] );
		for ( $key = 'n'; false !== strpos( $plain, '⟦e:' . $key ); $key .= 'n' );
		$found = array();
		$out   = $read( $plain, static function ( $s ) use ( &$found, $key ) {
			$found[] = (string) $s;
			return '⟦e:' . $key . '-' . ( count( $found ) - 1 ) . '⟧';   // looks like a code, so that no later rule reads it
		} );
		$parts = (array) preg_split( '/⟦e:' . $key . '-(\d+)⟧/', $out, -1, PREG_SPLIT_DELIM_CAPTURE );
		$whole = '';
		foreach ( $parts as $i => $x ) {
			$parts[ $i ] = $i % 2 ? $found[ (int) $x ] : (string) $x;
			$whole      .= $parts[ $i ];
		}
		if ( $whole !== $plain ) {   // (a rule changed more than it found: then nothing of it may go out unread)
			return (string) $fn( $text );
		}
		$out = '';
		foreach ( $parts as $i => $x ) {
			$x    = self::as_written( $bits, strlen( $x ) );
			$out .= $i % 2 ? (string) $fn( $x ) : $x;
		}
		return $out;
	}

	/** $text in pieces, for as_written(): as it stands, and with 0 to 9 for the digits of other scripts; null when it has none. */
	public static function plain_digits( string $text ): ?array {
		if ( ! preg_match( '/[\x80-\xFF]/', $text ) || ! preg_match( '/' . self::OTHER_DIGIT . '/u', $text ) ) {
			return null;
		}
		$bits = preg_split( '/(' . self::OTHER_DIGIT . '+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $bits ) ) {
			return null;
		}
		$plain = $bits;
		for ( $i = 1, $n = count( $bits ); $i < $n; $i += 2 ) {
			$plain[ $i ] = (string) preg_replace_callback( '/./us', static function ( $m ) { return self::digit( $m[0] ); }, $bits[ $i ] );
		}
		return array( 'as_is' => $bits, 'plain' => $plain, 'at' => 0, 'in' => 0 );
	}

	/** The next $long signs of the plain text as the text itself writes them. */
	public static function as_written( array &$bits, int $long ): string {
		$out = '';
		while ( $long > 0 && isset( $bits['plain'][ $bits['at'] ] ) ) {
			$i    = $bits['at'];
			$rest = strlen( $bits['plain'][ $i ] ) - $bits['in'];
			$take = min( $rest, $long );
			if ( $i % 2 ) {
				$out .= 0 === $bits['in'] && $take === $rest ? $bits['as_is'][ $i ] : mb_substr( $bits['as_is'][ $i ], $bits['in'], $take, 'UTF-8' );
			} else {
				$out .= substr( $bits['as_is'][ $i ], $bits['in'], $take );
			}
			$long       -= $take;
			$bits['in'] += $take;
			if ( $take === $rest ) {
				$bits['at']++;
				$bits['in'] = 0;
			}
		}
		return $out;
	}

	/** A sign as it is, or, when it is a digit of another script, the plain one. */
	public static function plain_digit( string $sign ): string {
		static $is = array();
		if ( ! isset( $is[ $sign ] ) ) {
			$is[ $sign ] = 1 === preg_match( '/^\p{Nd}$/Du', $sign ) ? self::digit( $sign ) : $sign;
		}
		return $is[ $sign ];
	}

	/** "٣", "३", "３" as "3". Their blocks of ten begin at a multiple of 16, some six behind one; the mathematical ones follow each other. */
	private static function digit( string $sign ): string {
		static $known = array( '－' => '-', '＋' => '+', '（' => '(', '）' => ')' );
		if ( ! isset( $known[ $sign ] ) ) {
			$n   = (int) mb_ord( $sign, 'UTF-8' );
			$six = ( $n >= 0x0900 && $n < 0x0E00 ) || ( $n >= 0x1940 && $n < 0x1950 ) || ( $n >= 0x11060 && $n < 0x11070 ) || ( $n >= 0x11130 && $n < 0x11140 );
			$known[ $sign ] = (string) ( ( $n >= 0x1D7CE && $n < 0x1D800 ? $n - 0x1D7CE : ( $n & 15 ) - ( $six ? 6 : 0 ) ) % 10 );
		}
		return $known[ $sign ];
	}

	/* ------------------------------------------------------------------ phone numbers */

	/**
	 * $text with $fn( found ) in the place of each phone number (see the head of the file). $none( before, found, behind ): the
	 * words around a "+…" that say it is something else ("Clicks +45 1204 1159").
	 */
	public static function phones( string $text, callable $fn, ?callable $none = null ): string {
		$other = self::in_plain_digits( $text, $fn, static function ( $t, $f ) use ( $none ) { return self::phones( $t, $f, $none ); } );
		if ( null !== $other ) {
			return $other;
		}
		$own = self::abroad();
		// "+", then 8 to 15 digits in groups; a "(0)" in the middle belongs to it
		$text = self::each( '/(?<!' . self::LETTER . ')(?<![\p{N}_+.\-\/])\+\(?\d[\d()]*+(?:' . self::NO_COUNT . '[ .\-\/]?\(?\d++\)?)*+(?!' . self::LETTER . '|[\p{N}_])/u', $text, static function ( $m, $p ) use ( $fn, $none ) {
			list( $s, $at ) = $m[0];
			return $none && $none( self::before( $p, $at ), $s, self::behind( $p, $at + strlen( $s ), 20 ) ) ? $s : self::numbers_in( $s, static function ( $x ) {
				return '+' === $x[0] && self::digits( $x ) >= 8 && self::digits( $x ) <= 16;
			}, $fn );
		}, $fn );
		if ( ! $own ) {
			return $text;
		}
		// "0", then 9 to 13 digits in all
		$text = self::each( '/(?<!' . self::LETTER . ')(?<![\p{N}_+.,\-\/#])\(?0[\d()]*+(?:' . self::NO_COUNT . '[ .\-\/]?\(?\d++\)?)*+(?!' . self::LETTER . '|[\p{N}_\/]|[.,]\d|[ ]?' . self::UNIT . ')/u', $text, static function ( $m, $p ) use ( $fn ) {
			list( $s, $at ) = $m[0];
			return self::of_an_item( self::before( $p, $at, 32 ) ) ? $s : self::numbers_in( $s, static function ( $x ) {
				return preg_match( '/^\(?0/', $x ) && self::digits( $x ) >= 9 && self::digits( $x ) <= 13 && ! self::a_date( $x );
			}, $fn );
		}, $fn );
		if ( null === self::$shapes ) {
			self::$shapes = (array) require __DIR__ . '/data/phone-shapes.php';
		}
		$shape = self::$shapes[ self::country() ] ?? null;
		if ( ! $shape ) {
			return $text;
		}
		return self::each( '/(?<!' . self::LETTER . ')(?<![\p{N}_+.,\-\/#$€£¥])(?<![$€£¥] )\(?\d{1,11}\)?(?:' . self::NO_COUNT . '[ .\-]\d{1,5}){0,5}(?!' . self::LETTER . '|[\p{N}_\/]|[.,]\d|[ ]?' . self::UNIT . ')/u', $text, static function ( $m, $p ) use ( $fn, $shape ) {
			list( $s, $at ) = $m[0];
			return self::of_an_item( self::before( $p, $at, 32 ) ) ? $s : self::numbers_in( $s, static function ( $x ) use ( $shape ) {
				$d = (string) preg_replace( '/\D/', '', $x );
				return in_array( strlen( $d ), $shape[0], true ) && preg_match( '/^(?:' . $shape[1] . ')/', $d ) && ! self::a_date( $x );
			}, $fn );
		}, $fn );
	}

	/** Digits in groups, as one phone number or as several with only a blank between them ("0412 345 678 0412 345 679"). $is: can these be one? */
	private static function numbers_in( string $s, callable $is, callable $fn ): string {
		$g   = (array) preg_split( '/([ ]+)/', $s, -1, PREG_SPLIT_DELIM_CAPTURE );   // the groups, and the blanks between them
		$n   = count( $g );
		$out = '';
		for ( $i = 0; $i < $n; $i++ ) {
			$x    = '';
			$long = '';
			$to   = $i;
			for ( $j = $i; 0 === $i % 2 && $j < $n && $j <= $i + 16; $j += 2 ) {
				$x .= ( $j > $i ? $g[ $j - 1 ] : '' ) . $g[ $j ];
				if ( $is( $x ) ) {
					list( $long, $to ) = array( $x, $j );
					if ( isset( $g[ $j + 2 ] ) && preg_match( '/^(?:\(?0|\+)/', $g[ $j + 2 ] ) && self::digits( implode( '', array_slice( $g, $j + 2, 10 ) ) ) > 8 ) {
						break;   // the next one begins there
					}
				}
			}
			$out .= '' === $long ? $g[ $i ] : (string) $fn( $long );
			$i    = $to;
		}
		return $out;
	}

	/** Do the words right before a number say that it is an item's or a paper's ("Art.-Nr. ", "Réf. ", "Kunden-Nr. ")? */
	public static function of_an_item( string $before ): bool {
		return 1 === preg_match( '/(?<!\p{L})(?:(?:sku|upc|ean|gtin|isbn|r[eé]f(?:[eé]rence|erencia|erentie|erenz)?|' . self::ITEM . ')(?:[ .\-]{0,2}(?:nr|nummer|no|n[º°o]|num[eé]ro|n[uú]mero|num))?|' . self::PAPER . ')[ .:#]{0,3}$/iuD', $before );
	}

	/* ------------------------------------------------------------------ streets */

	/* pieces of the patterns: a word written as a name and any word, the house's number, and what may stand beside it */
	const NAME = '\p{Lu}[\p{L}\p{M}\'’.\-]*';
	const WORD = '\p{L}[\p{L}\p{M}\'’.\-]*';
	const NUM  = '\d{1,5}(?:(?:(?![xX])[a-zA-Z]|[ ][ABC]|[ ][abc](?![ ]+[\p{L}\d]))(?!\p{L}))?(?:[ ]?[\/\-][ ]?(?:\d{1,5}[a-zA-Z]?|[a-zA-Z](?!\p{L})))?';
	const FREE = '(?<!' . self::LETTER . ')(?<![\p{N}:.\/$€£#])(?:(?<!\d )|(?=\d{3}))';   // (a short number right behind another is a time or a size)
	const DONE = '(?![\p{L}\p{N}]|[.,]\d|[ ]?(?!m\.[ ]?\d)' . self::UNIT . '|[ ]?[x×][ ]?\d)';
	const ROOM = '(?i:flat|apt|apartment|unit|app|appt|appartement|bureau|wohnung|whg|etage|étage|piso|planta|int|interno|bloco|bl|lok)';
	const FLAT = '(?:,?[ ]*(?:#|' . self::ROOM . '(?!\p{L})\.?|m\.)[ ]*(?=\d|\p{L}{1,3}(?:-?\d|(?!\p{L})))[\p{L}\p{N}\-]+)?';
	const PLAIN = '(?!(?:' . self::ROOM . '|n[.]?[ ]?[º°o]?|nr|n[uú]m)(?!\p{L})\.?)' . self::WORD;
	const WORDS = self::PLAIN . '(?:[ ]+' . self::PLAIN . '){0,6}';                 // up to a unit, or to "n.º 12"

	/** Small words in front of a street's name or in the middle of it. */
	const LITTLE = 'de del du des da do dos das di della dei dell la las le les los el na van den der von zum zur am im e y the of st ste';

	/** $text with $fn( found ) in the place of each street address (see the head of the file). */
	public static function addresses( string $text, callable $fn ): string {
		$other = self::in_plain_digits( $text, $fn, static function ( $t, $f ) { return self::addresses( $t, $f ); } );
		if ( null !== $other ) {
			return $other;
		}
		$lands = preg_match( '/\d/', $text ) ? self::lands() : array();
		if ( ! $lands ) {
			return $text;
		}
		$w = self::ways( $lands );
		if ( $w['last'] ) {
			$text = self::number_behind( $text, $w, $fn );   // first: "Rua Exemplo 14, Praça do Exemplo, 3"
		}
		return self::postcodes( self::number_in_front( $text, $w, $fn ), $lands, $fn );
	}

	/** Streets whose number stands behind the name. $w: ways(). */
	private static function number_behind( string $text, array $w, callable $fn ): string {
		if ( '' !== $w['front'] ) {
			// the street word before the name, the number last ("Calle Ejemplo, 5", "Rua do Exemplo n.º 12", "ul. Przykładowa 5/7", "c/ejemplo 14")
			$text = self::each( '/(?<![\p{L}\p{N}])(?:' . $w['front'] . ')(?<name>' . self::WORDS . '),?[ ]+(?:(?:n[.]?[ ]?[º°o]?\.?|nr\.?|n[uú]m\.?|č\.p\.|#)[ ]*)?' . self::NUM . self::DONE . self::FLAT . '/iu', $text, static function ( $m, $p ) use ( $fn, $w ) {
				list( $s, $at ) = $m[0];
				$small = '' !== ( $m['fr'][0] ?? '' ) || '' !== ( $m['own'][0] ?? '' ) || self::code_next( self::behind( $p, $at + strlen( $s ), 24 ) );
				if ( '' !== ( $m['fr'][0] ?? '' ) && preg_match( '/\d[a-z]?,?[ ]+$/iD', self::before( $p, $at, 12 ) ) ) {
					return $s;   // its number is in front of it: "14, rue de l'Exemple, 2 lampes"
				}
				return self::name_of( $m['name'][0], $small, $w['none'] ) === strlen( $m['name'][0] ) ? (string) $fn( $s ) : $s;   // not "la calle mide 14 m"
			}, $fn );
		}
		if ( isset( $w['own']['es'] ) ) {   // a street called by a number or a day: "Calle 14 No. 5", "Carrera 7 # 45-12", "Av. 5 de Mayo 14"
			$text = self::each( '/(?<![\p{L}\p{N}])(?:calle|c\/|cl|carrera|cra|kr|av(?:enida|da)?)(?!\p{L})\.?[ ]*\d{1,3}(?:[a-z](?!\p{L}))?(?:[ ]+(?:bis|sur|norte|este|oeste))?(?:[ ]*(?:#|n[º°o.]{1,2}|n[uú]m\.?)[ ]*|[ ]+de[ ]+\p{L}{4,}[ ]+)' . self::NUM . self::DONE . self::FLAT . '/iu', $text, static function ( $m ) use ( $fn ) { return (string) $fn( $m[0][0] ); }, $fn );
		}
		if ( '' !== $w['tail'] ) {
			// one word with the street word at its end, up to three words before it ("Alte Beispielstraße 12a", "BEISPIELWEG 14", "beispielstr.14")
			$text = self::each( '/(?<!\p{L})(?:(?-i:' . self::NAME . ')[ ]+){0,3}(?<word>\p{L}[\p{L}\'’.\-]{2,}(?:' . $w['tail'] . '))(?:(?<=\.)[ ]*|[ ]+)' . self::NUM . self::DONE . self::FLAT . '/iu', $text, static function ( $m ) use ( $fn, $w ) {
				$x = $m['word'][0];
				$k = ZDZ_Contact_Reader::key( $x );
				return self::is_none( $k, $w['none'] ) || ZDZ_Contact_Reader::is_ware( $x ) || ( ! self::is_name( $x ) && ! ( '' !== $w['own_tail'] && preg_match( '/(?:' . $w['own_tail'] . ')$/iuD', $x ) ) ) ? $m[0][0] : (string) $fn( $m[0][0] );
			}, $fn );
		}
		if ( '' !== $w['words'] ) {
			// the street word as a word of its own behind the name ("Alte Straße 5", "neue straße 5"; not "die straße 14 m weiter")
			$hide = static function ( $m ) use ( $fn, $w ) {
				return self::is_none( ZDZ_Contact_Reader::key( (string) strtok( $m[0][0], ' ' ) ), $w['none'] ) ? $m[0][0] : (string) $fn( $m[0][0] );
			};
			$text = self::each( '/(?<!\p{L})(?:' . self::NAME . '[ ]+){1,4}(?i:' . $w['words'] . ')(?:(?<=\.)[ ]*|[ ]+)' . self::NUM . self::DONE . self::FLAT . '/u', $text, $hide, $fn );
			if ( isset( $w['own']['de'] ) ) {
				$text = self::each( '/(?<!\p{L})\p{L}{3,}[ ]+(?:stra(?:ß|ss)e|str\.)(?:(?<=\.)[ ]*|[ ]+)' . self::NUM . self::DONE . self::FLAT . '/iu', $text, $hide, $fn );
			}
		}
		if ( '' !== $w['at'] ) {
			// "Am Beispiel 14", "An der Beispielhalde 3a": as a line or a field of its own, or behind "wohnt"
			$text = self::each( '/(?<!\p{L})(?i:' . $w['at'] . ')[ ]+(?<name>' . self::NAME . '(?:[ ]+' . self::NAME . ')?)[ ]+\d{1,4}(?:[ ]?[a-zA-Z](?!\p{L}))?(?=[ ]*(?:$|[,;\n)⟦]|\.(?:\s|$)|\d{4,5}(?!\d)))/u', $text, static function ( $m, $p ) use ( $fn, $w ) {
				list( $s, $at ) = $m[0];
				$sure = preg_match( ( preg_match( '/^\p{Lu}/u', $s ) ? '/(?:^|[\n,;:|]\s*|' : '/(?:' ) . '\b(?:wohn(?:t|en|haft)|adresse|anschrift|kund(?:e|in)|baustelle|liefer(?:n|ung))\W+)$/iuD', self::before( $p, $at ) );
				$none = array_filter( explode( ' ', $m['name'][0] ), static function ( $x ) use ( $w ) { return self::is_none( ZDZ_Contact_Reader::key( $x ), $w['none'] ); } );
				return $sure && ! $none && ! ZDZ_Contact_Reader::is_ware( $m['name'][0] ) ? (string) $fn( $s ) : $s;   // not "Am Dienstag 14", "Im Regal 3", or "Zur Info 14"
			}, $fn );
		}
		return $text;
	}

	/** Streets whose number stands in front. $w: ways(). */
	private static function number_in_front( string $text, array $w, callable $fn ): string {
		// the number first, the street word last ("14 Example Close", "flat 2 14 example rd")
		if ( '' !== $w['behind'] ) {
			$text = self::each( '/' . self::FREE . '(?:' . self::ROOM . '\.?[ ]?(?:\d{1,4}[a-z]?,?[ ]+)?)?(?<no>' . self::NUM . '),?[ ]+(?<name>(?:(?:' . self::WORD . '|\d+(?:st|nd|rd|th))[ ]+){1,4}?)(?<kind>(?:' . $w['behind'] . ')(?:[ ]+(?:' . $w['behind'] . '))*)(?![\p{L}\p{N}])\.?' . self::FLAT . '/iu', $text, static function ( $m, $p ) use ( $fn, $w ) {
				list( $s, $at ) = $m[0];
				$kind = ZDZ_Contact_Reader::key( (string) preg_replace( '/^.*[ ]/s', '', $m['kind'][0] ) );
				list( $level, $own ) = $w['level'][ $kind ] ?? array( 'words', false );
				return ZDZ_Contact_Reader::is_count( $m['no'][0], trim( $m['name'][0] ), $kind, $level, $own, self::before( $p, $at, 60 ), self::behind( $p, $at + strlen( $s ), 60 ) ) ? $s : (string) $fn( $s );
			}, $fn );
			if ( isset( $w['own']['en'] ) ) {   // a house or a street with "The" for a kind: "14 The Example, Leeds"
				$text = self::each( '/' . self::FREE . '\d{1,3}[a-zA-Z]?,?[ ]+(?:The|THE)[ ]+' . self::NAME . '(?:[ ]+' . self::NAME . ')?(?=[ ]*(?:$|[,;\n)⟦]|\.(?:\s|$)))/u', $text, static function ( $m ) use ( $fn ) {
					return ZDZ_Contact_Reader::is_ware( (string) preg_replace( '/^.*[ ]/s', '', $m[0][0] ) ) ? $m[0][0] : (string) $fn( $m[0][0] );
				}, $fn );
			}
		}
		if ( isset( $w['own']['fr'] ) ) {   // "1450, 5e Avenue", "14 2e rue Ouest"
			$text = self::each( '/' . self::FREE . '\d{1,5}(?:[ ]?[a-zA-Z](?!\p{L}))?,?[ ]+\d{1,3}(?:e|re|er|ère|ème)[ ]+(?:rue|av(?:enue|e|\.)|boul(?:evard|\.)|rang)(?!\p{L})(?:[ ]+(?:ouest|est|nord|sud)(?!\p{L}))?' . self::FLAT . '/iu', $text, static function ( $m ) use ( $fn ) { return (string) $fn( $m[0][0] ); }, $fn );
		}
		if ( '' !== $w['front'] ) {
			// the number first, the street word before the name ("12 bis rue de l'Exemple", "1420, av. Exemple app. 3")
			$text = self::each( '/' . self::FREE . '\d{1,5}(?:[ ]?(?:bis|ter|quater|(?!x)[a-z])(?!\p{L}))?,?[ ]+(?:' . $w['front'] . ')(?<name>' . self::WORDS . ')(?<flat>' . self::FLAT . ')/iu', $text, static function ( $m, $p ) use ( $fn, $w ) {
				list( $s, $at ) = $m[0];
				$small = '' !== ( $m['fr'][0] ?? '' ) || self::code_next( self::behind( $p, $at + strlen( $s ), 24 ) );
				$n     = self::name_of( $m['name'][0], $small, $w['none'] );
				if ( 0 === $n || ZDZ_Contact_Reader::is_ware( $m['name'][0] ) ) {
					return $s;   // "3 rue barrée", "2 place assise"
				}
				$end = $n < strlen( $m['name'][0] ) ? $m['name'][1] - $at + $n : strlen( $s );
				return $fn( substr( $s, 0, $end ) ) . substr( $s, $end );
			}, $fn );
		}
		return $text;
	}

	/** Postcodes that name a handful of homes, or one: Great Britain's and Ireland's also in small letters, but "b12 3lb" is none. */
	private static function postcodes( string $text, array $lands, callable $fn ): string {
		$unit = '(?!\d(?:ft|lb|st|nd|rd|th|pt|yd|gb|tb|ea|xl|hr|pr)(?!\p{L}))';
		foreach ( array_intersect_key( array(
			'GB' => '[A-Z]{1,2}\d[A-Z\d]?[ ]?\d[ABD-HJLNP-UW-Z]{2}|(?![0-9a-f]{6,7}(?![\p{L}\p{N}]))(?i:' . self::british() . ')\d[A-Za-z\d]?[ ]?' . $unit . '\d[ABD-HJLNP-UW-Zabd-hjlnp-uw-z]{2}',   // (not a color: "b0c4de")
			'IE' => '(?:[AC-FHKNPRTV-Y]\d[\dW][ ]?[\dAC-FHKNPRTV-Y]{4}|[ac-fhknprtv-y]\d[\dw][ ]?(?=[a-z]{0,3}\d)(?=\d{0,3}[a-z])[\dac-fhknprtv-y]{4})',
			'NL' => '[1-9]\d{3}[ ]?[A-Z]{2}',
		), array_flip( $lands ) ) as $re ) {
			$text = self::each( '/(?<![\p{L}\p{N}#])(?:' . $re . ')(?![\p{L}\p{N}])/u', $text, static function ( $m ) use ( $fn ) { return (string) $fn( $m[0][0] ); }, $fn );
		}
		return $text;
	}

	/**
	 * The street words that count for these countries, as pieces of a pattern: their own in any letters, those of every other
	 * country only behind or in front of a name written as one, and only for a business outside North America.
	 */
	private static function ways( array $lands ): array {
		$region = class_exists( 'ZDZ_Sealed' ) ? array_values( array_diff( ZDZ_Sealed::street_first_words(), ZDZ_Sealed::STREET_FIRST ) ) : array();
		$abroad = self::abroad();
		$key    = implode( ',', $lands ) . '|' . (int) $abroad . '|' . implode( '|', $region );
		if ( isset( self::$ways[ $key ] ) ) {
			return self::$ways[ $key ];
		}
		$out  = array( 'own' => array(), 'level' => array(), 'none' => array(), 'tail' => array(), 'own_tail' => array(), 'words' => array(), 'at' => array() );
		$kind = array();
		$own  = array( 'fr' => array(), 'own' => array_map( static function ( $x ) { return str_replace( ' ', '[ ]+', preg_quote( $x, '/' ) ); }, $region ), 'as' => array() );
		foreach ( self::street_words() as $lang => $l ) {
			$mine = is_array( $l ) && array_intersect( explode( ' ', $l['lands'] ), $lands );
			if ( ! is_array( $l ) || ( ! $mine && ! $abroad ) ) {
				continue;
			}
			$out['own'] += $mine ? array( $lang => true ) : array();
			foreach ( array( 'behind', 'ending', 'words' ) as $level ) {
				foreach ( isset( $l[ $level ] ) ? explode( ' ', $l[ $level ] ) : array() as $x ) {
					$kind[]             = $x;
					$out['level'][ $x ] = array( $level, (bool) $mine );
				}
			}
			$own[ ! $mine ? 'as' : ( 'fr' === $lang ? 'fr' : 'own' ) ][] = isset( $l['front'] ) ? str_replace( ' ', '|', $l['front'] ) : '(?!)';
			$own['as'][]       = isset( $l['front_as'] ) ? str_replace( ' ', '|', $l['front_as'] ) : '(?!)';
			$out['tail'][]     = $l['tail'] ?? '(?!)';
			$out['own_tail'][] = $mine ? ( $l['tail'] ?? '(?!)' ) : '(?!)';
			$out['words'][]    = $l['last'] ?? '(?!)';
			$out['at'][]       = $mine ? ( $l['at'] ?? '(?!)' ) : '(?!)';
			$out['none']      += isset( $l['none'] ) ? array_fill_keys( explode( ' ', $l['none'] ), true ) : array();
		}
		usort( $kind, static function ( $a, $b ) { return strlen( $b ) <=> strlen( $a ); } );
		$out['behind'] = implode( '|', array_unique( $kind ) );
		foreach ( array( 'tail', 'own_tail', 'words', 'at' ) as $k ) {
			$out[ $k ] = trim( implode( '|', array_diff( $out[ $k ], array( '(?!)' ) ) ), '|' );
		}
		$end          = '(?:(?<=[\/.])|(?![\p{L}\p{N}])\.?)[ ]*';
		$out['front'] = '(?:(?<fr>' . ( $own['fr'] ? implode( '|', $own['fr'] ) : '(?!)' ) . ')|(?<own>' . ( $own['own'] ? implode( '|', $own['own'] ) : '(?!)' ) . ')|(?:' . ( $own['as'] ? implode( '|', $own['as'] ) : '(?!)' ) . '))' . $end;
		$out['last']  = (bool) ( class_exists( 'ZDZ_Maps' ) ? array_intersect( $lands, ZDZ_Maps::NUMBER_LAST ) : array() );
		return self::$ways[ $key ] = $out;
	}

	/** Is a postal code and a town the next thing: ", 20121 Milano"? */
	private static function code_next( string $behind ): bool {
		return 1 === preg_match( '/^,?[ ]*\d{5}[ ]+\p{L}{3}/u', $behind );
	}

	/** Written as a name is: with a capital, also "l'Exemple". */
	private static function is_name( string $x ): bool {
		return 1 === preg_match( '/^(?:(?:[dlDL]|[dDaA]ell|[Aa]ll|[Dd]all)[\'’])?\p{Lu}/u', $x );
	}

	/** An everyday word that is no street's name: one of the list, or "*tag" for "Dienstag". */
	private static function is_none( string $key, array $none ): bool {
		if ( isset( $none[ $key ] ) ) {
			return true;
		}
		foreach ( $none as $x => $yes ) {
			if ( '*' === $x[0] && substr( $key, 1 - strlen( $x ) ) === substr( $x, 1 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * How much of the words behind a street word is its name, in bytes: "Exemple Ouest demain" gives "Exemple Ouest", "mide" nothing.
	 * $small: small letters will do, up to an everyday word.
	 */
	private static function name_of( string $words, bool $small, array $none ): int {
		static $little = null;
		$little = $little ?? array_fill_keys( explode( ' ', self::LITTLE ), true );
		if ( ! preg_match_all( '/[^ ]+/', $words, $m, PREG_OFFSET_CAPTURE ) ) {
			return 0;
		}
		$end = 0;
		$cap = null;
		$n   = 0;
		foreach ( $m[0] as $i => list( $x, $at ) ) {
			$k    = ZDZ_Contact_Reader::key( trim( $x, '.' ) );
			$name = self::is_name( $x );
			$last = ! isset( $m[0][ $i + 1 ] );
			if ( ! $name && isset( $little[ $k ] ) && ! $last ) {
				continue;   // "de la", which counts only with a name behind it
			}
			if ( null === $cap ) {
				if ( ! $name && ( ! $small || strlen( $k ) < 3 || self::is_none( $k, $none ) ) ) {
					return 0;
				}
				$cap = $name;
			} elseif ( ! in_array( $k, $last ? array( 'ouest', 'est', 'nord', 'sud' ) : array( 'ouest', 'nord', 'sud' ), true ) && ( $cap ? ! $name : ( $n > 2 || self::is_none( $k, $none ) ) ) ) {
				break;   // ("est" is "is", too)
			}
			$n++;
			$end = $at + strlen( $x );
		}
		return $end;
	}

	/** Every match of $re as $change( match with places, text ) gives it; a piece that cannot be read goes to $fn. Text that is not UTF-8 as it was. */
	private static function each( string $re, string $text, callable $change, callable $fn ): string {
		return self::in_pieces( $text, static function ( $p ) use ( $re, $change ) {
			$out = preg_replace_callback( $re, static function ( $m ) use ( $change, $p ) {
				return (string) $change( $m, $p );
			}, $p, -1, $n, PREG_OFFSET_CAPTURE );
			return null === $out && PREG_BAD_UTF8_ERROR === preg_last_error() ? $p : $out;
		}, $fn );
	}

	/**
	 * One reading of $text: $read( words ) gives them with their details replaced, or null when a pattern gave up. Then they are
	 * read in pieces, cut at the end of a line where there is one; a piece that cannot be read either goes to $fn whole. A code
	 * that an earlier reading put in (⟦e:…⟧, ZDZ_Private) is never read: its letters and digits can look like a detail.
	 */
	public static function in_pieces( string $text, callable $read, callable $fn ): string {
		$parts = false === strpos( $text, '⟦' ) ? false : preg_split( '/(⟦[ce]:[A-Za-z0-9_\-]*⟧)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( is_array( $parts ) && count( $parts ) > 1 ) {
			foreach ( $parts as $i => $x ) {
				$parts[ $i ] = 0 === $i % 2 && '' !== $x ? self::in_pieces( $x, $read, $fn ) : $x;
			}
			return implode( '', $parts );
		}
		$out = $read( $text );
		if ( is_string( $out ) ) {
			return $out;
		}
		if ( strlen( $text ) <= self::PIECE ) {
			error_log( 'Zorderz: a text of ' . strlen( $text ) . ' bytes could not be read for private details (' . preg_last_error_msg() . '); all of it was hidden' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- an administrator has to be able to see why
			return '' === trim( $text ) ? $text : (string) $fn( $text );
		}
		$out = '';
		for ( $at = 0, $n = strlen( $text ); $at < $n; ) {
			$piece = substr( $text, $at, self::PIECE );
			if ( $at + self::PIECE < $n ) {
				$cut   = max( (int) strrpos( $piece, "\n" ), 0 );
				$cut   = $cut > 0 ? $cut + 1 : self::quiet_place( $piece );
				$piece = substr( $piece, 0, $cut );
			}
			$out .= self::in_pieces( $piece, $read, $fn );
			$at  += strlen( $piece );
		}
		return $out;
	}

	/** Where a line may be cut: behind the last blank with no digit close by, else the last blank, else (Chinese, Thai) a letter with no digit close by. */
	private static function quiet_place( string $s ): int {
		for ( $at = strrpos( $s, ' ' ); false !== $at && $at > 0; $at = strrpos( substr( $s, 0, $at ), ' ' ) ) {
			if ( ! preg_match( '/\d/', substr( $s, max( 0, $at - 40 ), 80 ) ) ) {
				return $at + 1;
			}
		}
		$at = strrpos( $s, ' ' );
		if ( false !== $at && $at > 0 ) {
			return $at + 1;
		}
		for ( $at = strlen( $s ) - 40; $at > 100; $at -= 40 ) {
			if ( ! preg_match( '/[\d@]/', substr( $s, $at - 40, 80 ) ) ) {
				return strlen( self::whole_end( substr( $s, 0, $at ) ) );
			}
		}
		return strlen( self::whole_end( $s ) );
	}

	/** A piece cut out of a text by bytes: the letter cut in half at its end goes. */
	public static function whole_end( string $s ): string {
		for ( $i = strlen( $s ); $i > 0 && 0x80 === ( ord( $s[ $i - 1 ] ) & 0xC0 ); $i-- );
		return $i > 0 && ord( $s[ $i - 1 ] ) >= 0xC0 ? substr( $s, 0, $i - 1 ) : $s;
	}

	/** The $max bytes in front of $at. */
	public static function before( string $p, int $at, int $max = 40 ): string {
		$s = substr( $p, max( 0, $at - $max ), min( $max, $at ) );
		for ( $i = 0, $n = strlen( $s ); $i < $n && 0x80 === ( ord( $s[ $i ] ) & 0xC0 ); $i++ );
		return $i ? substr( $s, $i ) : $s;
	}

	/** The $max bytes from $at on. */
	public static function behind( string $p, int $at, int $max = 60 ): string {
		$s = substr( $p, $at, $max );
		return strlen( $s ) === $max ? self::whole_end( $s ) : $s;
	}

	private static function digits( string $s ): int {
		return strlen( (string) preg_replace( '/\D/', '', $s ) );
	}

	/** "24.12.2026", "2026-12-24", "24 12 26", "20261224". */
	private static function a_date( string $s ): bool {
		$s = trim( $s );
		if ( preg_match( '/^(\d{1,2})[ .\-\/](\d{1,2})[ .\-\/](\d{2}|\d{4})$/', $s, $m ) ) {
			return $m[1] > 0 && $m[2] > 0 && ( ( $m[1] <= 31 && $m[2] <= 12 ) || ( $m[1] <= 12 && $m[2] <= 31 ) );
		}
		return (bool) preg_match( '/^(?:19|20)\d\d[ .\-\/]?(?:0[1-9]|1[0-2])[ .\-\/]?(?:0[1-9]|[12]\d|3[01])$/', $s );
	}
}
