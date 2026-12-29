<?php
/**
 * ZDZ_Access_Words: access codes written in other languages than English. ZDZ_Sealed reads "gate code 4821" in every form
 * people type it; this class adds the usual words of German, French, Spanish, Portuguese, Italian, Dutch, the Nordic
 * languages, and Polish, and the business's own words.
 *
 *   find( $text ): [ [ start, end, kind, code ], ... ] in byte offsets, for ZDZ_Sealed::scan(). A code is found
 *     1. after a thing and a word for code, in either order: "Türcode 4821", "Tor-Code: 4821", "code du portail 12A45",
 *        "clave de la puerta es 4821", "kod do bramy 4821";
 *     2. after the name of a box or lock that is there for a code: "Schlüsselbox 4821", "digicode : B4821";
 *     3. after a word that means a secret by itself: "contraseña 4821", "Passwort: 4821", "código 4821";
 *     4. after one of the business's own words (Zorderz, Gate code key; knowledge.yml access_code_words).
 *   A number that names an amount, a size, or a day behind it is left alone.
 *
 * One list for every site: a customer may write in another language than the business. English words stay with ZDZ_Sealed.
 */
defined( 'ABSPATH' ) || exit;

class ZDZ_Access_Words {

	/** Option: the business's own words, each of which, with a number after it, is an access code. */
	const OPT = 'zdz_sealed_code_words';

	/** Words for "code". */
	const CODE = 'codes?|kode[nr]?|kodes?|kod(?:en|u|em)?|código|codigo|clave|contraseña|contrasena|combinación|combinacion|combinaison|combinação|combinacao|combinazione|kombination|kombinatie|combinatie|senha|codice|passwort|kennwort|kennung|wachtwoord|lösenord|losenord|passord|adgangskode|hasło|haslo|szyfr|mot[ ]de[ ]passe|pin(?:[ \-]?code)?|geheimzahl|zahlencode';

	/** Words that mean a secret with no thing beside them. */
	const SECRET = 'código|codigo|clave|contraseña|contrasena|senha|codice|passwort|kennwort|zahlencode|geheimzahl|wachtwoord|lösenord|passord|adgangskode|hasło|mot[ ]de[ ]passe';

	/** What a code opens, by the kind ZDZ_Sealed files it under. */
	const THINGS = array(
		'gate'    => 'tor|hoftor|gartentor|garagentor|einfahrt|einfahrts|schranke|schranken|portail|portillon|grille|barrière|barriere|portón|porton|verja|reja|cancela|barrera|portão|portao|cancelo|cancello|cancelletto|sbarra|poort|hek|slagboom|grind|bom|port|porten|brama|bramy|furtka|furtki|szlaban|szlabanu',
		'lockbox' => 'schlüsselbox|schluesselbox|schlüsselsafe|schluesselsafe|schlüsselkasten|schluesselkasten|schlüsseltresor|boîte[ ]à[ ]cl(?:és|efs)|boite[ ]a[ ]cl(?:es|efs)|coffre[ ]à[ ]cl(?:és|efs)|caja[ ]de[ ](?:las[ ])?llaves|cofre[ ]de[ ]chaves|caixa[ ]de[ ]chaves|cassetta[ ](?:delle[ ]chiavi|portachiavi)|sleutelkluis(?:je)?|sleutelkastje|nyckelskåp|nyckelbox|nyckelgömma|nøkkelboks|nøgleboks|skrzynk[ai][ ]na[ ]klucze|sejf(?:u)?[ ]na[ ]klucze',
		'alarm'   => 'alarmanlage|alarme|alarma|allarme|larm(?:et)?|alarmu|antifurto|alarm',
		'keypad'  => 'tür|tuer|haustür|haustuer|eingangstür|kellertür|eingang|eingangs|zugang|zugangs|zutritt|zutritts|keller|garage|garagen|porte|entrée|entree|immeuble|hall|interphone|accès|acces|puerta|portal|entrada|acceso|garaje|portero|porta|portone|portaria|prédio|predio|ingresso|accesso|acesso|garagem|deur|voordeur|achterdeur|toegang|toegangs|dörr|dörren|entré|dør|døren|døra|adgang|adgangs|opgang|drzwi|klatki|domofonu|garażu|wejścia',
	);

	/** Boxes and locks that are there for a code: a number right after one is its code. */
	const LOCKS = 'digicode|domofon|zahlenschloss|codeschloss|cijferslot|codeslot|kodelås|kodlås|candado|cadenas[ ]à[ ]code|lucchetto|kłódk[ai]';

	/** The small words between a word for code and the thing it opens ("code du portail", "kod do bramy"). */
	const OF = '(?:(?:de|del|de[ ]la|de[ ]las|de[ ]los|du|des|da|do|das|dos|di|della|delle|dei|pour|para|per|para[ ]la|para[ ]el|por|à|a|al|au|für|fuer|fur|zum|zur|vom|von|am|an|der|die|das|dem|den|van|voor|op|til|til[ ]å|for|för|till|på|od|na|w|le|la|les|el|il|lo|het|the)[ ]+|(?:de[ ]|dell|d|l|all)[\'’][ ]?){0,3}';

	/** The connectors between the words and the code. */
	const IS = '[ \t]*(?:[:=\-,–(]|n[º°]|#)?[ \t]*(?:(?:ist|lautet|heißt|jetzt|nun|est|c\'est|maintenant|es|ahora|será|é|agora|è|adesso|is|nu|är|er|jest|teraz|to)[ \t]*[:=]?[ \t]*){0,2}["\'«„]?';

	/** The code: three digits or more, a letter among them ("12A45", "B4821"), spaces or hyphens between single digits. */
	const NUMBER = '([#*]?(?:[A-Z]?\d(?:[ \-]?\d){2,9}[A-Z]?|\d{1,6}[A-Z]\d{1,6})[#*]?)(?![\p{L}\p{N}]|[.,:\/]\d|[ ]?(?:€|£|\$|%|°|(?:EUR|CHF|GBP|USD|PLN|zł|kr|Kč|mm|cm|km|m|m²|kg|Uhr|h|x|×)(?![\p{L}])))';

	/** Codes in $text: [ [ start, end, kind, code ], ... ] by byte. Nothing when it is not UTF-8. */
	public static function find( string $text ): array {
		if ( ! preg_match( '/\d/', $text ) ) {
			return array();
		}
		$out = array();
		foreach ( self::patterns() as $p ) {
			if ( ! preg_match_all( $p[1], $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $m as $x ) {
				$code = end( $x );
				$out[] = array( $x[0][1], $code[1] + strlen( $code[0] ), $p[0], trim( ltrim( $code[0], '#' ) ) );
			}
		}
		return $out;
	}

	/** The business's own words, from the page and the pack: letters, digits, spaces, and hyphens, 2 to 40 characters. */
	public static function own(): array {
		return self::clean( function_exists( 'get_option' ) ? get_option( self::OPT, array() ) : array() );
	}

	/** The words of $raw this class accepts, lower case, each once. Pure. */
	public static function clean( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $w ) {
			$w = is_string( $w ) ? mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $w ) ), 'UTF-8' ) : '';
			if ( preg_match( '/^\p{L}[\p{L}\p{M}\p{N} .\'\-]{1,39}$/u', $w ) ) {
				$out[ $w ] = true;
			}
		}
		return array_slice( array_map( 'strval', array_keys( $out ) ), 0, 60 );
	}

	/** [ [ kind, pattern ], ... ]; the last group of each pattern is the code. */
	private static function patterns(): array {
		static $made = array();
		$own = self::own();
		$key = md5( implode( '|', $own ) );
		if ( isset( $made[ $key ] ) ) {
			return $made[ $key ];
		}
		$list = array();
		$from = '/(?<![\p{L}\p{N}])';
		$tail = '(?![\p{L}])' . self::IS . self::NUMBER . '/iu';
		// the letters inside a code are capitals, also where the words around it may be written in any case
		$tail = str_replace( self::NUMBER, '(?-i:' . self::NUMBER . ')', $tail );
		foreach ( self::THINGS as $kind => $words ) {
			$list[] = array( $kind, $from . '(?:' . $words . ')s?[ \-]?(?:' . self::CODE . ')' . $tail );
			$list[] = array( $kind, $from . '(?:' . self::CODE . ')[ ]+' . self::OF . '(?:' . $words . ')' . $tail );
		}
		$list[] = array( 'lockbox', $from . '(?:' . self::THINGS['lockbox'] . ')' . $tail );
		$list[] = array( 'keypad', $from . '(?:' . self::LOCKS . ')' . $tail );
		$list[] = array( 'keypad', '/(?<![\p{L}\p{N}\-])(?:' . self::SECRET . ')' . $tail );
		if ( $own ) {
			$list[] = array( 'gate', $from . '(?:' . implode( '|', array_map( static function ( $w ) { return str_replace( ' ', '[ ]+', preg_quote( $w, '/' ) ); }, $own ) ) . ')' . $tail );
		}
		$made = array( $key => $list );
		return $list;
	}
}
