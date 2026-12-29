<?php
/**
 * ZDZ_Plain_Text: a "<" somebody typed stays a "<", and the rest of the note stays as it was typed.
 *
 * WordPress's own cleaning is written out below as it is in wp-includes/formatting.php (the steps that touch a "<"),
 * so that what is tested is the pair of them.
 *
 * Run: php tests/unit/test-plain-text.php
 *
 * @package Zorderz\Tests
 */

define( 'ABSPATH', __DIR__ );

$GLOBALS['hooks'] = array();
function add_filter( $name, $fn, $prio = 10, $args = 1 ) { $GLOBALS['hooks'][ $name ][] = $fn; }
function apply_filters( $name, $v, ...$more ) {
	foreach ( $GLOBALS['hooks'][ $name ] ?? array() as $fn ) {
		$v = $fn( $v, ...$more );
	}
	return $v;
}
function esc_html( $s ) { return htmlspecialchars( $s, ENT_QUOTES, 'UTF-8', false ); }
function wp_clean( $str, bool $lines ) {
	$s = (string) $str;
	if ( false !== strpos( $s, '<' ) ) {
		$s = preg_replace_callback( '%<[^>]*?((?=<)|>|$)%', static function ( $m ) { return false === strpos( $m[0], '>' ) ? esc_html( $m[0] ) : $m[0]; }, $s );
		$s = trim( strip_tags( preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $s ) ) );
		$s = str_replace( "<\n", "&lt;\n", $s );
	}
	$s = trim( $lines ? $s : preg_replace( '/[\r\n\t ]+/', ' ', $s ) );
	for ( $found = false; preg_match( '/%[a-f0-9]{2}/i', $s, $m ); $found = true ) {
		$s = str_replace( $m[0], '', $s );
	}
	return $found ? trim( preg_replace( '/ +/', ' ', $s ) ) : $s;
}
function sanitize_text_field( $s ) { return apply_filters( 'sanitize_text_field', wp_clean( $s, false ), $s ); }
function sanitize_textarea_field( $s ) { return apply_filters( 'sanitize_textarea_field', wp_clean( $s, true ), $s ); }

$fail = 0;
$n    = 0;
function same( $want, $got, string $what ): void {
	global $fail, $n;
	++$n;
	if ( $want !== $got ) {
		++$fail;
		echo "FAIL $what\n  want ", json_encode( $want ), "\n  got  ", json_encode( $got ), "\n";
	}
}

$note = "Gap < 3 in at the top.\n\"Rufus\" & O'Sample are friendly <3";
same( "Gap &lt; 3 in at the top.\n&quot;Rufus&quot; &amp; O&#039;Sample are friendly &lt;3", sanitize_textarea_field( $note ), 'without it, WordPress writes the note as HTML' );

require dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-plain-text.php';

$kept = str_replace( '<3', '< 3', $note );
same( $kept, sanitize_textarea_field( $note ), 'a note is kept as it was typed' );
same( str_replace( "\n", ' ', $kept ), sanitize_text_field( $note ), 'and so is one line' );
same( $kept, sanitize_textarea_field( sanitize_textarea_field( $note ) ), 'cleaned twice, still the same' );
foreach ( array( '<= 24" x 36"' => '< = 24" x 36"', 'Sizes <24, <36' => 'Sizes < 24, < 36', 'x < y' => 'x < y', '😀 <3 é & "z"' => '😀 < 3 é & "z"', '50 < 60 & 7 < 8' => '50 < 60 & 7 < 8',
	'needs <36 in and >20 in' => 'needs < 36 in and >20 in', 'gap <3 in -> call' => 'gap < 3 in -> call', 'a <b>bold</b> <$40 & >"$20"' => 'a bold < $40 & >"$20"', 'under <½ in' => 'under < ½ in' ) as $s => $is ) {
	same( $is, sanitize_text_field( $s ), $s );
	same( $is, trim( strip_tags( $is ) ), $s . ': and nothing of it is lost where tags are taken out once more' );
}
same( 'bold & "x" < 4', sanitize_text_field( '<b>bold</b> & "x" <4' ), 'tags are taken out, as before' );
same( 'x & y', sanitize_text_field( 'x <script>alert(1)</script>& y' ), 'and scripts' );

// "%de" is a code of an address to WordPress, and the beginning of a word to everybody else.
foreach ( array( 'take 50%deposit', '25%each on 2 visits', '100%acrylic shade', '5%  off,  50%FACE value' => '5% off, 50%FACE value', 'see /a%20b and 7%2C or %de' => 'see /ab and 7 or', '10%ad < 5 & "x"' ) as $s => $is ) {
	$s = is_int( $s ) ? $is : $s;
	same( $is, sanitize_text_field( $s ), $s );
	same( $is, sanitize_text_field( $is ), $s . ', once more' );
}
// What is given back never opens a tag in a browser: "<" and then a letter, "/", "!" or "?" is never left.
foreach ( array( '<img src=x onerror=alert(1) "', 'a<b & "c"', "a <\nb & c", '</p & "', '<!-- & "', '<?php & "', 'a << b <', '<', "<\r\nscript & \"", 'x <i <b <4' ) as $s ) {
	foreach ( array( 'sanitize_text_field', 'sanitize_textarea_field' ) as $f ) {
		$got = $f( $s );
		same( 0, preg_match( '/<(?:[a-z\/!?\r\n]|$)/i', $got ), $f . ' of ' . json_encode( $s ) . ' gives ' . json_encode( $got ) );
	}
}
// The letter may only come to stand after the "<" while the text is cleaned: judged at the end, it opens nothing either.
foreach ( array( '<<b>img src=x onerror=alert(1) ', '<%41img src=x onerror=alert(1) ', '<<b></b>script src=//e ', '<<b>/title x', '<<<b>svg onload=1 ', '< %20<%20script x ', "<\0script x", '<<script>x</script>img src=x ', "<\u{200B}img x", 'x <<b>', '<%3Cimg x',
	'<%41img src=x onerror=1>', '< %3Cimg src=x>', '<<img src=x onerror=1>', '<3<script>x</script> y', "<\nimg src=x>", '<="<b', '<3%3Cimg src=x>', '<$<b></b>img src=x>', '3%<b>3C</b>img src=x>', '<3%de%3Cimg src=x>' ) as $s ) {
	foreach ( array( 'sanitize_text_field', 'sanitize_textarea_field' ) as $f ) {
		$got = $f( $s );
		same( 0, preg_match( '/<(?:[^0-9 =<]|$)/', $got ), $f . ' of ' . json_encode( $s ) . ' gives ' . json_encode( $got ) );
		same( 0, preg_match( '/<[\x00\x{200B}]*[a-z\/!?]/iu', $got ), $f . ': nor once a character nobody sees is gone: ' . json_encode( $got ) );
	}
}
same( 'a< b & "c"', sanitize_text_field( 'a<b & "c"' ), 'a letter after it gets a space before it' );

// Text without a "<", text that is no string, and somebody's own "&lt;" are nobody's business here.
same( '&lt;b&gt; & "x"', sanitize_text_field( '&lt;b&gt; & "x"' ), 'an entity somebody typed stays what they typed' );
same( 'plain & "simple"', sanitize_text_field( 'plain & "simple"' ), 'plain text' );
same( '12', sanitize_text_field( 12 ), 'a number' );
same( null, ZDZ_Plain_Text::mark( 'nothing here' ), 'nothing to mark' );

echo $fail ? "$fail of $n failed\n" : "ok, $n checks\n";
exit( $fail ? 1 : 0 );
