<?php
/**
 * ZEST_History_Row - what this site remembers of one document of the sealed history, and every way that can change.
 *
 * One row of {prefix}zest_history per document. It says two things: what the store has CONFIRMED that it holds (never what was
 * only tried), and what is still to be done. No name, address, number or line of a document is in it readable.
 *
 *   grade, stamp       how good the store's version is, and the billing system's stamp on it (grade -1: not known, all is compared again)
 *   text_mark          the keyed mark of the text that was compared last, so the same text is not looked at twice
 *   doc_print          the keyed mark of what the store's version says
 *   codes, has_lines   the salesperson codes on it; does the store have its lines?
 *   sent_at            when the store last confirmed it; 0: the store has nothing of it
 *   own_at, true_at    see "two clocks" below
 *   want               0 nothing | 1 it is to be read | 2 a sealed item waits to go (the outbox) | 3 set aside
 *   due_at             from when on it may be read or sent
 *   item, item_stamp, item_grade   the sealed item; the stamp that was asked for or that the item has; the item's grade
 *   then_read          '' | '-' | a stamp: once the item is gone, the document is to be read as well (that newer version)
 *   rev                which errand this is: an answer to an older one changes nothing
 *   ver                goes up at every change; a change is written only over the version it was worked out from
 *   tries, why         how often a read failed; why it was set aside
 *
 * TWO CLOCKS. The billing system does not move a document's stamp when a program changes it, so its stamp says nothing about a
 * change made through this site. This site does know when it heard such a change taken (own_at), and as of when the version it
 * holds is the billing system's own whole answer (true_at). own_at after true_at means: changed here, and nothing here shows how
 * it is now.
 *
 * Everything here is pure: a function gets the row as it is and answers the columns that change, or null when nothing may.
 * ZEST_History_Copy writes them over exactly that version of the row, or works them out again from the newer one. So the
 * decision which version stays is always made inside the write, whichever request comes first.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_History_Row {

	const NOTHING = 0;
	const READ    = 1;
	const SEND    = 2;
	const ASIDE   = 3;

	/** Why a document was set aside that a summary of it does not bring back: the billing system itself gave none. */
	const NOT_GIVEN = array( 'not_found', 'unreadable' );

	/** A row nothing is known of yet. */
	const NONE = array(
		'grade' => -1, 'stamp' => '', 'text_mark' => '', 'doc_print' => '', 'codes' => '', 'has_lines' => 0, 'sent_at' => 0, 'own_at' => 0, 'true_at' => 0,
		'want' => 0, 'due_at' => 0, 'item_stamp' => '', 'item_grade' => 0, 'then_read' => '', 'rev' => 0, 'ver' => 0, 'tries' => 0, 'why' => '',
	);

	/** A row as the database answers it (all text), as this class works with it. */
	public static function of( array $r ): array {
		$out = array();
		foreach ( self::NONE as $k => $v ) {
			$x         = $r[ $k ] ?? $v;
			$out[ $k ] = is_int( $v ) ? (int) $x : (string) $x;
		}
		return $out;
	}

	/**
	 * Does a version ( $grade, $stamp ) take the place of the one that is held? A whole document (25, 30) that of a summary (0, 10),
	 * whatever the stamps; between whole ones the later stamp, at one stamp the same or a higher grade; between summaries the same
	 * or a higher grade. (At the same grade and stamp another text wins: whoever asks has found that the text differs.) The
	 * store decides by the same rule inside its own write.
	 */
	public static function wins( int $grade, string $stamp, int $held_grade, string $held_stamp ): bool {
		if ( $grade < ZEST_History_Body::SENT ) {
			return $held_grade <= $grade;
		}
		return $held_grade < ZEST_History_Body::SENT || $held_stamp < $stamp || ( $held_stamp === $stamp && $held_grade <= $grade );
	}

	/** Was it changed through this site, and nothing here shows how it is now? */
	public static function unseen( array $r ): bool {
		return $r['own_at'] > $r['true_at'];
	}

	/** The stamp of the best whole version there is of it, in the store or waiting to go; '' for none. */
	public static function whole_stamp( array $r ): string {
		return max(
			$r['sent_at'] > 0 && $r['grade'] >= ZEST_History_Body::SENT ? $r['stamp'] : '',
			self::SEND === $r['want'] && $r['item_grade'] >= ZEST_History_Body::SENT ? $r['item_stamp'] : ''
		);
	}

	/**
	 * A sealed item waits to go, in the place of an older one or of a mark. $asked: the stamp it was read for. $left: when it left
	 * the billing system at the latest (0: it is the answer to a change made just now). A change heard here since then is
	 * newer whatever the stamps say, unless this one's stamp is later than anything here; where there is nothing of the
	 * document yet, the older version goes first. null: what is there is the newer one.
	 */
	public static function queue( array $r, int $grade, string $stamp, string $mark, string $asked, int $left, int $now ): ?array {
		if ( ( self::SEND === $r['want'] && ! self::wins( $grade, $stamp, $r['item_grade'], $r['item_stamp'] ) ) || ( $r['sent_at'] > 0 && ! self::wins( $grade, $stamp, $r['grade'], $r['stamp'] ) ) ) {
			return null;
		}
		if ( $left > 0 && $r['own_at'] >= $left && max( $r['stamp'], $r['item_stamp'] ) >= $stamp && ( $r['sent_at'] > 0 || self::SEND === $r['want'] ) ) {
			return null;
		}
		$then = '';
		if ( self::READ === $r['want'] && $r['item_stamp'] > max( $stamp, $asked ) ) {
			$then = $r['item_stamp'];   // a version newer than this one was asked for: it is still to be read
		} elseif ( self::SEND === $r['want'] && ( $r['then_read'] > $stamp || ( '-' === $r['then_read'] && $r['item_stamp'] >= $stamp ) ) ) {
			$then = $r['then_read'];
		}
		return array( 'want' => self::SEND, 'item_stamp' => $stamp, 'item_grade' => $grade, 'text_mark' => $mark, 'then_read' => $then, 'rev' => $r['rev'] + 1, 'due_at' => $now, 'tries' => 0, 'why' => '' );
	}

	/** It is to be read, from $due on; $stamp: the version that is known to be there ('' when that is not known). An item that waits goes first. */
	public static function mark( array $r, string $stamp, int $due ): array {
		if ( self::SEND === $r['want'] ) {
			return array( 'then_read' => max( $r['then_read'], '' === $stamp ? '-' : $stamp ) );
		}
		$again = self::READ === $r['want'];
		return array(
			'want'       => self::READ,
			'due_at'     => $again ? min( $r['due_at'], $due ) : $due,
			'item_stamp' => max( $r['item_stamp'], $stamp ),
			'tries'      => $again ? $r['tries'] : 0,
			'rev'        => $r['rev'] + 1,
			'why'        => '',
		);
	}

	/** The mark $rev is answered (a newer one stays); $mark: the text it was answered with, '' for none. */
	public static function unmark( array $r, int $rev, string $mark = '' ): ?array {
		if ( self::READ !== $r['want'] || $rev !== $r['rev'] ) {
			return null;
		}
		return array( 'want' => self::NOTHING, 'tries' => 0, 'why' => '', 'text_mark' => '' === $mark ? $r['text_mark'] : $mark );
	}

	/** The same document in another text, nothing to send: only the text's mark is new (an item that waits keeps its own). */
	public static function touch( array $r, string $mark ): ?array {
		return self::SEND === $r['want'] ? null : array( 'text_mark' => $mark );
	}

	/** One more try used at reading it; at $most it is set aside until its stamp changes. */
	public static function try_later( array $r, int $rev, int $most, int $due ): ?array {
		if ( self::READ !== $r['want'] || $rev !== $r['rev'] ) {
			return null;
		}
		return $r['tries'] + 1 >= $most ? self::aside( $r, '', $r['item_stamp'], 'unreadable', $rev ) : array( 'tries' => $r['tries'] + 1, 'due_at' => $due );
	}

	/**
	 * Set aside until its text or its stamp changes: counted, and the rest go on. $rev: only while the row still waits as it was
	 * read; null: unless an item waits. $mark '': it was not that text's doing.
	 */
	public static function aside( array $r, string $mark, string $stamp, string $why, ?int $rev = null ): ?array {
		if ( null === $rev ? self::SEND === $r['want'] : $rev !== $r['rev'] ) {
			return null;
		}
		return array( 'want' => self::ASIDE, 'item' => null, 'then_read' => '', 'text_mark' => '' === $mark ? $r['text_mark'] : $mark, 'item_stamp' => max( $r['item_stamp'], $stamp ), 'rev' => $r['rev'] + 1, 'why' => substr( $why, 0, 24 ) );
	}

	/** It is a test record of a Privacy View account: never copied. */
	public static function test( array $r, string $mark ): array {
		return array( 'want' => self::NOTHING, 'item' => null, 'then_read' => '', 'text_mark' => $mark, 'rev' => $r['rev'] + 1, 'why' => 'test' );
	}

	/** The billing system took a change to it just now, through this site. $mark: the mark of its whole answer ('' when there was none). */
	public static function changed_here( array $r, string $mark, int $now ): array {
		return array( 'own_at' => $now, 'true_at' => '' !== $mark && $mark === $r['text_mark'] ? $now : 0 );
	}

	/** What is held of it (or goes, in this same step) is the billing system's own as of then. */
	public static function true_as_of( array $r, int $at ): ?array {
		return $at > $r['true_at'] ? array( 'true_at' => $at ) : null;
	}

	/**
	 * What the store said of a document that was sent: its word, never what was tried. $sent: { grade, stamp, has_lines, mark, print,
	 * codes, from: box | mark | round, rev, asked }; $said: { r: new | changed | same | older, grade, fb_updated }.
	 * $read_due: from when on a document that is still to be read may be read.
	 */
	public static function settle( array $r, array $sent, array $said, int $now, int $read_due ): array {
		$out = array( 'grade' => (int) $said['grade'], 'stamp' => (string) $said['fb_updated'], 'sent_at' => $now );
		if ( 'older' !== $said['r'] ) {
			$out += array( 'doc_print' => $sent['print'], 'has_lines' => (int) $sent['has_lines'], 'codes' => $sent['codes'] );
		} elseif ( $r['grade'] !== $out['grade'] || $r['stamp'] !== $out['stamp'] ) {
			// the store has a version this site did not send now: its grade and stamp, and nothing is claimed of its text
			$out += array( 'doc_print' => '', 'has_lines' => $out['grade'] >= ZEST_History_Body::SENT ? 1 : 0 );
		}
		if ( self::SEND !== $r['want'] ) {
			$out['text_mark'] = $sent['mark'];
		}
		// then its errand is done, but only if it is still the one that was sent
		if ( 'box' === $sent['from'] && self::SEND === $r['want'] && $sent['rev'] === $r['rev'] ) {
			$unseen = self::unseen( $r );
			$more   = '' !== $r['then_read'] || $unseen;
			$out   += array(
				'want'       => $more ? self::READ : self::NOTHING,
				'due_at'     => ! $more ? 0 : ( $unseen ? $now : $read_due ),
				'item'       => null,
				// what came with a change's own lines is still to be seen whole: its stamp counts as not asked for
				'item_stamp' => max( ZEST_History_Body::SENT === $r['item_grade'] ? '' : $r['item_stamp'], $sent['asked'], '-' === $r['then_read'] ? '' : $r['then_read'] ),
				'then_read'  => '',
				'tries'      => 0,
				'why'        => '',
			);
		} elseif ( 'mark' === $sent['from'] && self::READ === $r['want'] && $sent['rev'] === $r['rev'] ) {
			$out += array( 'want' => self::NOTHING, 'item_stamp' => max( $r['item_stamp'], $sent['stamp'] ), 'tries' => 0, 'why' => '' );
		} elseif ( 'round' === $sent['from'] && in_array( $r['want'], array( self::NOTHING, self::ASIDE ), true ) ) {
			$whole = $sent['grade'] >= ZEST_History_Body::SENT;   // a summary's stamp was never asked for, and a summary does not answer what the billing system did not
			$stays = ! $whole && self::ASIDE === $r['want'] && in_array( $r['why'], self::NOT_GIVEN, true );
			$out  += array( 'want' => $stays ? self::ASIDE : self::NOTHING, 'why' => $stays ? $r['why'] : '', 'item_stamp' => $whole ? max( $r['item_stamp'], $sent['stamp'] ) : $r['item_stamp'] );
		}
		return $out;
	}

	/**
	 * May the copy of this invoice that Commission keeps ($at: when it was stored, $stamp: its stamp) be sent as it is? $late: a page
	 * stored up to so many seconds after a change made here may have left the billing system before it.
	 *
	 * @return string send | hold (what is held is newer: this text is passed over) | ask (nothing here can say: the billing system is
	 *                asked for this one) | ask_send (the same, but the store has nothing of it at all: this one goes first)
	 */
	public static function copy_of( array $r, int $at, string $stamp, int $late, bool $round ): string {
		if ( 0 === $r['own_at'] || $at > $r['own_at'] + $late ) {
			return 'send';
		}
		if ( ! self::unseen( $r ) ) {
			$has = self::whole_stamp( $r );
			return '' === $has || $stamp > $has ? 'send' : 'hold';   // a later stamp: a person changed it there after us
		}
		return $round && 0 === $r['sent_at'] && self::SEND !== $r['want'] ? 'ask_send' : 'ask';
	}
}
