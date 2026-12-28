<?php
/**
 * What another system answered never goes into the site's log as it stands: a billing or CRM answer holds customers'
 * names. The log gets a status, a size or an error's number.
 *
 * Run: php tests/unit/test-log-holds-no-answers.php
 */

$root  = dirname( __DIR__, 2 );
$bad   = 0;
$calls = 0;
foreach ( array( 'zorderz/inc', 'zorderz-apps' ) as $dir ) {
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$root/$dir", FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		if ( 'php' !== $file->getExtension() ) { continue; }
		$code = (string) file_get_contents( $file->getPathname() );
		if ( false === strpos( $code, 'error_log' ) ) { continue; }
		$tokens = token_get_all( $code );
		foreach ( $tokens as $i => $t ) {
			if ( ! is_array( $t ) || T_STRING !== $t[0] || 'error_log' !== $t[1] ) { continue; }
			$calls++;
			$depth = 0;
			$text  = '';
			for ( $j = $i + 1; isset( $tokens[ $j ] ); $j++ ) {
				$one   = is_array( $tokens[ $j ] ) ? $tokens[ $j ][1] : $tokens[ $j ];
				$text .= $one;
				if ( '(' === $tokens[ $j ] ) { $depth++; }
				if ( ')' === $tokens[ $j ] && 0 === --$depth ) { break; }
			}
			// strlen( … ) of an answer is its size; anything else that takes its text is not.
			$text = (string) preg_replace( '/strlen\(\s*(?:\([^)]*\)\s*)?[^()]*(?:\([^()]*\))?[^()]*\)/', '0', $text );
			if ( preg_match( '/\$body(?:_json)?\b|\$raw\b|wp_remote_retrieve_body|(?:json_encode|print_r)\(\s*\$(?:created|resp|response|result|answer|data|payload)\b/', $text ) ) {
				$bad++;
				printf( "FAIL %s:%d puts an answer in the log: %s\n", substr( $file->getPathname(), strlen( $root ) + 1 ), $t[2], substr( trim( (string) preg_replace( '/\s+/', ' ', $text ) ), 0, 140 ) );
			}
		}
	}
}
if ( $calls < 200 ) {
	$bad++;
	echo "FAIL only $calls log calls were found\n";
}
echo $bad ? "$bad failed\n" : "OK: $calls log calls, none holds an answer\n";
exit( $bad ? 1 : 0 );
