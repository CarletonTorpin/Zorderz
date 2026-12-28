<?php
/**
 * Zorderz Prep — the site's coder, as the reader of job notes uses it.
 *
 * ZDZ_Private replaces what it knows as a customer's detail with a code (⟦c:…⟧ a customer on the books, ⟦e:…⟧ a sealed
 * name, street, phone or e-mail) and cuts entry codes out ("[gate code sealed]"). The shared Ai router codes every part
 * it sends this way, twice: the second pass keeps the codes made and looks once more. What Prep decides about a line
 * (ZPREP_Reader_Cover, ZPREP_Reader_Guard) it decides on text coded the same way, so what is checked is what goes out.
 *
 * Also here: patterns that cannot fail open. One that breaks (a line too long for the engine, bytes that are not text)
 * throws, and the caller then holds the line back.
 *
 * Pure apart from the coder itself.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Reader_Codes {

	/** A code or a cut marker in coded text. */
	const TOKEN_RE = '/(⟦[ce]:[A-Za-z0-9_\-]*⟧|\[[a-z]+ code sealed\])/u';

	/** @var callable|null returns the coder to use instead of the site's (the suites). */
	public static $source = null;

	/**
	 * The site's coder, or null when it cannot be had. With no coder nothing may be sent: the plain words never go in
	 * its place.
	 *
	 * @return object|null
	 */
	public static function coder() {
		try {
			if ( null !== self::$source ) {
				$c = call_user_func( self::$source );
				return is_object( $c ) ? $c : null;
			}
			if ( ! class_exists( 'ZDZ_Private' ) || ! method_exists( 'ZDZ_Private', 'for' ) ) {
				return null;
			}
			$c = ZDZ_Private::for( 'llm' );
			return is_object( $c ) ? $c : null;
		} catch ( Throwable $e ) {
			return null;
		}
	}

	/** $t coded the way the router codes a part. The second pass is not idle: a cut code's own words can make it take a number further on. */
	public static function code( $coder, string $t, array $o = array() ): string {
		if ( '' === $t ) {
			return '';
		}
		return (string) $coder->encode( (string) $coder->encode( $t, null, false, null, $o ), null, true, null, $o );
	}

	/** Coded text with every code reduced to its kind, so two codings of the same words can be compared. */
	public static function norm( string $coded ): string {
		return (string) preg_replace( '/⟦([ce]):[A-Za-z0-9_\-]*⟧/u', '⟦$1⟧', $coded );
	}

	/** Does a line of coded text carry a size: a number, a code or a cut marker on each side of an "x"? */
	public static function has_size( string $coded_line ): bool {
		return (bool) preg_match( '/(?:\d|⟧|\])\s*(?:["”″\']{1,2}|in\b\.?|inch(?:es)?\b|ft\b\.?|feet\b)?\s*(?:[WwHhLl]\b)?\s*(?:[x×X]|by)\s*(?:\d|⟦|\[)/u', $coded_line )
			|| (bool) preg_match( '/(?:⟧|\])\s*(?:["”″\']{1,2}|in\b\.?|ft\b\.?)?\s*(?:wide|tall|long|high)\b/iu', $coded_line );   // "<hidden> wide, 30 tall"
	}

	/** Text that is valid UTF-8: a paste cut inside a character would stop the coder, and with it every road. */
	public static function utf8( string $t ): string {
		if ( '' === $t || 1 === @preg_match( '//u', $t ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- broken bytes are what this asks about
			return $t;
		}
		if ( function_exists( 'mb_scrub' ) ) {
			return (string) mb_scrub( $t, 'UTF-8' );
		}
		return (string) preg_replace( '/[\x80-\xFF]/', '', $t );
	}

	/**
	 * $line as the coder codes it, laid back over the line: a list of { run: words left as written } and { gap: what was
	 * sealed, toks: its codes }. [] when it seals nothing; null when its answer cannot be laid over the line. Every run is,
	 * letter for letter, what the coder left as written.
	 */
	public static function lay_over( $coder, string $line ): ?array {
		$pieces = preg_split( self::TOKEN_RE, self::code( $coder, $line ), -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $pieces ) ) {
			throw new RuntimeException( 'pattern' );
		}
		$n = count( $pieces );
		if ( $n < 3 ) {
			return array();
		}
		$run0 = (string) $pieces[0];
		if ( '' !== $run0 && 0 !== strpos( $line, $run0 ) ) {
			return null;
		}
		$out  = array( array( 'run' => $run0 ) );
		$pos  = strlen( $run0 );
		$toks = array();
		for ( $i = 2; $i < $n; $i += 2 ) {
			$toks[] = (string) $pieces[ $i - 1 ];
			$run    = (string) $pieces[ $i ];
			if ( $i === $n - 1 ) {
				$f = strlen( $line ) - strlen( $run );   // the last run ends the line
				if ( $f < $pos || substr( $line, $f ) !== $run ) {
					return null;
				}
			} elseif ( '' === $run ) {
				continue;                                // two codes side by side: one detail
			} else {
				$f = strpos( $line, $run, $pos );
				if ( false === $f ) {
					return null;
				}
			}
			$gap = substr( $line, $pos, $f - $pos );
			if ( '' === trim( $gap ) ) {
				return null;
			}
			$out[] = array( 'gap' => $gap, 'toks' => $toks );
			$out[] = array( 'run' => $run );
			$toks  = array();
			$pos   = $f + strlen( $run );
		}
		return $out;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * Patterns that cannot fail open
	 * ────────────────────────────────────────────────────────────────── */

	/** preg_match() that throws when the pattern breaks. */
	public static function rx( string $re, string $s, &$m = null, int $flags = 0 ): int {
		$r = preg_match( $re, $s, $m, $flags );
		if ( false === $r ) {
			throw new RuntimeException( 'pattern' );
		}
		return (int) $r;
	}

	/** preg_match_all() that throws when the pattern breaks. */
	public static function rxa( string $re, string $s, &$m = null, int $flags = PREG_PATTERN_ORDER ): int {
		$r = preg_match_all( $re, $s, $m, $flags );
		if ( false === $r || null === $r ) {
			throw new RuntimeException( 'pattern' );
		}
		return (int) $r;
	}

	/** preg_replace(), or preg_replace_callback() with a closure, that throws when the pattern breaks. */
	public static function rxr( string $re, $with, string $s ): string {
		$r = $with instanceof Closure ? preg_replace_callback( $re, $with, $s ) : preg_replace( $re, (string) $with, $s );
		if ( ! is_string( $r ) ) {
			throw new RuntimeException( 'pattern' );
		}
		return $r;
	}
}
