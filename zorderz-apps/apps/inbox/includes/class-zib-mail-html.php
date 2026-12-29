<?php
/**
 * ZIB_Mail_Html - an app's own laid-out email, cleaned to a strict allow-list before it may leave a person's mailbox.
 *
 * The Document desk sends a customer an estimate or an invoice with its own layout and ONE link: the button that opens
 * that document's page on this site. clean() is what goes out; nothing else an app hands over is trusted.
 *
 *   tags        TAGS only. A script or a style sheet (DROP) goes with its content; every other tag (img, iframe, form,
 *               input, svg, object, link, base, ...) goes and its words stay, escaped. Comments go.
 *   attributes  style on every kept tag, unless it could load, link or run something, or cover the email (STYLE_BAD, or
 *               any of \ { } < > @, or a CSS comment): then the whole style goes. TABLE_ATTRS on table parts, plain
 *               values only. href on <a> only when it is exactly the customer's page for one document on this site
 *               (href()), and only on the first such <a>: any other link keeps its words and loses its tag. Nothing else:
 *               no on* handler, class or id.
 *   the body    <body>'s own style (the email's background and margin), if allowed, rides on a <div> in its place.
 *
 * A real parser reads the HTML (DOMDocument: no network, any charset the HTML names ignored, no DTD), so entities, upper
 * case and broken nesting are read the way a mail program reads them. The answer is written out from the tree with every
 * text and value escaped, so nothing the parser did not see as an allowed tag can come back as one. Cleaning well-formed
 * HTML a second time changes nothing. Without the DOM extension the answer is '' and the plain words go instead.
 *
 * Pure: it reads nothing but the site's own address (home_url()) and writes nothing.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_Mail_Html {

	const TAGS = array( 'div', 'p', 'span', 'br', 'hr', 'strong', 'b', 'em', 'i', 'u', 'small', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'h1', 'h2', 'h3', 'h4', 'a' );

	/** These go with their content, so no style sheet or script ever turns up as words in the email. */
	const DROP = array( 'script', 'style', 'head', 'title', 'template', 'xml' );

	const TABLE_TAGS  = array( 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th' );
	const TABLE_ATTRS = array( 'align', 'valign', 'width', 'height', 'colspan', 'rowspan', 'role', 'cellpadding', 'cellspacing', 'border' );

	/**
	 * A style holding any of these (read lower-case, without its spaces) is dropped whole: every way a style can load,
	 * link or run something, as bare words, so no spelling around a colon or an @ gets past; and a position that can lay
	 * text over the whole email. A laid-out document needs none of them.
	 */
	const STYLE_BAD = array( 'expression', 'url(', 'javascript:', 'vbscript:', 'import', 'behavior', 'behaviour', 'binding', 'progid', 'alphaimageloader', '-o-link', 'image(', 'image-set(', 'image-rect(', 'cross-fade(', 'element(', 'paint(', 'src(', 'position:fixed', 'position:absolute' );

	/** libxml's "ignore any charset the document names" (XML_PARSE_IGNORE_ENC), which PHP has no name for. */
	const IGNORE_ENC = 2097152;

	/** libxml stops nesting at 256 levels; nothing deeper is written out either. */
	const MAX_DEPTH = 256;

	/**
	 * The email's HTML as it may go out, or '' when there is nothing to send.
	 *
	 * @param string[] $paths the customer pages its one link may open: /<path>/<43-character token>/ on this site
	 */
	public static function clean( string $html, array $paths ): string {
		if ( '' === trim( $html ) || ! class_exists( 'DOMDocument' ) ) {
			return '';
		}
		// Bytes that are not UTF-8 become "?", control characters go (one can hide "javascript:" from a check) and every
		// character past ASCII becomes a numeric reference, so the text reads the same whatever charset a tag in it names.
		$html = (string) mb_convert_encoding( $html, 'UTF-8', 'UTF-8' );
		$html = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $html );
		$html = (string) mb_encode_numericentity( $html, array( 0x80, 0x10FFFF, 0, 0x1FFFFF ), 'UTF-8' );
		// A fragment is read inside a <body> of its own: the parser would otherwise wrap its first words in a <p>.
		$lead = false === stripos( $html, '<body' ) ? '<body>' : '';
		$prev = libxml_use_internal_errors( true );
		$doc  = new DOMDocument();
		$ok   = $doc->loadHTML( '<?xml encoding="UTF-8"?>' . $lead . $html, LIBXML_NONET | self::IGNORE_ENC );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$body = $ok ? $doc->getElementsByTagName( 'body' )->item( 0 ) : null;
		if ( ! $body instanceof DOMElement ) {
			return '';
		}
		$linked = false;
		$out    = self::walk( $body, self::host(), $paths, 0, $linked );
		$frame  = self::style( (string) $body->getAttribute( 'style' ) );
		return '' !== $frame ? '<div style="' . self::esc( $frame ) . '">' . $out . '</div>' : $out;
	}

	/** Does this cleaned HTML leave any words to read? */
	public static function readable( string $clean ): bool {
		if ( '' === $clean ) {
			return false;
		}
		$text = html_entity_decode( strip_tags( $clean ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return '' !== (string) preg_replace( '/[\s\x{00A0}\x{200B}]+/u', '', $text );
	}

	/** The one host an email may link to: this site's own, or '' when the site's address has none. */
	public static function host(): string {
		$home = function_exists( 'home_url' ) ? (string) home_url() : '';
		$host = function_exists( 'wp_parse_url' ) ? wp_parse_url( $home, PHP_URL_HOST ) : parse_url( $home, PHP_URL_HOST );
		$host = is_string( $host ) ? strtolower( $host ) : '';
		return preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host ) ? $host : '';
	}

	/**
	 * A link's address as it may go out, or '' unless it is exactly the customer's page for one document on this site:
	 * https://, this site's host (and the sub-folder WordPress is in, if any), one of $paths, the page token's 43 characters and at most one "/". Any other path on this
	 * host is refused too, so the email's one link can only be the button. The scheme and the host are read in any case,
	 * as a browser reads them; the path exactly as the page spells it. No user name, port, query, fragment or space.
	 */
	public static function href( string $url, string $host, array $paths ): string {
		$url  = trim( $url, " \t\n\r\f" );
		$home = function_exists( 'home_url' ) ? rtrim( (string) parse_url( (string) home_url( '/' ), PHP_URL_PATH ), '/' ) : ''; // the sub-folder WordPress is in, if any
		if ( '' === $host || ! preg_match( '#^https://([^/?\#]*)((?-i:' . preg_quote( $home, '#' ) . ')/([a-z]+)/[A-Za-z0-9_-]{43}/?)$#iD', $url, $m ) || ! in_array( $m[3], $paths, true ) ) {
			return '';
		}
		return strtolower( $m[1] ) === $host ? 'https://' . $host . $m[2] : '';
	}

	/** An inline style as it may go out, or '' when it could load, run or cover something. */
	public static function style( string $css ): string {
		$css = trim( $css );
		// A CSS escape or a comment can spell any word; a brace ends the declarations and starts a rule.
		if ( '' === $css || false !== strpbrk( $css, '\\{}<>@' ) || false !== strpos( $css, '/*' ) || false !== strpos( $css, '*/' ) ) {
			return '';
		}
		// "!important" is the one ordinary word that holds "import".
		$flat = str_replace( '!important', '!', strtolower( (string) preg_replace( '/[\s\x00-\x1F\x7F]+/', '', $css ) ) );
		foreach ( self::STYLE_BAD as $bad ) {
			if ( false !== strpos( $flat, $bad ) ) {
				return '';
			}
		}
		return $css;
	}

	/** Text and attribute values, escaped from what the parser decoded. */
	private static function esc( string $s ): string {
		return htmlspecialchars( $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * One node's children, written out by the allow-list. $linked: whether the email's one link has been written already
	 * (an element's own attributes are read before its children, so the link kept is the first in reading order).
	 */
	private static function walk( DOMNode $node, string $host, array $paths, int $depth, bool &$linked ): string {
		$out = '';
		foreach ( $node->childNodes as $c ) {
			if ( XML_TEXT_NODE === $c->nodeType || XML_CDATA_SECTION_NODE === $c->nodeType ) {
				$out .= self::esc( (string) $c->nodeValue );
				continue;
			}
			if ( XML_ELEMENT_NODE !== $c->nodeType ) {
				continue; // comments (a mail program's conditional ones too) and processing instructions
			}
			$tag = strtolower( (string) $c->nodeName );
			if ( in_array( $tag, self::DROP, true ) || $depth > self::MAX_DEPTH ) {
				continue;
			}
			if ( ! in_array( $tag, self::TAGS, true ) ) {
				$out .= self::walk( $c, $host, $paths, $depth + 1, $linked );
				continue;
			}
			$attrs = '';
			$link  = false;
			foreach ( $c->attributes as $a ) {
				$name = strtolower( (string) $a->nodeName );
				$val  = (string) $a->nodeValue;
				if ( 'style' === $name ) {
					$val = self::style( $val );
				} elseif ( 'href' === $name && 'a' === $tag ) {
					$val  = $linked ? '' : self::href( $val, $host, $paths );
					$link = '' !== $val;
				} elseif ( in_array( $tag, self::TABLE_TAGS, true ) && in_array( $name, self::TABLE_ATTRS, true ) ) {
					$val = preg_match( '/^[A-Za-z0-9%. _-]{1,64}$/D', $val ) ? $val : '';
				} else {
					continue;
				}
				if ( '' !== $val ) {
					$attrs .= ' ' . $name . '="' . self::esc( $val ) . '"';
				}
			}
			if ( 'a' === $tag && ! $link ) {
				$out .= self::walk( $c, $host, $paths, $depth + 1, $linked ); // any link but the one button: its words stay
				continue;
			}
			if ( $link ) {
				$linked = true;
			}
			$out .= ( 'br' === $tag || 'hr' === $tag )
				? '<' . $tag . $attrs . '>'
				: '<' . $tag . $attrs . '>' . self::walk( $c, $host, $paths, $depth + 1, $linked ) . '</' . $tag . '>';
		}
		return $out;
	}
}
