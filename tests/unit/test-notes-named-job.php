<?php
/**
 * A reminder that names a job, said in front of another one (ZNOTE_Remind::save with ZNOTE_Names): a place never outvotes a
 * name. Whatever way a customer is named, the job where the phone is may be offered and is never chosen; words that name
 * nobody leave the reminder there.
 *
 * Stand-alone (its own PHP process). Run: php tests/unit/test-notes-named-job.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/notes-env.php';
if ( ! function_exists( 'zdz_remove_accents_safe' ) ) {
	function zdz_remove_accents_safe( $s ) { return strtr( (string) $s, array( 'Á' => 'A', 'á' => 'a', 'é' => 'e', 'ü' => 'u' ) ); }
}
foreach ( array( 'ask-context', 'private', 'sealed', 'contact-text', 'outside-ai', 'plain-words' ) as $f ) {
	require_once dirname( __DIR__, 2 ) . "/zorderz/inc/class-zdz-$f.php";
}

require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-project-photos.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-notes-anchor.php';

/* ================================================================== the jobs of this person; the phone is at the first */

$JOBS = array(
	21 => array( 'Casey Blake', '21 Maple Street', 'Northtown' ),
	1  => array( 'Alex Rivera', '1001 Example Lane', 'Springfield' ),
	2  => array( 'Robin Wu', '14 Cedar Row', 'Springfield' ),
	3  => array( 'Devin Green', '7 Oak Street', 'Springfield' ),
	4  => array( 'Bob Small', '9 Birch Road', 'Springfield' ),
	5  => array( 'Morgan Park', '33 Elm Road', 'Springfield' ),
	6  => array( 'Sam Holloway', '5 Front Street', 'Springfield' ),
	7  => array( 'Jamie Holloway', '88 Pine Road', 'Springfield' ),
);
NT_Jobs::on();
$holds = static function ( string $words, string $in ): bool { return 1 === preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $words, '/' ) . '(?![\p{L}\p{N}])/iu', $in ); };
$at    = array();
foreach ( $JOBS as $n => $j ) {
	$at[ $n ] = NT_Jobs::add( $n, array( 'label' => $j[1], 'city' => $j[2], 'open' => array( 7 ), 'on' => array( 7 ), 'names' => array( $j[0], explode( ' ', $j[0] )[1] ), 'streets' => array( $j[1], preg_replace( '/^\d+ /', '', $j[1] ) ) ) );
}
// as Jobs answers: part of a name or an address finds one, the whole word makes it sure, and its own three for no words
$jobs_find = static function ( $w, $how = '' ) use ( $JOBS, $at, $holds ) {
	$out = array();
	if ( 'said' === $how ) {   // Jobs' own reading of a whole sentence
		$words = ZJOB_Notes_Anchor::words( $w );
		foreach ( $JOBS as $n => $j ) {
			$x = ZJOB_Notes_Anchor::says( $words, $j[0], $j[1] );
			$out[] = '' !== $x ? array( 'id' => $at[ $n ], 'why' => 'named', 'sure' => false, 'said' => $x ) : null;
		}
		return array_slice( array_values( array_filter( $out ) ), 0, 3 );
	}
	if ( '' !== $how ) {   // 1042 is the estimate of the first
		return '1042' === $w && 'invoice' !== $how ? array( array( 'id' => $at[1], 'why' => 'named', 'sure' => true ) ) : array();
	}
	foreach ( '' === $w ? array( 1, 2, 3 ) : array_keys( $JOBS ) as $n ) {
		list( $name, $street, $town ) = $JOBS[ $n ];
		if ( '' === $w || ( mb_strlen( $w ) > 2 ? false !== mb_stripos( "$name|$street, $town", $w ) : $holds( $w, "$name|$street" ) ) ) {
			$out[] = array( 'id' => $at[ $n ], 'why' => '' === $w ? 'mine' : 'named', 'sure' => '' !== $w && $holds( $w, "$name|$street" ) );
		}
	}
	return array_map( static function ( $c ) use ( $out ) { return array( 'sure' => 1 === count( $out ) && $c['sure'] ) + $c; }, array_slice( $out, 0, 3 ) );
};
NT_Jobs::$find  = $jobs_find;
NT_Jobs::$cands = array( array( 'id' => $at[21], 'why' => 'here', 'sure' => true ) );
$here           = array( 'lat' => '40.11', 'lng' => '-88.2', 'acc' => '8' );

/** What came of a reminder, short: "on 21: words", "none: words" with what is offered, or "ask 21,1: words". */
$said = static function ( string $words, array $more = array() ) use ( $here ): string {
	$r    = ask( 7, 'znote_remind', array( 'words' => $words ) + $more + $here );
	$nums = static function ( array $list ): string { return implode( ',', array_map( static function ( $c ) { return (int) substr( $c['id'], -4 ); }, $list ) ); };
	if ( ! $r->ok ) {
		return 'refused: ' . $r->data;
	}
	if ( ! $r->data['saved'] ) {
		return 'ask ' . $nums( $r->data['choices'] ) . ': ' . $r->data['words'];
	}
	$row = row_of( (int) $r->data['note']['id'] );
	return ( '' !== $row['anchor_id'] ? 'on ' . (int) substr( $row['anchor_id'], -4 ) : 'none ' . $nums( $r->data['ask'] ) ) . ': ' . $row['body'] . ( 'date' === $row['when_kind'] ? ' [' . $row['when_date'] . ']' : '' );
};
$table = static function ( array $rows ) use ( $said ): void {
	foreach ( $rows as $words => $want ) {
		$got = $said( $words );
		check( $want === $got, "\"$words\" => $want", $got );
	}
};

/* ================================================================== nobody goes by that name: offered, never chosen */

$count = static function (): int { return (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM wp_zdz_notes' ); };
$n     = $count();
$table( array(
	'Remind everyone on the Sampleford job to bring gloves'           => 'ask 21,1,2: Bring gloves',
	'Remind everyone at the Li house to bring gloves'                 => 'ask 21,1,2: Bring gloves',             // two letters
	'Remind everyone on the Ávila job to bring gloves'                => 'ask 21,1,2: Bring gloves',             // any alphabet
	'Remind everyone on the 王 job to bring gloves'                    => 'ask 21,1,2: Bring gloves',
	'Remind everyone at محمد to bring gloves'                          => 'ask 21,1,2: Bring gloves',
	'Remind everyone on the Sampleford & Placeholder job to bring gloves' => 'ask 21,1,2: Bring gloves',         // two people
	'Remind everyone at Alex and Sam Sampleford to bring gloves'      => 'ask 1,21: Bring gloves',               // an Alex there is

	'Remind everyone on Sampleford to bring gloves'                   => 'ask 21,1,2: Bring gloves',             // no "job" behind it
	'Remind the team at Sampleford\'s to bring gloves'                => 'ask 21,1,2: Bring gloves',
	'Remind everyone at the Samplefords\' to bring gloves'            => 'ask 21,1,2: Bring gloves',
	'Remind everyone at Sampleford, bring gloves'                     => 'ask 21,1,2: Bring gloves',
	'Remind everyone at Sampleford bring gloves'                      => 'ask 21,1,2: Bring gloves',
	'Remind everyone on the job Sampleford to bring gloves'           => 'ask 21,1,2: Bring gloves',
	'Remind everyone, Sampleford job, bring gloves'                   => 'ask 21,1,2: Bring gloves',
	'Remind everyone at 9 Quarry to bring gloves'                     => 'ask 21,1,2: Bring gloves',             // a number and a word are a street
	'Remind everyone at 1450 Quarry Cedar to bring gloves'            => 'ask 21,1,2: Bring gloves',
	'Remind everyone at the 12B Quarry Road house to bring gloves'    => 'ask 21,1,2: Bring gloves',
	'Remind everyone on the Sampleford install day to bring gloves'   => 'ask 21,1,2: Bring gloves',
	'Remind everyone on the big Sampleford job to bring gloves'       => 'ask 21,1,2: Bring gloves',             // an ordinary word hides no name
	'Remind everyone at the old Sampleford house to bring gloves'     => 'ask 21,1,2: Bring gloves',
	'Remind everyone on the Van Sampleford job to bring gloves'       => 'ask 21,1,2: Bring gloves',
	'Remind everyone on the House job to bring gloves'                => 'ask 21,1,2: Bring gloves',
	'Remind everyone on the Sampleford Property Management job to bring gloves' => 'ask 21,1,2: Bring gloves',
	'Remind me next time I\'m at Sampleford to check the gate'        => 'ask 21,1,2: Check the gate',
	'Remind me next time we go to Sampleford to check the gate'       => 'ask 21,1,2: Check the gate',
	'Remind me next time I drive past Sampleford to check the gate'   => 'ask 21,1,2: Check the gate',
	'Remind me next time I see Mrs. Sampleford to check the gate'     => 'ask 21,1,2: Check the gate',
	'Remind me next time I talk to Mrs. Sampleford to check the gate' => 'ask 21,1,2: Check the gate',
	'Remind me when I see Mrs. Sampleford to check the gate'          => 'ask 21,1,2: Check the gate',
	'REMIND EVERYONE ON THE SAMPLEFORD JOB TO BRING GLOVES'           => 'ask 21,1,2: BRING GLOVES (THE SAMPLEFORD JOB)',
) );
check( $n === $count(), 'none of these was saved' );
$table( array(   // just for them, and on a day: saved on no job, with its name, and the one where the phone is offered
	'Remind me tomorrow to check the gate at the Sampleford job' => 'none 21: Check the gate (the Sampleford job) [' . day( 1 ) . ']',
	'Remind me tomorrow at Sampleford to check the gate'         => 'none 21: Check the gate (Sampleford) [' . day( 1 ) . ']',
	'Remind me tomorrow for Quarry to check the gate'            => 'on 21: Quarry to check the gate [' . day( 1 ) . ']',   // whom it is for is no place
	'Remind me to check the gate at Mrs. Sampleford\'s on Friday' => 'none 21: Check the gate (Mrs. Sampleford\'s) [' . day( 4 ) . ']',
) );

/* ================================================================== hers, however she is named */

$table( array(
	'Remind everyone on the Wu job to bring gloves'                  => 'on 2: Bring gloves',
	'Remind everyone at Mrs. Rivera\'s house to bring gloves'        => 'on 1: Bring gloves',
	'Remind everyone at Mr. and Mrs. Rivera to bring gloves'         => 'on 1: Bring gloves',
	'Remind everyone at the old Mrs. Rivera house to bring gloves'   => 'on 1: Bring gloves',
	'Remind everyone at the Riveras to bring gloves'                 => 'on 1: Bring gloves',
	'Remind everyone at the Rivera family house to bring gloves'     => 'on 1: Bring gloves',
	'Remind everyone on the Rivera kitchen job to bring gloves'      => 'on 1: Bring gloves',                    // a room is no part of a name
	'Remind everyone at 1001 Example Lane to bring gloves'           => 'on 1: Bring gloves',
	'Remind everyone at 1001 Example Lane, Springfield to bring gloves' => 'on 1: Bring gloves',
	'Remind me when I\'m at the Rivera office to measure the lobby'  => 'on 1: Measure the lobby',
	'Remind everyone on the Blake job to bring gloves'               => 'on 21: Bring gloves',                   // the one where they are
	'Remind everyone at 21 Maple Street to bring gloves'             => 'on 21: Bring gloves',
	// a day beside a name is the reminder's
	'Remind everyone at Mrs. Rivera\'s tomorrow at 8 to bring gloves' => 'on 1: Bring gloves (at 8) [' . day( 1 ) . ']',
	'Remind everyone at the Rivera place Friday to bring gloves'     => 'on 1: Bring gloves [' . day( 4 ) . ']',
	'Remind everyone at the Friday Rivera job to bring gloves'       => 'on 1: Bring gloves [' . day( 4 ) . ']',
	'Remind everyone on Friday\'s Rivera install to bring gloves'    => 'on 1: Bring gloves [' . day( 4 ) . ']',
	'Remind everyone at Mrs. Rivera\'s the day after tomorrow to bring gloves' => 'on 1: Bring gloves [' . day( 2 ) . ']',
	'Remind everyone on the 2nd Rivera job to bring gloves'          => 'on 1: Bring gloves',                    // a count, not a day
	'Remind me on the 2nd Rivera job to bring gloves'                => 'on 1: Bring gloves',
	// the words stay whole
	'Remind everyone that the Rivera install moved to Friday'        => 'on 1: The Rivera install moved to Friday [' . day( 4 ) . ']',   // what is told with "that" stays as it was told
	'Remind me that the Rivera install moved to tomorrow'            => 'on 1: The Rivera install moved to Tuesday [' . day( 1 ) . ']',     // and is read then
	'Remind everyone that we start at 7 tomorrow'                    => 'on 21: We start at 7 Tuesday [' . day( 1 ) . ']',
	'Remind everyone at Rivera that the gate code changed'           => 'on 1: The gate code changed',
	'Remind me on Friday that the gate code changed'                 => 'on 21: The gate code changed [' . day( 4 ) . ']',
	'Remind everyone the install moved to Friday'                    => 'on 21: The install moved to Friday [' . day( 4 ) . ']',
	'Remind everyone Monday is a holiday'                            => 'on 21: Monday is a holiday [' . day( 7 ) . ']',
	'Remind me tomorrow to look at Mrs. Rivera\'s gate'              => 'on 1: Look at Mrs. Rivera\'s gate [' . day( 1 ) . ']',
	'Remind me next time at Rivera - check the gate'                 => 'on 1: Check the gate',
	// on their way there, or there already
	'Remind whoever is going to Rivera to bring the ladder'          => 'on 1: Bring the ladder',
	'Remind whoever is going to Sampleford to bring the ladder'      => 'ask 21,1,2: Bring the ladder',
	'Remind whoever goes to Mrs. Rivera to bring the ladder'         => 'on 1: Bring the ladder',
	'Remind everyone who is going to Rivera to bring the ladder'     => 'on 1: Bring the ladder',
	'Remind the crew that goes to Rivera to bring the ladder'        => 'on 1: Bring the ladder',
	'Remind everyone who\'s at Rivera to bring gloves'               => 'on 1: Bring gloves',
	'Remind everyone @ Sampleford bring gloves'                      => 'ask 21,1,2: Bring gloves',
	'Remind everyone at Sampleford - bring gloves'                   => 'ask 21,1,2: Bring gloves',
	'Remind everyone we start at 1450 Quarry at 8'                   => 'ask 21,1,2: We start at 1450 Quarry',      // a house number and a street: a place, whoever lives there
	'Remind everyone we start at 21 Maple at 8'                      => 'on 21: We start at 21 Maple (at 8) [' . day( 0 ) . ']',
	'Remind everyone on Jordan\'s crew to bring gloves'              => 'on 21: On Jordan\'s crew to bring gloves',   // one of us, and no place
	// a part of a day, and numbers that are no hour
	'Remind me Monday afternoon to call the office'                  => 'on 21: Call the office (in the afternoon) [' . day( 7 ) . ']',
	'Remind me tonight to charge the drill'                          => 'on 21: Charge the drill (tonight) [' . day( 0 ) . ']',
	'Remind me to look at 12 doors'                                  => 'on 21: Look at 12 doors',
	'Remind everyone after 2 coats to sand'                          => 'on 21: After 2 coats to sand',
	'Remind me to cut it 36 by 12'                                   => 'on 21: Cut it 36 by 12',
	'Remind me at 9 meds'                                            => 'on 21: Meds (at 9) [' . day( 0 ) . ']',
	'Remind me to check the gate at 45 Quarry Road at 3pm'           => 'none 21: Check the gate (45 Quarry Road) (at 3pm) [' . day( 1 ) . ']',
	'Note to self the Rivera job has a dog'                          => 'on 1: The Rivera job has a dog',
	'Remind me tomorrow to take a photo of the Rivera house'         => 'on 1: Take a photo of the Rivera house [' . day( 1 ) . ']',
) );
$table( array(   // more than one: which?
	'Remind everyone on the Holloway job to bring gloves'            => 'ask 6,7: Bring gloves',
	'Remind everyone on the Rivera and Wu jobs to bring gloves'      => 'ask 1,2,21: Bring gloves',
	'Remind everyone on the Rivera Church job to bring gloves'       => 'ask 1,21: Bring gloves',                // it may be another Rivera
	'Remind everyone on the Springfield job to bring gloves'         => 'ask 1,2,3: Bring gloves',               // a town: its jobs
) );

/* ================================================================== two places, two days, and how people really write */

$table( array(
	// the place said first is where they are to be
	'Remind everyone at Rivera to bring the ladder from the Blake job'     => 'on 1: Bring the ladder from the Blake job',
	'Remind everyone at Sampleford to bring the ladder from the Blake job' => 'ask 21,1,2: Bring the ladder from the Blake job',
	'Remind whoever goes to Rivera to stop at the Blake house first'       => 'on 1: Stop at the Blake house first',
	'Remind the crew at Rivera that the Blake job is done'                 => 'on 1: The Blake job is done',
	'Remind everyone at Rivera to bring the ladder from the Wu job'        => 'on 1: Bring the ladder from the Wu job',
	'Remind everyone at 1450 Quarry to get the ladder from the Blake job'  => 'ask 21,1,2: Get the ladder from the Blake job',
	'Remind whoever is at Sampleford to stop at the Blake house first'     => 'ask 21,1,2: Stop at the Blake house first',
	'Remind everyone at Sampleford\'s side door to ring twice'             => 'ask 21,1,2: At Sampleford\'s side door to ring twice',
	'Remind everyone at Mrs. Rivera\'s side door to ring twice'            => 'on 1: At Mrs. Rivera\'s side door to ring twice',
	// the day said first is when to remind; the other one is told
	'Remind me on Thursday that the inspection is tomorrow'                => 'on 21: The inspection is tomorrow [' . day( 3 ) . ']',
	'Remind me Sunday that tomorrow is trash day'                          => 'on 21: Tomorrow is trash day [' . day( 6 ) . ']',
	'Remind me Friday that the install moved to next Monday'               => 'on 21: The install moved to next Monday [' . day( 4 ) . ']',
	'Remind me Friday to load the truck for next Monday'                   => 'on 21: Load the truck for next Monday [' . day( 4 ) . ']',
	'Remind me Friday to call him later'                                   => 'on 21: Call him later [' . day( 4 ) . ']',
	'Remind me Friday after lunch to call the office'                      => 'on 21: Call the office (after lunch) [' . day( 4 ) . ']',
	'Remind everyone the Rivera install moved from Friday to Monday'       => 'on 1: The Rivera install moved from Friday to Monday [' . day( 4 ) . ']',
	'Remind everyone Rivera\'s install is tomorrow'                        => 'on 1: Rivera\'s install is Tuesday [' . day( 1 ) . ']',
	'Remind me the permit expires on Friday'                               => 'on 21: The permit expires on Friday [' . day( 4 ) . ']',
	'Remind me every Friday to call'                                       => 'on 21: Every Friday to call [' . day( 4 ) . ']',
	// a street
	'Remind everyone we start at 88 Pine at 8'                             => 'ask 7,21,1: We start at 88 Pine',
	'Remind everyone we\'re at 9 Quarry tomorrow'                          => 'ask 21,1,2: We\'re at 9 Quarry',
	'Remind everyone 1450 Quarry Road has a dog'                           => 'ask 21,1,2: 1450 Quarry Road has a dog',
	'Remind everyone tomorrow we are on Quarry Road'                       => 'ask 21,1,2: We are on Quarry Road',
	'Remind everyone next stop 1450 Quarry'                                => 'ask 21,1,2: Next stop 1450 Quarry',
	'remind everyone we start at 1450 quarry at 8'                         => 'ask 21,1,2: We start at 1450 quarry',
	'REMIND EVERYONE WE START AT 1450 QUARRY AT 8'                         => 'ask 21,1,2: WE START AT 1450 QUARRY',
	'Remind everyone the pump runs at 3500 rpm'                            => 'on 21: The pump runs at 3500 rpm',
	'Remind everyone to load 12 Andersen windows'                          => 'on 21: Load 12 Andersen windows',
	// in small letters, with no word between
	'remind everyone at rivera bring the ladder'                           => 'ask 1,21,2: At rivera bring the ladder',
	'Remind everyone @ rivera bring gloves'                                => 'ask 1,21,2: At rivera bring gloves',
	'remind the crew at henderson to bring the ladder'                     => 'ask 21,1,2: Bring the ladder (henderson)',
	'remind everyone friday is rivera'                                     => 'ask 1,21,2: Friday is rivera',
	'Remind everyone we start Sampleford Monday'                           => 'ask 21,1,2: We start Sampleford',
	'Remind everyone to finish Sampleford'                                 => 'ask 21,1,2: Finish Sampleford',
	'Remind everyone at Small to bring gloves'                             => 'ask 4,21: Bring gloves',
	'Remind everyone at Little to bring gloves'                            => 'on 21: At Little to bring gloves',
	// an hour, or a number that is none
	'Remind everyone to be out of suite 200 by 6'                          => 'on 21: Be out of suite 200 (by 6) [' . day( 0 ) . ']',
	'Remind everyone we leave at 5 guys'                                   => 'on 21: We leave guys (at 5) [' . day( 0 ) . ']',
) );

/* ================================================================== a word that may be a name asks; it never decides */

$table( array(
	'Remind everyone on the Small job to bring gloves'               => 'ask 4,21: Bring gloves',
	'Remind everyone to finish the small job'                        => 'on 21: Finish the small job',
	'Remind everyone to park in front of the green house'            => 'ask 3,21: Park in front of the green house',
	'Remind everyone to park in front of the blue house'             => 'on 21: Park in front of the blue house',
	'Remind everyone at the green house to bring gloves'             => 'ask 3,21: Bring gloves (the green house)',
	'Remind everyone on the wu job to bring gloves'                  => 'ask 2,21: Bring gloves (the wu job)',
	'Remind everyone on the sampleford job to bring gloves'          => 'ask 21,1,2: Bring gloves (the sampleford job)',
	'Remind Everyone At The Park To Watch The Kids'                  => 'ask 5,21: Watch The Kids (The Park)',
	'REMIND EVERYONE ON THE RIVERA JOB TO BRING GLOVES'              => 'ask 1,21: BRING GLOVES (THE RIVERA JOB)',
	'Remind me tomorrow to finish the Small job'                     => 'none 4,21: Finish the Small job [' . day( 1 ) . ']',   // on no job, and both are offered
	'Remind me on the way home to buy milk'                          => 'on 21: On the way home to buy milk',               // "way" is no Holloway
) );
NT_Jobs::$cands = array();   // nowhere near another job: it is that one
$table( array( 'Remind everyone at the green house to bring gloves' => 'on 3: Bring gloves', 'Remind everyone on the Small job to bring gloves' => 'on 4: Bring gloves' ) );
NT_Jobs::$cands = array( array( 'id' => $at[21], 'why' => 'here', 'sure' => true ) );

/* ================================================================== other ways to mean another job: by a number, in plain words, by somebody in the middle of a sentence */

$table( array(
	'Remind everyone on job 1042 to bring gloves'             => 'on 1: Bring gloves',
	'Remind everyone on estimate #1042 to bring gloves'       => 'on 1: Bring gloves',
	'Remind everyone on invoice 1042 to bring gloves'         => 'ask 21,1,2: Bring gloves',
	'Remind everyone on job 2291 to bring gloves'             => 'ask 21,1,2: Bring gloves',
	'Remind me next time I\'m on job 2291 to check the gate'  => 'ask 21,1,2: Check the gate',
	'Remind everyone on tomorrow\'s job to bring gloves'      => 'ask 21,1,2: Bring gloves',
	'Remind the crew on Friday\'s install to bring gloves'    => 'ask 21,1,2: Bring gloves',
	'Remind me on tomorrow\'s job to bring gloves'            => 'none 21: Bring gloves (tomorrow\'s job) [' . day( 1 ) . ']',
	'Remind everyone on the job next door to bring gloves'    => 'ask 21,1,2: Bring gloves',
	'Remind everyone on the job in Quarry to bring gloves'    => 'ask 21,1,2: Bring gloves',
	'Remind everyone headed to 1001 Example to bring gloves'  => 'on 1: Bring gloves',
	'Remind everyone to load the doors for Mrs. Rivera'       => 'ask 1,21,2: Load the doors for Mrs. Rivera',
	'Remind everyone, Rivera: bring gloves'                   => 'ask 1,21,2: Rivera: bring gloves',
	'Remind everyone Rivera\'s gate code changed'             => 'ask 1,21,2: Rivera\'s gate code changed',
	'Remind everybody mrs rivera is home alone, knock first'  => 'ask 1,21,2: Mrs rivera is home alone, knock first',
	'Remind me tomorrow to invoice Rivera'                    => 'none 1,21: Invoice Rivera [' . day( 1 ) . ']',
	'Remind the electricians the hot tub is 60 amps'          => 'on 21: The hot tub is 60 amps',                           // amps are no hour
	'Remind everyone to call the people we did last Thursday' => 'ask 21,1,2: Call the people we did last Thursday',        // which was no day to come
) );
$start = static function ( string $words ) use ( $said ): string { return (string) strtok( $said( $words ), ':' ); };
foreach ( array(   // for everyone, in doubt: one question
	'our next stop needs the long track', 'tomorrow\'s house has no parking', 'the Friday one needs two ladders', 'the one on Tuesday is at the mall', 'our 3 o\'clock is a leak, so finish quick',
	'building C is next and has no power', 'yesterday\'s customer found a glove', 'the next two houses have dogs', 'Thursday\'s deck is composite', 'two jobs from now we need the auger',
	'the job by the airport needs clear badges', 'our last customer still has our drop cloths', 'the paint in the van is for the other house', 'after this we go to Quarryhurst', 'when we get to Quarryhurst to call the office',
	'the Samplebrook kitchen needs a new pan', 'the Samplebrook safe is heavy', 'Samplebrook wants the good side out', 'the pool on Samplebrook is green again', 'to drop the samples at the Samplebrook place on the way home',
	'ticket 4419 is an emergency', 'invoice #6630 is not paid', 'the school wants us out by two', 'the hospital wing opens Monday', 'the vinyl in the tube is for the bank',
	'Cedar Row is a dead end', 'cedar row is a dead end', '1001 Example has a locked hatch', 'rivera wants the keypad on the left', 'Alex wants shoes off in the house', 'Robin Wu picked the darker one', 'the Hollidays and the Holloways both have dogs',
) as $words ) {
	check( 0 === strpos( $start( "Remind everyone $words" ), 'ask' ), "\"Remind everyone $words\" asks", $said( "Remind everyone $words" ) );
}
foreach ( array(   // of the job where they stand: no question
	'to bring the ladder', 'the second coat goes on after lunch', 'the next step is the trim', 'the other door swings the wrong way', 'the last panel is cracked', 'the kitchen sink is off', 'the lady wants shoes off',
	'the owner is home today', 'the inspector comes at 10', 'the office wants photos', 'the shop closes at 5', 'the delivery comes tomorrow at 8', 'that we start at 7 tomorrow', 'we finish here Friday', 'Monday is a holiday',
	'the job runs through Thursday', 'the French doors open out', 'the Phillips screws are in the small bin', 'the GFCI trips when wet', 'the wall we did yesterday is dry', 'the one on the left is live', 'Jordan has the key',
	'to go to the truck for more tape', 'to swing by the office for the keys', 'to ask for Alex at the desk', 'to wait for Sam', 'to load the truck for tomorrow\'s job', 'the job on the board is the right one', 'the house number is on the back gate',
	'12 screws per panel', 'the code is 4471', 'unit 4 has no heat', 'to finish the last room today', 'the first coat was thin', 'the paint is for the upstairs hall', 'the green cloths are for glass',
) as $words ) {
	check( 'on 21' === $start( "Remind everyone $words" ), "\"Remind everyone $words\" stays", $said( "Remind everyone $words" ) );
}

/* ================================================================== nobody is named: it stays where they are */

$table( array(
	'Remind everyone on the job to bring gloves'                     => 'on 21: Bring gloves',
	'Remind everyone for today\'s install to bring gloves'           => 'on 21: The install to bring gloves [' . day( 0 ) . ']',
	'Remind everyone at the neighbor\'s house to be quiet'           => 'on 21: At the neighbor\'s house to be quiet',
	'Remind everyone on the warranty job to take photos'             => 'on 21: On the warranty job to take photos',
	'Remind everyone on the kitchen job to take photos'              => 'on 21: On the kitchen job to take photos',
	'Remind everyone on the concrete job to take photos'             => 'on 21: On the concrete job to take photos',        // everyday words are in a list of their own
	'Remind everyone on the water heater job to take photos'         => 'on 21: On the water heater job to take photos',
	'Remind everyone on the 2 car garage job to take photos'         => 'on 21: On the 2 car garage job to take photos',
	'Remind everyone on the stairs to wear boots'                    => 'on 21: On the stairs to wear boots',
	'Remind everyone on duty to sign the sheet'                      => 'on 21: On duty to sign the sheet',
	'Remind everyone at Unit 4 to use the side door'                 => 'on 21: At Unit 4 to use the side door',
	'Remind everyone at Building C to use the side door'             => 'on 21: At Building C to use the side door',
	'Remind everyone at the Church to be quiet'                      => 'on 21: At the Church to be quiet',
	'Remind everyone on Highway 78 to slow down'                     => 'on 21: On Highway 78 to slow down',
	'Remind everyone on Christmas to rest'                           => 'on 21: On Christmas to rest',
	'Remind everyone on Boxing Day to rest'                          => 'on 21: On Boxing Day to rest',
	'Remind everyone at 9 sharp to be ready'                         => 'on 21: Sharp to be ready (at 9) [' . day( 0 ) . ']',
	'Remind me next time I\'m in town to buy screws'                 => 'on 21: Buy screws',
	'Remind me when I see a leak to take a photo'                    => 'on 21: When I see a leak to take a photo',
	'Remind everyone to bring the drill for the glass job'           => 'on 21: Bring the drill for the glass job',         // what it is for, though somebody may be called so
	'Remind me tomorrow to bring the drill for the oak tree job'     => 'on 21: Bring the drill for the oak tree job [' . day( 1 ) . ']',
) );

/* ================================================================== the business's own words */

$goods = array(
	'Remind everyone on the Zephyrline job to bring gloves'          => 'on 21: On the Zephyrline job to bring gloves',
	'Remind everyone on the recliner armrest job to bring gloves'    => 'on 21: On the recliner armrest job to bring gloves',
	'Remind everyone at Quarry Mart to get screws'                   => 'on 21: At Quarry Mart to get screws',
	'Remind everyone in Springfield to bring gloves'                 => 'ask 1,2,3: Bring gloves',
	'Remind everyone on the Rivera handover to bring gloves'         => 'on 1: Bring gloves',
	'Remind everyone on the Sampleford handover to bring gloves'     => 'ask 21,1,2: Bring gloves',
	'Remind everyone on this handover to bring gloves'               => 'on 21: Bring gloves',
	'Remind everyone on the Zephyrline Rivera job to bring gloves'   => 'ask 1,21: Bring gloves',
);
check( 'ask 21,1,2: Bring gloves' === $said( array_key_first( $goods ) ) && 'ask 1,2,3: Bring gloves' === $said( 'Remind everyone in Springfield to bring gloves' ), 'without its lists a name nobody knows is asked about, a town too' );
update_option( ZDZ_Outside_Ai::OPTION, array( 'words' => array( 'Zephyrline', 'recliner', 'Brown wood panel' ), 'towns' => array( 'Springfield' ) ) );
update_option( 'zdz_ask_trade_words', array( 'armrest' ) );
update_option( 'znote_words', array( 'places' => array( 'Quarry Mart', 'Alma\'s' ) ) );
update_option( ZDZ_Private::VISIT_WORDS_OPT, array( 'handover' ) );
ZDZ_Outside_Ai::forget();
ZDZ_Private::flush_lists();
$table( $goods );
$table( array(
	'Remind everyone on the Brown job to bring gloves' => 'ask 21,1,2: Bring gloves',   // sold here, and a surname all the same
	'Remind me next time I\'m at Alma\'s to buy tape'  => 'on 21: Next time I\'m at Alma\'s to buy tape',
) );

/* ================================================================== a note that was only written near a job */

$wrote = static function ( string $body ) use ( $here ): string {
	$r = ask( 7, 'znote_add', array( 'body' => $body, 'origin' => 'home' ) + $here );
	$a = $r->data['note']['anchor'];
	return ( $a ? 'on ' . (int) substr( $a['id'], -4 ) : 'none' ) . ' ' . implode( ',', array_map( static function ( $c ) { return (int) substr( $c['id'], -4 ); }, $r->data['ask'] ) );
};
foreach ( array(
	'The gate sticks, bring oil'                          => 'on 21 ',
	'The Rivera job needs two more panels'                => 'none 1,21',        // another job of theirs is named: which?
	"Gate sticks.\nPanels for the Holloway house are here" => 'none 6,7,21',
	'Measure 1001 Example Lane again'                     => 'none 1,21',
	'Take the ladder to 1001 Example Lane'                => 'none 1,21',
	'The Blake job needs two more panels'                 => 'on 21 ',           // the one where they are
	'The Sampleford job needs two more panels'            => 'none 21',          // no job of theirs, and not this one
	'The kitchen job needs two more panels'               => 'on 21 ',
	'Left the key at Alex\'s'                             => 'on 21 ',           // anybody's
	'Job 1042 needs two more panels'                      => 'none 1,21',
	'Job 2291 needs two more panels'                      => 'none 21',
	'Mrs. Rivera called, wants white'                     => 'none 1,21',
	'Rivera: two more panels'                             => 'none 1,21',
	'the rivera job needs paint'                          => 'none 1,21',
	'Green door sticks'                                   => 'on 21 ',           // a word that begins a sentence has a capital anyway
	'Small box is missing'                                => 'on 21 ',
) as $body => $want ) {
	check( $want === $wrote( $body ), "a note at 21: \"$body\" => $want", $wrote( $body ) );
}

/* ================================================================== what is said about the search */

$lines = static function ( string $words ) use ( $here ): array { return ask( 7, 'znote_remind', array( 'words' => $words ) + $here )->data['lines']; };
check( array( 'No job of yours matched "Sampleford".' ) === $lines( 'Remind everyone on the big Sampleford job to bring gloves' ), 'not found: said' );
NT_Jobs::$find = static function ( $w, $how = '' ) use ( $jobs_find ) { return '' === $w ? $jobs_find( $w ) : null; };
check( 'ask 21,1,2: Bring gloves' === $said( 'Remind everyone on the Sampleford job to bring gloves' ), 'not looked for: asked all the same' );
check( array( 'Not all your jobs could be looked through for "Sampleford" just now. If it is not listed here, open the Project and add the reminder there.' ) === $lines( 'Remind everyone on the Sampleford job to bring gloves' ), '... and said, with what to do; never that there is none', $lines( 'Remind everyone on the Sampleford job to bring gloves' ) );
$r = $lines( 'Remind me tomorrow to call the Sampleford house' );
check( array( 'Not all your jobs could be looked through for "Sampleford" just now, so this is on no job. To keep it with the job, open the Project and add it there.' ) === $r, 'saved on no job: said too', $r );
check( 'ask 21,1,2: Bring gloves (the green house)' === $said( 'Remind everyone at the green house to bring gloves' ) && array() === $lines( 'Remind everyone at the green house to bring gloves' ), '... a word that may be a name too: nobody knows that it is none, and nothing is said' );

/* ================================================================== two jobs at one address */

NT_Jobs::$find  = static function ( $w, $how = '' ) use ( $at ) { return '' === $w ? array_map( static function ( $n ) use ( $at ) { return array( 'id' => $at[ $n ], 'why' => 'mine', 'sure' => false ); }, array( 1, 2, 3 ) ) : array(); };
NT_Jobs::$cands = array();
$apart = static function ( array $rows ) use ( $at ): array {
	foreach ( $rows as $n => $row ) {
		NT_Jobs::$p[ $at[ $n ] ] = $row + NT_Jobs::$p[ $at[ $n ] ];
	}
	ZNOTE_Notes::flush_memo();
	$r = ask( 7, 'znote_remind', array( 'words' => 'Remind everyone on the big Sampleford job to bring gloves' ) );
	return array_column( $r->data['choices'], 'apart' );
};
check( array( '', '', '' ) === $apart( array() ), 'three streets say enough', $apart( array() ) );
$same = array( 'label' => '1001 Example Lane', 'city' => 'Springfield' );
check( array( 'Alex Rivera', 'Robin Wu', '' ) === $apart( array( 1 => $same, 2 => $same ) ), 'two customers at one address: their names', $apart( array() ) );
check( array( 'Dec 3, 2026', 'no install day yet', '' ) === $apart( array( 1 => array( 'day' => '2026-12-03', 'names' => array( 'Alex Rivera' ) ), 2 => array( 'names' => array( 'Alex Rivera' ) ) ) ), 'one customer twice: the day', $apart( array() ) );
check( array( 'PRJ-1', 'PRJ-2', '' ) === $apart( array( 1 => array( 'day' => '', 'code' => 'PRJ-1' ), 2 => array( 'code' => 'PRJ-2' ) ) ), 'and no day either: their codes', $apart( array() ) );

finish();
