<?php
/**
 * The site's list of names for a unit test: whose names ZDZ_Private and ZDZ_Plain_Words know, without a customer table.
 *
 *   zdz_test_people( array( 'Jordan Example', 'Thornberry Group' ), array( 'Alex Example' ) );   customers, and the team
 *   zdz_test_people( array() );       the list is there and empty: the site knows nobody yet
 *   zdz_test_people( null );          the customer table could not be read
 *   zdz_test_people_forget();         afterwards: the list is read anew
 */

foreach ( array( 'class-zdz-sealed.php', 'class-zdz-private.php', 'class-zdz-plain-words.php', 'class-zdz-plain-letter.php' ) as $zdz_people_file ) {
	require_once dirname( __DIR__, 3 ) . '/zorderz/inc/' . $zdz_people_file;
}

function zdz_test_people( ?array $customers, array $team = array() ): void {
	$put = static function ( array $names ) use ( $customers ): array {
		$idx = array( 'ledger' => array(), 'other' => array(), 'surname' => array(), 'team' => array(), 'first' => array(), 'sig' => 'test' );
		foreach ( (array) $customers as $n => $name ) {
			$k                   = ZDZ_Private::norm( $name );
			$idx['ledger'][ $k ] = 7001 + $n;
			$w                   = explode( ' ', $k );
			if ( count( $w ) >= 2 && count( $w ) <= 3 && ! array_intersect( $w, self::BUSINESS ) ) {
				$idx['surname'][ end( $w ) ] = true;
			}
		}
		foreach ( $names as $name ) {
			$k = ZDZ_Private::norm( $name );
			foreach ( array_merge( array( $k ), explode( ' ', $k ) ) as $w ) {
				$idx['team'][ $w ] = true;
			}
		}
		$idx['first'] = self::first_names( $idx );
		if ( null === $customers ) {
			$idx['unread'] = true;
		}
		return $idx;
	};
	$coder = ZDZ_Private::for( 'llm' );
	$coder->forget();
	$idx = Closure::bind( $put, null, ZDZ_Private::class )( $team );
	Closure::bind( static function () use ( $coder, $idx ) { $coder->memo_idx = $idx; }, null, ZDZ_Private::class )();
	ZDZ_Plain_Words::forget();
}

function zdz_test_people_forget(): void {
	ZDZ_Private::for( 'llm' )->forget();
	ZDZ_Plain_Words::forget();
}
