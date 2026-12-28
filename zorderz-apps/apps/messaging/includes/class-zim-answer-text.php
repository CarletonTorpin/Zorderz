<?php
/**
 * ZIM_Answer_Text: the words a person wrote in an answer by email, without the email it answers.
 *
 *   read( body, type, original, name ) => { text, missed }
 *
 * NOTHING IS LEFT OUT IN SILENCE. An answer can stand above the quoted email, between its lines, or below it. Where the
 * mail program marks the quoted lines (">", or a <blockquote>), every other line is the person's and goes in. Where it
 * marks none (Outlook), only what stands above can be told apart: 'missed' then says that more was found below, and
 * the person is told (ZIM_Email_Reply).
 *
 * `original` is the email that is answered, as it was sent (ZIM_Notifications::as_emailed()). By it a quoted line is known
 * where no mark says so, and a line that only looks like the beginning of a quoted email stays: "From: 12 Main St",
 * "> 36 inches is too wide". Without it ('') the look alone decides.
 *
 * PURE: no database, no options.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZIM_Answer_Text {

	/** The words before the colon in the lines above a quoted email, as Outlook writes them in some languages. */
	const FROM    = 'From|Von|De|Da|Van|Från|Fra|Od|Lähettäjä|От|Kimden|差出人|发件人|寄件者';
	const SENT    = 'Sent|Gesendet|Envoyé|Enviad[oa](?: el| em)?|Inviato|Verzonden|Skickat|Sendt|Wysłano|Odesláno|Lähetetty|Отправлено|Gönderildi|送信日時|发送时间|寄件日期';
	const DATE    = 'Date|Datum|Fecha|Data|Dato|Päiväys|Дата|Tarih|日付|日期';
	const TO      = 'To|An|À|Para|Aan|Till|Til|Do|Komu|Vastaanottaja|Кому|Kime|宛先|收件人';
	const SUBJECT = 'Subject|Betreff|Objet|Asunto|Assunto|Oggetto|Onderwerp|Ämne|Emne|Temat|Předmět|Aihe|Тема|Konu|件名|主题|主旨';
	const OTHER   = 'Cc|Bcc|Kopie|Kopio|Копия|Bilgi|Reply-To|Importance|Priority|Wichtigkeit|Priorität|Attachments?|Anlagen?';

	/** A date with its year, a time of day, or an email address: what the line above a quoted email names. */
	const WHEN        = '\b\d{1,2}[:.h]\d{2}\b|(?<!\d)(?:19|20)\d{2}(?!\d)|\b\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2}\b';
	const WHEN_OR_WHO = '\S@\S|' . self::WHEN;

	/** The end of that line, "... wrote:", in some languages. */
	const WROTE = '(?:(?:wrote|a écrit|escribió|escreveu|ha scritto|kirjoitti|yazdı|写道|書きました)\s?[:：]|(?:schrieb|schreef|skrev|napisał(?:\(a\)|a)?|napsal(?:\(a\)|a)?|написал(?:\(а\)|а)?|пишет)\b.{0,200}[:：])\s*$';

	/** Lines of our own email, also when a mail program has changed the link in them. */
	const OURS = '/^\s*(?:You have a new message|New message in|Reply to this email|Open in app:|-{5,}|—{3,}|_{5,})/iu';

	/** What programs and mail services put under an email. */
	const FOOTER = '/^\s*(?:Virus-free\b|This e-?mail (?:has been|was) (?:checked|scanned)|CONFIDENTIALITY NOTICE|CAUTION:|EXTERNAL\b|\[?EXT(?:ERNAL)?\]|https?:\/\/\S+\s*$)/i';

	/** A phone's or a mail program's own signature. */
	const SIGNATURE = '/^\s*(?:Sent from (?:my [^:.!?]{2,60}|Outlook(?: for \w+)?|Yahoo Mail.{0,40}|Mail for .{2,30}|AOL.{0,30})|Get Outlook for .{2,40}|Von meine[mr] .{2,40} gesendet|Envoyé (?:de|depuis) (?:mon|ma) .{2,40}|Enviado (?:desde mi|do meu) .{2,40}|Inviato dal? mi[oa]? .{2,40}|Verzonden vanaf mijn .{2,40})\s*$/iu';

	/** @var string the original email in one line, and its lines as keys */
	private $all = '';
	private $own = array();
	private $first = '';
	private $lines = array();

	/**
	 * @param string $body     as the mail service gives it
	 * @param string $type     'html' | 'text'
	 * @param string $original the email that is answered, or ''
	 * @param string $name     the person's name, by which a signature is known
	 * @return array{text:string,missed:bool} missed: words that are not in text were found among the quoted ones
	 */
	public static function read( string $body, string $type, string $original = '', string $name = '' ): array {
		$r        = new self();
		$original = self::without_marks( $original );
		foreach ( preg_split( '/\R/u', $original ) ?: array() as $line ) {
			$line = self::plain( $line );
			if ( '' !== $line ) {
				$r->first         = '' !== $r->first ? $r->first : $line;
				$r->own[ $line ]  = true;
			}
		}
		$r->all   = self::plain( $original );
		$text     = 'html' === $type ? self::from_html( $body ) : mb_scrub( $body, 'UTF-8' );
		$r->lines = preg_split( '/\r\n|\r|\n/', self::without_marks( $text ) );
		return $r->sort( $name );
	}

	/** Without the marks that ZIM_Email_Reply puts into an email. */
	private static function without_marks( string $s ): string {
		return (string) preg_replace( '/\[\[zim-(?:dm:[A-Za-z0-9._\-]+|notice)\]\]/', '', $s );
	}

	/** One line without quote marks and with single blanks, for comparing. */
	private static function plain( string $s ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/^[\s>]+/u', '', $s ) ) );
	}

	/** Is this a line of the email that is answered? A short one only when it is a whole line there: "Yes" is an answer. */
	private function is_quoted( string $line ): bool {
		$p = self::plain( $line );
		return '' !== $p && ( isset( $this->own[ $p ] ) || ( mb_strlen( $p, 'UTF-8' ) >= 12 && false !== strpos( $this->all, $p ) ) );
	}

	private static function has( string $words, string $line ): bool {
		return 1 === preg_match( '/^\s*\*?(?:' . $words . ')\s?[:：]/iu', $line );
	}

	/** The person's lines above the quoted email, and what stands after it began. */
	private function sort( string $name ): array {
		$n     = count( $this->lines );
		$marks = false; // does ">" mean a quoted line here?
		foreach ( $this->lines as $line ) {
			if ( preg_match( '/^\s*>/', $line ) && ( '' === $this->all || $this->is_quoted( $line ) ) ) {
				$marks = true;
				break;
			}
		}
		$above = array();
		$from  = $n;
		for ( $i = 0; $i < $n; $i++ ) {
			$line = $this->lines[ $i ];
			if ( $marks && preg_match( '/^\s*>/', $line ) ) {
				$above = self::without_attribution( $above );
				$from  = $i;
				break;
			}
			$head = $this->head_length( $i );
			if ( $head > 0 && $this->quote_follows( $i + $head ) ) {
				$from = $i;
				break;
			}
			if ( '' !== $this->first && self::plain( $line ) === $this->first ) { // the quoted email, below a head of a kind not known here
				$above = self::without_head( $above );
				$from  = $i;
				break;
			}
			if ( ! preg_match( self::SIGNATURE, $line ) && ! ( ! array_filter( $above, 'trim' ) && preg_match( self::OURS, $line ) && $this->is_quoted( $line ) ) ) {
				$above[] = $line;
			}
		}
		list( $more, $missed ) = $this->rest( $from, $marks, $name );
		$above = self::without_signature( $above, $name );
		$text  = implode( "\n", $above ) . ( $more ? "\n\n" . implode( "\n", $more ) : '' );
		$text  = (string) preg_replace( array( "/[ \t]+\n/", "/\n{3,}/" ), array( "\n", "\n\n" ), $text );
		return array( 'text' => trim( $text ), 'missed' => $missed );
	}

	/**
	 * The lines from the beginning of the quoted email on that are not of it: the person's, when quoted lines are marked.
	 * When they are not, a line that the original does not hold may be the person's or a mail service's: it is not posted,
	 * and said to be missing.
	 *
	 * @return array{0:string[],1:bool}
	 */
	private function rest( int $from, bool $marks, string $name ): array {
		$more   = array();
		$before = ''; // the quoted line in hand: a mail program may cut a long one in two and mark only the first half
		$n      = count( $this->lines );
		for ( $i = $from; $i < $n; $i++ ) {
			$line = $this->lines[ $i ];
			if ( $marks && preg_match( '/^\s*>/', $line ) ) {
				$before = self::plain( $line );
				$more   = self::without_attribution( $more );
				continue;
			}
			$plain = self::plain( $line );
			if ( '' === $plain ) {
				$before = '';
				$more[] = '';
				continue;
			}
			$head = $this->head_length( $i );
			if ( $head > 0 ) {
				$i += $head - 1;
				continue;
			}
			if ( '' !== $before && '' !== $this->all && false !== strpos( $this->all, $before . ' ' . $plain ) ) {
				$before .= ' ' . $plain;
				continue;
			}
			if ( preg_match( self::SIGNATURE, $line ) || preg_match( self::OURS, $line ) || preg_match( self::FOOTER, $line ) || ( ! $marks || mb_strlen( $plain, 'UTF-8' ) >= 12 ) && $this->is_quoted( $line ) ) {
				$before = $marks ? '' : $plain;
				continue;
			}
			$more[] = $line;
		}
		$more = self::without_signature( $more, $name );
		$some = (bool) array_filter( $more, 'trim' );
		return $marks ? array( $some ? $more : array(), false ) : array( array(), $some && '' !== $this->all );
	}

	/** Is what comes from here on the quoted email? Yes when nothing says otherwise: no original, nothing left, or a line of it. */
	private function quote_follows( int $from ): bool {
		if ( '' === $this->all ) {
			return true;
		}
		$rest = array_filter( array_slice( $this->lines, $from ), static function ( $l ) { return '' !== self::plain( $l ); } );
		foreach ( $rest as $line ) {
			if ( $this->is_quoted( $line ) ) {
				return true;
			}
		}
		return ! $rest;
	}

	/** How many lines, from this one on, a mail program put above the quoted email. 0: it does not begin here. */
	private function head_length( int $i ): int {
		$line = $this->lines[ $i ];
		if ( preg_match( '/^\s*-{2,}\s*(?:Original Message|Ursprüngliche Nachricht|Message d.origine|Mensaje original|Mensagem original|Messaggio originale|Oorspronkelijk bericht|Původní zpráva|Alkuperäinen viesti|Исходное сообщение|Orijinal İleti)\s*-{2,}/iu', $line ) ) {
			return 1;
		}
		if ( preg_match( '/^\s*_{5,}\s*$/', $line ) ) { // Outlook's rule, when a head stands below it
			for ( $n = $i + 1; $n < $i + 4 && isset( $this->lines[ $n ] ); $n++ ) {
				if ( '' !== trim( $this->lines[ $n ] ) ) {
					$head = $this->from_block( $n );
					return $head > 0 ? $n - $i + $head : 0;
				}
			}
			return 0;
		}
		$block = $this->from_block( $i );
		return $block > 0 ? $block : $this->attribution( $i );
	}

	/**
	 * "From: ...", with other such lines below it. With an address in the first line one more is enough. Without one it
	 * takes "Sent:" and another, or all of "Date:", "To:", and "Subject:": a person writes "From: 12 Main St / To: 14 Main St".
	 */
	private function from_block( int $i ): int {
		$line = $this->lines[ $i ];
		if ( ! self::has( self::FROM, $line ) ) {
			return 0;
		}
		$address = 1 === preg_match( '/\S@\S/', $line );
		if ( $address && preg_match( '/\S@\S.*\s\*?(?:' . self::SENT . '|' . self::TO . '|' . self::SUBJECT . ')\s?[:：]/iu', $line ) ) {
			return 1;
		}
		$found = array();
		$n     = $i + 1;
		for ( ; $n < $i + 8 && isset( $this->lines[ $n ] ); $n++ ) {
			$kind = '';
			foreach ( array( 'sent' => self::SENT, 'date' => self::DATE, 'to' => self::TO, 'subject' => self::SUBJECT, 'other' => self::OTHER ) as $k => $words ) {
				if ( self::has( $words, $this->lines[ $n ] ) ) {
					$kind = $k;
					break;
				}
			}
			if ( '' === $kind ) {
				break;
			}
			$found[ $kind ] = true;
		}
		$two = isset( $found['sent'] ) && ( isset( $found['to'] ) || isset( $found['subject'] ) );
		return ( $address && $found ) || $two || isset( $found['date'], $found['to'], $found['subject'] ) ? $n - $i : 0;
	}

	/**
	 * "On <date>, <name> <address> wrote:", in one line or cut into two or three by the mail program. In any language it
	 * holds an address in angle brackets and a date or an hour, and ends in a colon. Without the address it takes the words
	 * of a language known here. "On it!" is an answer, and so is "On the invoice the customer wrote:".
	 */
	private function attribution( int $i ): int {
		$text = '';
		for ( $n = $i; $n < $i + 3 && isset( $this->lines[ $n ] ) && '' !== trim( $this->lines[ $n ] ) && ! preg_match( '/^\s*>/', $this->lines[ $n ] ); $n++ ) {
			$text = trim( $text . ' ' . trim( $this->lines[ $n ] ) );
			$long = $n - $i + 1;
			if ( ! preg_match( '/[:：]\s*$/u', $text ) ) {
				continue;
			}
			if ( preg_match( '/<\s?\S+@\S+>/', $text ) && preg_match( '/' . self::WHEN . '/u', $text )
				|| 1 === $long && preg_match( '/^\s*(?:On|Am|Le|El|Em|Il|Op|Den|Dne|W dniu)\s.*\d/iu', $text ) && preg_match( '/' . self::WROTE . '/iu', $text ) && preg_match( '/' . self::WHEN_OR_WHO . '/u', $text ) ) {
				return $long > 1 && $this->attribution( $i + 1 ) > 0 ? 0 : $long; // it begins at the next line: this one is the person's
			}
		}
		return 0;
	}

	/** The line right above quoted ones, "... wrote:", in whatever language: it ends in a colon, and names an address, a time, or that somebody wrote. */
	private static function without_attribution( array $lines ): array {
		$n = count( $lines );
		while ( $n > 0 && '' === trim( $lines[ $n - 1 ] ) ) {
			$n--;
		}
		return $n > 0 && preg_match( '/[:：]\s*$/u', $lines[ $n - 1 ] ) && preg_match( '/' . self::WHEN_OR_WHO . '|' . self::WROTE . '/iu', $lines[ $n - 1 ] )
			? array_slice( $lines, 0, $n - 1 )
			: $lines;
	}

	/** The lines right above our own email that look like a head, three or more "Word: ..." of any language, taken off. */
	private static function without_head( array $lines ): array {
		$n     = count( $lines );
		$heads = 0;
		while ( $n > 0 && ( '' === trim( $lines[ $n - 1 ] ) || preg_match( '/^\s*(?:_{5,}\s*$|\*?[^\s:：][^:：]{0,24}[:：])/u', $lines[ $n - 1 ] ) ) ) {
			$heads += '' === trim( $lines[ $n - 1 ] ) ? 0 : 1;
			$n--;
		}
		return $heads >= 3 ? array_slice( $lines, 0, $n ) : self::without_attribution( $lines );
	}

	/**
	 * A signature below "--" taken off. "-- " with its blank is one by rule. Without the blank, which many programs lose, it
	 * is one when it names the person, or a phone number, an address, or a website; else it is a part of the answer.
	 */
	private static function without_signature( array $lines, string $name ): array {
		foreach ( $lines as $i => $line ) {
			if ( ! preg_match( '/^\s*--\s*$/', $line ) ) {
				continue;
			}
			$block = implode( "\n", array_slice( $lines, $i + 1 ) );
			$names = array_filter( preg_split( '/[\s,.]+/u', $name ) ?: array(), static function ( $w ) { return mb_strlen( $w, 'UTF-8' ) > 1; } );
			if ( '-- ' === $line || '' === trim( $block ) || preg_match( '/\S@\S|www\.|https?:|(?:\d[\s().\-]{0,3}){7,}/i', $block )
				|| ( $names && preg_match( '/(?<!\p{L})(?:' . implode( '|', array_map( static function ( $w ) { return preg_quote( $w, '/' ); }, $names ) ) . ')(?!\p{L})/iu', $block ) ) ) {
				return array_slice( $lines, 0, $i );
			}
		}
		return $lines;
	}

	/**
	 * HTML as the lines the reader sees; those of a <blockquote> begin with ">".
	 *
	 * A line break in the source is a space, except in <pre>. A block begins a line as well as ending one: Gmail and iPhone
	 * Mail put the second line into a <div> right behind the first. A <br> may have attributes. \x02 is the edge of a block:
	 * any number of them side by side is one new line, and a <br> right before one is part of it. \x03 and \x04 are the
	 * beginning and the end of a quote. The marks go in front of the tags; the tags themselves are taken out after.
	 */
	public static function from_html( string $html ): string {
		$text = mb_scrub( $html, 'UTF-8' );
		$text = preg_replace( '/<(style|script|head|title)\b[^>]*>.*?<\/\1>/is', ' ', $text ) ?? $text;
		$text = preg_replace( '/<!--.*?-->/s', ' ', $text ) ?? $text;
		$text = preg_replace_callback( '/<pre\b[^>]*>.*?<\/pre>/is', static function ( $m ) {
			return preg_replace( '/\r\n|\r|\n/', '<br>', $m[0] );
		}, $text ) ?? $text;   // null: too long for this, and its lines run together
		$text = preg_replace( '/[ \t\r\n\f]+/', ' ', str_replace( array( "\x02", "\x03", "\x04" ), '', $text ) );
		$text = preg_replace( '/<(?=br\b)/i', "\n<", $text );
		$text = preg_replace( '/<(?=\/?(?:p|div|tr|li|h[1-6]|blockquote|table|pre|hr)\b)/i', "\x02<", $text );
		$text = preg_replace( array( '/\x02<(?=blockquote\b)/i', '/\x02<(?=\/blockquote\b)/i' ), array( "\x02\x03<", "\x02\x04<" ), $text );
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/[ \t]+/', ' ', $text );
		$text = preg_replace( '/ ?\n? ?\x02[\x02 ]*/', "\n", $text );   // before &nbsp; becomes a space: Outlook's empty line is a block with one in it
		$text = str_replace( array( "\xC2\xA0", "\xE2\x80\x8B", "\xEF\xBB\xBF" ), array( ' ', '', '' ), $text );
		$text = preg_replace( '/[ \t]+/', ' ', $text );
		$text = preg_replace( '/ ?\n ?/', "\n", $text );
		if ( false === strpos( $text, "\x03" ) ) {
			return trim( str_replace( "\x04", '', $text ) );
		}
		$deep = 0;
		$out  = array();
		foreach ( explode( "\n", $text ) as $line ) {
			$deep  = max( 0, $deep + substr_count( $line, "\x03" ) - substr_count( $line, "\x04" ) );
			$line  = trim( str_replace( array( "\x03", "\x04" ), '', $line ) );
			$out[] = $deep > 0 && '' !== $line ? '> ' . $line : $line;
		}
		return trim( implode( "\n", $out ) );
	}
}
