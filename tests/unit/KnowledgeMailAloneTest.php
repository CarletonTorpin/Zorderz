<?php
/**
 * Knowledge, Email-In, while Messages is off or just being updated: an answer to a direct message is private, so it is never
 * filed as a document for the team. It waits; after a day the person who wrote it is told. And a file is shown in the browser
 * only when it cannot run anything there, whatever its sender's mail program calls it.
 *
 * In a PHP of its own, because the other tests load Messages.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class KnowledgeMailAloneTest extends TestCase {

	private static function run_php( string $code ): string {
		$dir  = dirname( __DIR__, 2 );
		$head = 'define( "ABSPATH", "/" ); $GLOBALS["mails"] = array();'
			. 'function __( $t ) { return $t; } function sanitize_text_field( $t ) { return trim( (string) $t ); } function sanitize_email( $e ) { return preg_replace( "/[^A-Za-z0-9.@_+-]/", "", (string) $e ); }'
			. 'function is_email( $e ) { return false !== strpos( (string) $e, "@" ); } function user_can() { return true; } function get_user_meta() { return ""; }'
			. 'function get_user_by( $by, $e ) { return "alex@example.com" === $e ? (object) array( "ID" => 7, "roles" => array( "administrator" ), "user_email" => $e, "display_name" => "Alex" ) : false; }'
			. 'function wp_mail( $to, $s, $m ) { $GLOBALS["mails"][] = array( $to, $s, $m ); return true; }'
			. 'require ' . var_export( $dir . '/zorderz-apps/apps/knowledge/includes/class-zkv-email-ingest.php', true ) . ';';
		$file = tempnam( sys_get_temp_dir(), 'zkv' );
		file_put_contents( $file, '<?php ' . $head . $code );
		$out = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $file ) . ' 2>&1' ); // sentinel:allow a test's own temporary script
		unlink( $file );
		return $out;
	}

	public function test_an_answer_to_a_message_is_never_a_document(): void {
		$out = self::run_php( <<<'CODE'
$letter = static function ( $more ) { return $more + array( 'id' => 'L1', 'subject' => 'Re: New message', 'from' => array( 'emailAddress' => array( 'address' => 'alex@example.com' ) ), 'body' => array( 'contentType' => 'text', 'content' => 'Yes, at nine.' ) ); };
$to     = array( 'toRecipients' => array( array( 'emailAddress' => array( 'address' => 'documents+DM-21-2-3.damaged@example.com' ) ) ) );
$mark   = array( 'body' => array( 'contentType' => 'html', 'content' => 'Yes.<br>[[zim-dm:21-2-' ) );
$out    = array( ZKV_Email_Ingest::ingest( $letter( $to ) )['status'], ZKV_Email_Ingest::ingest( $letter( $mark ) )['status'], count( $GLOBALS['mails'] ) );
$out[]  = ZKV_Email_Ingest::ingest( $letter( $to ), true, true )['status'];
$out[]  = array_column( $GLOBALS['mails'], 1 );
ZKV_Email_Ingest::ingest( array( 'subject' => 'Fwd: New message' ) + $letter( $mark ), true, true );                                             // a rule passes our own email on
ZKV_Email_Ingest::ingest( array( 'from' => array( 'emailAddress' => array( 'address' => 'nobody@example.org' ) ) ) + $letter( $to ), true, true ); // a stranger
$out[]  = count( $GLOBALS['mails'] );
echo json_encode( $out );
CODE
		);
		$this->assertSame( '["later","later",0,"messaging_failed",["Your answer to a message was not delivered"],1]', $out );
	}

	public function test_what_a_file_is_its_name_says(): void {
		$out = self::run_php( 'echo json_encode( array_map( array( "ZKV_Email_Ingest", "mime_of" ), array( "Offer.PDF", "page.html", "x.svg", "notes.txt", "IMG.JPEG", "README", "a.b.csv", ".pdf" ) ) );' );
		$this->assertSame( array( 'application/pdf', '', '', 'text/plain', 'image/jpeg', '', 'text/csv', 'application/pdf' ), json_decode( $out, true ), $out );
	}

	public function test_every_road_that_hands_out_a_file_asks_what_may_be_shown(): void {
		$dir = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/knowledge/';
		$n   = 0;
		foreach ( array( 'app.php', 'includes/class-zkv-dashboard.php', 'includes/class-zkv-viewer.php', 'includes/class-zkv-ext-links.php' ) as $f ) {
			preg_match_all( '/header\(\s*\'Content-Disposition: ([^\n]+)/', (string) file_get_contents( $dir . $f ), $m );
			foreach ( $m[1] as $line ) {
				$n++;
				$this->assertStringStartsNotWith( 'inline', $line, "$f hands out a file to be shown whatever it is" );
			}
		}
		$this->assertGreaterThan( 2, $n );
	}
}
