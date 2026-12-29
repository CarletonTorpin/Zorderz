<?php
/**
 * ZKV_Transcript - what happens to a transcript when it is filed. Nothing here runs when one is read.
 *
 *   1. Its LINES (zkv_transcript_lines): numbered and without overlap. An excerpt is chosen from them, and the
 *      administrators' queue shows one line around a label from them. (The pieces the search uses overlap.)
 *   2. Its SPEAKERS: a label is tied to an account only when it is exactly a name or an alias of that one account. Two
 *      accounts with the name: neither. A label nobody has: left out and logged. What is kept is account ids in
 *      zkv_doc_parties; no name is compared again when somebody reads.
 *   3. Its EXCERPTS, when somebody shares lines: only those lines are stored, and it is checked that what was left out is
 *      not in the copy.
 *
 * Only the uploader's own word makes a document a private transcript (the choice in the upload form, or [transcript] in an
 * email's subject). What the Ai thinks, or what a text looks like, only goes to the administrators' queue; the document
 * stays an ordinary one that everyone sees until somebody confirms.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class ZKV_Transcript {

	/** Lines kept of one document at most. */
	const MAX_LINES = 20000;

	/** Bytes kept of one line at most. */
	const MAX_LINE_CHARS = 4000;

	/** A label must speak on at least this many lines to count as a speaker. */
	const MIN_SPEAKER_LINES = 2;

	/** user_meta: the other names an account goes by ("AJ, Al"). */
	const ALIAS_META = 'zkv_transcript_aliases';

	/**
	 * Labels that look like "Name:" and belong to the head of an email or a document, never a speaker. In lower case.
	 */
	private static $label_blacklist = array(
		'forwarded by', 'received', 'subject', 'attachments', 'from', 'to',
		'cc', 'bcc', 'date', 'sent', 'note', 'warning', 'speaker', 'speakers',
		'transcript', 'summary', 'agenda', 'location', 'time', 'duration',
	);

	// ══════════════════════════════════════════════════════════════
	//  THE LINES
	// ══════════════════════════════════════════════════════════════

	/**
	 * A document's lines, each with its speaker ('' for none). The same text the search uses, but captions keep their voice
	 * tags (<v Robin>) as "Robin: ", and an emailed document starts below the head the mail reader wrote, so "Forwarded by:
	 * ..." is neither a speaker nor in an excerpt.
	 *
	 * @param array $doc The document's row.
	 * @return array[] Each: array( 'speaker' => string, 'text' => string ).
	 */
	public static function build_lines( $doc ) {
		$text = self::extract_rendition_text( $doc );
		if ( '' === trim( (string) $text ) ) { return array(); }

		// An emailed document: what stands below the line under its head.
		if ( ! empty( $doc['source_type'] ) && 'email' === $doc['source_type'] ) {
			$text = self::email_body_slice( $text );
		}

		$raw_lines = preg_split( '/\r\n|\r|\n/', (string) $text );
		$lines     = array();
		foreach ( $raw_lines as $raw ) {
			$raw = trim( $raw );
			if ( '' === $raw ) { continue; }
			if ( strlen( $raw ) > self::MAX_LINE_CHARS ) {
				$raw = mb_strcut( $raw, 0, self::MAX_LINE_CHARS, 'UTF-8' );
			}
			$speaker = '';
			$body    = $raw;
			$said = self::spoken( $raw );
			if ( $said ) {
				list( $speaker, $body ) = $said;
			}
			$lines[] = array( 'speaker' => $speaker, 'text' => $body );
			if ( count( $lines ) >= self::MAX_LINES ) { break; }
		}
		return $lines;
	}

	/** "Jordan: Good morning" as [ "Jordan", "Good morning" ], in any script; null for a line nobody says. A label is one to four words: longer is a sentence. */
	private static function spoken( string $line ): ?array {
		if ( ! preg_match( '/^(\p{L}[\p{L}\p{M}\p{N} .\'\x{2019}-]{0,60}?)\s*[:\x{FF1A}]\s+(.+)$/u', $line, $m ) ) { return null; }
		$label = trim( $m[1] );
		return preg_match_all( '/\S*\p{L}\S*/u', $label ) <= 4 ? array( $label, trim( $m[2] ) ) : null;
	}

	/** Keep a document's lines, in place of those it had. @return int How many. */
	public static function store_lines( $doc_id, array $lines ) {
		global $wpdb;
		$table = $wpdb->prefix . 'zkv_transcript_lines';
		$wpdb->delete( $table, array( 'document_id' => (int) $doc_id ), array( '%d' ) );

		$now = current_time( 'mysql' );
		$n   = 0;
		foreach ( $lines as $i => $line ) {
			$wpdb->insert( $table, array(
				'document_id' => (int) $doc_id,
				'line_no'     => $i + 1,
				'speaker'     => substr( (string) $line['speaker'], 0, 190 ),
				'line_text'   => (string) $line['text'],
				'created_at'  => $now,
			), array( '%d', '%d', '%s', '%s', '%s' ) );
			$n++;
		}
		return $n;
	}

	/**
	 * The lines as they are kept. The CALLER asks first whether this person may see them.
	 *
	 * @return array[] Each: array( 'line_no', 'speaker', 'line_text' ).
	 */
	public static function lines( $doc_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT line_no, speaker, line_text
			 FROM {$wpdb->prefix}zkv_transcript_lines
			 WHERE document_id = %d ORDER BY line_no ASC",
			(int) $doc_id
		), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The text to make lines from: like ZKV_Indexer::extract_full_text(), with captions' voice tags kept.
	 */
	private static function extract_rendition_text( $doc ) {
		$path = ZKV_Indexer::resolve_file_path_public( $doc );
		if ( empty( $path ) || ! file_exists( $path ) ) { return ''; }

		$mime = (string) ( $doc['mime_type'] ?? '' );
		$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );

		$transcript_exts = array( 'srt', 'vtt', 'itt', 'sbv', 'ass', 'ssa', 'sub', 'lrc' );
		if ( in_array( $ext, $transcript_exts, true )
		     || in_array( $mime, array( 'text/vtt', 'application/x-subrip' ), true ) ) {
			$raw = ZKV_File_Text::read( $path );
			// A voice tag becomes the speaker: <v Robin>hi</v> → Robin: hi
			$raw = preg_replace( '/<v(?:\.[^\s>]*)?\s+([^>]+)>/i', '$1: ', $raw );
			$raw = str_ireplace( '</v>', '', $raw );
			return ZKV_Indexer::parse_transcript( $raw, $ext ?: 'vtt' );
		}

		if ( 'json' === $ext || 'application/json' === $mime ) {
			return ZKV_Indexer::parse_json_transcript( ZKV_File_Text::read( $path ) );
		}

		if ( in_array( $mime, array( 'text/plain', 'text/markdown', 'text/csv' ), true ) ) {
			return ZKV_File_Text::read( $path );
		}

		// Any other file: the indexer's whole text, with its line breaks.
		return (string) ZKV_Indexer::extract_full_text_public( $doc );
	}

	/** What stands below the line (a run of ─) under an emailed document's head. */
	public static function email_body_slice( $text ) {
		$lines = preg_split( '/\r\n|\r|\n/', (string) $text );
		foreach ( $lines as $i => $line ) {
			if ( preg_match( '/^[\x{2500}-\x{257F}]{8,}\s*$/u', trim( $line ) ) ) {
				return implode( "\n", array_slice( $lines, $i + 1 ) );
			}
		}
		return $text; // no such line: all of it
	}

	// ══════════════════════════════════════════════════════════════
	//  WHO SPEAKS IN IT
	// ══════════════════════════════════════════════════════════════

	/**
	 * The labels that speak at least MIN_SPEAKER_LINES lines, without those that are never a speaker.
	 *
	 * @param array[] $lines build_lines()/lines() output.
	 * @return array label => line count.
	 */
	public static function speakers_from_lines( array $lines ) {
		$counts = array();
		foreach ( $lines as $line ) {
			$label = trim( (string) ( $line['speaker'] ?? '' ) );
			if ( '' === $label ) { continue; }
			if ( in_array( strtolower( $label ), self::$label_blacklist, true ) ) { continue; }
			$counts[ $label ] = ( $counts[ $label ] ?? 0 ) + 1;
		}
		return array_filter( $counts, function ( $c ) {
			return $c >= self::MIN_SPEAKER_LINES;
		} );
	}

	/**
	 * Every name an account goes by, once per request: display name, first name, sign-in name, nickname, and its aliases
	 * (user_meta zkv_transcript_aliases: separated by commas, or a JSON list). The shared device is left out: it never speaks
	 * in a transcript.
	 *
	 * @return array name as normalize_label() writes it => int[] user ids.
	 */
	public static function identity_map() {
		static $map = null;
		if ( null !== $map ) { return $map; }

		$map   = array();
		$users = get_users( array( 'fields' => 'all' ) );
		foreach ( $users as $user ) {
			$roles = (array) $user->roles;
			if ( in_array( 'zdz_general', $roles, true ) || ( class_exists( 'ZKV_ACL' ) && ZKV_ACL::is_shared_device( $user ) ) ) { continue; } // the shared device is never a party
			$uid   = (int) $user->ID;
			$names = array(
				(string) $user->display_name,
				(string) get_user_meta( $uid, 'first_name', true ),
				(string) $user->user_login,
				(string) get_user_meta( $uid, 'nickname', true ),
			);
			$alias_raw = get_user_meta( $uid, self::ALIAS_META, true );
			if ( ! empty( $alias_raw ) ) {
				$aliases = is_array( $alias_raw ) ? $alias_raw : null;
				if ( null === $aliases ) {
					$decoded = json_decode( (string) $alias_raw, true );
					$aliases = is_array( $decoded ) ? $decoded : explode( ',', (string) $alias_raw );
				}
				foreach ( (array) $aliases as $a ) { $names[] = (string) $a; }
			}
			foreach ( $names as $name ) {
				$key = self::normalize_label( $name );
				if ( '' === $key ) { continue; }
				if ( ! isset( $map[ $key ] ) ) { $map[ $key ] = array(); }
				if ( ! in_array( $uid, $map[ $key ], true ) ) { $map[ $key ][] = $uid; }
			}
		}
		return $map;
	}

	/** A name as it is compared. */
	public static function normalize_label( $label ) {
		$label = trim( (string) $label );
		$label = preg_replace( '/\s*\([^)]*\)\s*$/', '', $label ); // "Jordan (host)"
		$label = preg_replace( '/\s+/u', ' ', $label );
		return mb_strtolower( trim( (string) $label ), 'UTF-8' );
	}

	/**
	 * The ONE account a label belongs to, or nobody.
	 *
	 * @return array( 'user_id' => int|null, 'method' => 'exact_name'|'alias'|null,
	 *                'reason' => 'ok'|'no_match'|'ambiguous' )
	 */
	public static function resolve_label( $label ) {
		$key = self::normalize_label( $label );
		if ( '' === $key ) {
			return array( 'user_id' => null, 'method' => null, 'reason' => 'no_match' );
		}
		$map = self::identity_map();
		if ( ! isset( $map[ $key ] ) || empty( $map[ $key ] ) ) {
			return array( 'user_id' => null, 'method' => null, 'reason' => 'no_match' );
		}
		if ( count( $map[ $key ] ) > 1 ) {
			// Two accounts with this name: neither, for an administrator to settle, rather than a guess that lets the wrong person in.
			return array( 'user_id' => null, 'method' => null, 'reason' => 'ambiguous' );
		}
		$uid = (int) $map[ $key ][0];

		// Which it was, for the screen and the log.
		$user   = get_userdata( $uid );
		$core   = array();
		if ( $user ) {
			$core[] = self::normalize_label( $user->display_name );
			$core[] = self::normalize_label( get_user_meta( $uid, 'first_name', true ) );
			$core[] = self::normalize_label( $user->user_login );
			$core[] = self::normalize_label( get_user_meta( $uid, 'nickname', true ) );
		}
		$method = in_array( $key, array_filter( $core ), true ) ? 'exact_name' : 'alias';
		return array( 'user_id' => $uid, 'method' => $method, 'reason' => 'ok' );
	}

	/**
	 * A document that has just been made a private transcript: its lines, its speakers, and an account for each label that has
	 * exactly one. It is hidden from everyone before this runs, and in use ('active') only once somebody is let in.
	 *
	 * @param int $doc_id
	 * @param int $actor_uid Who initiated (uploader / admin / 0 = system).
	 * @return array Summary for logging/UI.
	 */
	public static function resolve_document( $doc_id, $actor_uid = 0 ) {
		global $wpdb;
		$doc_id = (int) $doc_id;
		$doc    = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}zkv_documents WHERE id = %d", $doc_id
		), ARRAY_A );
		if ( ! $doc || ! ZKV_ACL::is_transcript_visibility( $doc['visibility'] ) ) {
			return array( 'ok' => false, 'error' => 'not a private transcript' );
		}

		$lines = self::build_lines( $doc );
		self::store_lines( $doc_id, $lines );

		$speakers  = self::speakers_from_lines( $lines );
		$matched   = 0;
		$unmatched = array();

		foreach ( $speakers as $label => $count ) {
			$res = self::resolve_label( $label );
			if ( ! empty( $res['user_id'] ) ) {
				$inserted = self::grant_party( $doc_id, (int) $res['user_id'], $label, $res['method'], $actor_uid );
				if ( $inserted ) { $matched++; }
			} else {
				$unmatched[] = $label;
				ZKV_ACL::log( 'transcript_party_unmatched', $doc_id, $actor_uid,
					'label="' . $label . '" reason=' . $res['reason'] . ' lines=' . (int) $count );
			}
		}

		$party_total = count( ZKV_ACL::party_user_ids( $doc_id ) );
		$status      = $party_total >= 1 ? 'active' : 'latent';
		$wpdb->update( $wpdb->prefix . 'zkv_documents',
			array( 'transcript_status' => $status, 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => $doc_id ), array( '%s', '%s' ), array( '%d' )
		);
		ZKV_ACL::log( 'active' === $status ? 'transcript_activated' : 'transcript_latent',
			$doc_id, $actor_uid,
			'parties=' . $party_total . ( $unmatched ? ' unmatched=' . implode( '|', $unmatched ) : '' ) );

		self::flush_caches();

		return array(
			'ok'        => true,
			'status'    => $status,
			'parties'   => $party_total,
			'matched'   => $matched,
			'unmatched' => $unmatched,
			'lines'     => count( $lines ),
		);
	}

	// ══════════════════════════════════════════════════════════════
	//  WHO MAY SEE IT, IN THE UPLOADER'S HANDS
	// ══════════════════════════════════════════════════════════════

	/**
	 * A transcript the uploader filed as private: make its lines, let in only the UPLOADER (who has the file anyway), and wait
	 * ('pending_confirm') until they say which of the speakers found may see it (confirm_parties()).
	 */
	public static function stage_pending_confirmation( $doc_id, $uploader_uid = 0 ) {
		global $wpdb;
		$doc_id = (int) $doc_id;
		$doc    = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}zkv_documents WHERE id = %d", $doc_id
		), ARRAY_A );
		if ( ! $doc || ! ZKV_ACL::is_transcript_visibility( $doc['visibility'] ) ) {
			return array( 'ok' => false, 'error' => 'not a private transcript' );
		}

		$lines = self::build_lines( $doc );
		self::store_lines( $doc_id, $lines );

		$uploader_uid = (int) $uploader_uid;
		if ( $uploader_uid > 0 ) {
			self::grant_party( $doc_id, $uploader_uid, '', 'uploader', $uploader_uid );
		}

		$detected = self::detected_parties( $doc_id, $lines );

		$wpdb->update( $wpdb->prefix . 'zkv_documents',
			array( 'transcript_status' => 'pending_confirm', 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => $doc_id ), array( '%s', '%s' ), array( '%d' )
		);
		ZKV_ACL::log( 'transcript_pending_confirm', $doc_id, $uploader_uid,
			'detected=' . count( $detected['matched'] )
			. ( ! empty( $detected['unmatched'] ) ? ' unmatched=' . implode( '|', $detected['unmatched'] ) : '' ) );

		self::flush_caches();

		return array(
			'ok'        => true,
			'status'    => 'pending_confirm',
			'detected'  => $detected['matched'],
			'unmatched' => $detected['unmatched'],
			'lines'     => count( $lines ),
		);
	}

	/**
	 * Who the speakers of a transcript are, for that question. Lets nobody in. $lines: the lines, when the caller has them.
	 *
	 * @return array{matched: array<int,array{user_id:int,name:string,speaker_label:string}>, unmatched: string[]}
	 */
	public static function detected_parties( $doc_id, $lines = null ) {
		global $wpdb;
		$doc_id = (int) $doc_id;
		if ( null === $lines ) {
			$doc = $wpdb->get_row( $wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}zkv_documents WHERE id = %d", $doc_id
			), ARRAY_A );
			if ( ! $doc ) { return array( 'matched' => array(), 'unmatched' => array() ); }
			$lines = self::build_lines( $doc );
		}
		$speakers  = self::speakers_from_lines( $lines );
		$matched   = array();
		$seen      = array();
		$unmatched = array();
		foreach ( $speakers as $label => $count ) {
			$res = self::resolve_label( $label );
			if ( ! empty( $res['user_id'] ) ) {
				$uid = (int) $res['user_id'];
				if ( isset( $seen[ $uid ] ) ) { continue; }
				$seen[ $uid ] = true;
				$u = get_userdata( $uid );
				$matched[] = array(
					'user_id'       => $uid,
					'name'          => $u ? $u->display_name : ( '#' . $uid ),
					'speaker_label' => (string) $label,
				);
			} else {
				$unmatched[] = (string) $label;
			}
		}
		return array( 'matched' => $matched, 'unmatched' => $unmatched );
	}

	/**
	 * The uploader's answer: let in those of the speakers found, and put the transcript in use. An id that is no speaker is
	 * ignored. Nobody at all is an answer too.
	 *
	 * @param int[] $confirmed_ids
	 */
	public static function confirm_parties( $doc_id, array $confirmed_ids, $actor_uid = 0 ) {
		global $wpdb;
		$doc_id = (int) $doc_id;
		$doc    = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}zkv_documents WHERE id = %d", $doc_id
		), ARRAY_A );
		if ( ! $doc || ! ZKV_ACL::is_transcript_visibility( $doc['visibility'] ) ) {
			return array( 'ok' => false, 'error' => 'not a private transcript' );
		}

		$detected = self::detected_parties( $doc_id );
		$valid    = array();
		foreach ( $detected['matched'] as $m ) { $valid[ (int) $m['user_id'] ] = $m['speaker_label']; }

		$granted = 0;
		foreach ( $confirmed_ids as $uid ) {
			$uid = (int) $uid;
			if ( isset( $valid[ $uid ] ) ) {
				if ( self::grant_party( $doc_id, $uid, $valid[ $uid ], 'confirmed', $actor_uid ) ) { $granted++; }
			}
		}

		$wpdb->update( $wpdb->prefix . 'zkv_documents',
			array( 'transcript_status' => 'active', 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => $doc_id ), array( '%s', '%s' ), array( '%d' )
		);
		ZKV_ACL::log( 'transcript_parties_confirmed', $doc_id, $actor_uid,
			'granted=' . $granted . ' of ' . count( $valid ) . ' detected' );

		self::flush_caches();

		return array(
			'ok'      => true,
			'status'  => 'active',
			'granted' => $granted,
			'parties' => count( ZKV_ACL::party_user_ids( $doc_id ) ),
		);
	}

	/**
	 * Let one person in. Doing it twice changes nothing. Only the methods here and the administrators' queue do this;
	 * somebody who speaks in a transcript can share it for reading, and cannot let anyone in.
	 */
	public static function grant_party( $doc_id, $user_id, $label, $method, $actor_uid = 0 ) {
		global $wpdb;
		$ok = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->prefix}zkv_doc_parties
			   (document_id, user_id, speaker_label, match_method, created_at)
			 VALUES (%d, %d, %s, %s, %s)",
			(int) $doc_id, (int) $user_id,
			substr( (string) $label, 0, 190 ), substr( (string) $method, 0, 24 ),
			current_time( 'mysql' )
		) );
		if ( $ok ) {
			ZKV_ACL::log( 'transcript_party_added', $doc_id, $actor_uid,
				'user=' . (int) $user_id . ' label="' . $label . '" method=' . $method );
			ZKV_ACL::reset_cache();
		}
		return (bool) $ok;
	}

	// ══════════════════════════════════════════════════════════════
	//  PRIVATE, SUGGESTED, AND THE ADMINISTRATORS' QUEUE
	// ══════════════════════════════════════════════════════════════

	/**
	 * Make a document a private transcript ('detected'). From here on no ordinary query finds it; who may see it is settled
	 * next.
	 */
	public static function privatize( $doc_id, $actor_uid = 0 ) {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'zkv_documents',
			array(
				'visibility'        => ZKV_ACL::VIS_TRANSCRIPT,
				'transcript_status' => 'detected',
				'updated_at'        => current_time( 'mysql' ),
			),
			array( 'id' => (int) $doc_id ), array( '%s', '%s', '%s' ), array( '%d' )
		);
		ZKV_ACL::log( 'transcript_privatized', $doc_id, $actor_uid );
		self::flush_caches();
	}

	/**
	 * Put a document that looks like a transcript in the administrators' queue. Who sees it does not change.
	 */
	public static function suggest( $doc_id, $signal, $actor_uid = 0 ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT visibility, transcript_status FROM {$wpdb->prefix}zkv_documents WHERE id = %d",
			(int) $doc_id
		), ARRAY_A );
		if ( ! $row ) { return false; }
		// Private already, in the queue already, or an administrator said no.
		if ( ZKV_ACL::is_transcript_visibility( $row['visibility'] ) ) { return false; }
		if ( in_array( (string) $row['transcript_status'], array( 'suggested', 'not_transcript' ), true ) ) { return false; }

		$wpdb->update( $wpdb->prefix . 'zkv_documents',
			array( 'transcript_status' => 'suggested', 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => (int) $doc_id ), array( '%s', '%s' ), array( '%d' )
		);
		ZKV_ACL::log( 'transcript_suggested', $doc_id, $actor_uid, 'signal=' . $signal );
		return true;
	}

	/**
	 * Does a text look like people talking: at least six lines with a label, by at least two of them?
	 */
	public static function looks_like_transcript( $text ) {
		$labeled  = 0;
		$speakers = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$said = self::spoken( trim( $line ) );
			if ( $said ) {
				$label = self::normalize_label( $said[0] );
				if ( '' === $label ) { continue; }
				if ( in_array( $label, self::$label_blacklist, true ) ) { continue; }
				$labeled++;
				$speakers[ $label ] = true;
			}
			if ( $labeled > 200 ) { break; }
		}
		return ( $labeled >= 6 && count( $speakers ) >= 2 );
	}

	/**
	 * An administrator says it is one. Its summary and text are hidden at once (every query asks visibility), so it need not be
	 * read again.
	 */
	public static function confirm_transcript( $doc_id, $actor_uid ) {
		self::privatize( $doc_id, $actor_uid );
		return self::resolve_document( $doc_id, $actor_uid );
	}

	/**
	 * An administrator says it is none: an ordinary document for all employees again, without its people, shares, and lines.
	 * 'not_transcript' keeps it out of the queue from then on.
	 */
	public static function mark_not_transcript( $doc_id, $actor_uid ) {
		global $wpdb;
		$doc_id = (int) $doc_id;
		$was_private = ZKV_ACL::is_transcript( $doc_id );
		$update = array( 'transcript_status' => 'not_transcript', 'updated_at' => current_time( 'mysql' ) );
		if ( $was_private ) { $update['visibility'] = 'all_employees'; }
		$wpdb->update( $wpdb->prefix . 'zkv_documents', $update, array( 'id' => $doc_id ) );
		$wpdb->delete( $wpdb->prefix . 'zkv_doc_parties', array( 'document_id' => $doc_id ), array( '%d' ) );
		$wpdb->delete( $wpdb->prefix . 'zkv_doc_shares', array( 'document_id' => $doc_id ), array( '%d' ) );
		$wpdb->delete( $wpdb->prefix . 'zkv_transcript_lines', array( 'document_id' => $doc_id ), array( '%d' ) );
		ZKV_ACL::log( 'transcript_rejected', $doc_id, $actor_uid, $was_private ? 'was private → all_employees' : 'suggestion dismissed' );
		self::flush_caches();
		return true;
	}

	/**
	 * An administrator has found out who a speaker is and ties the label to that account. It lets THAT person in, never the
	 * administrator, and nobody can do it for themselves.
	 */
	public static function bind_party( $doc_id, $label, $user_id, $actor_uid ) {
		global $wpdb;
		$doc_id  = (int) $doc_id;
		$user_id = (int) $user_id;
		if ( ! ZKV_ACL::is_transcript( $doc_id ) ) {
			return array( 'ok' => false, 'error' => 'not a private transcript' );
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return array( 'ok' => false, 'error' => 'no such user' );
		}
		if ( in_array( 'zdz_general', (array) $user->roles, true ) || ( class_exists( 'ZKV_ACL' ) && ZKV_ACL::is_shared_device( $user ) ) ) {
			return array( 'ok' => false, 'error' => 'the shared device can never be let in' );
		}
		$ok = self::grant_party( $doc_id, $user_id, $label, 'manual', $actor_uid );
		ZKV_ACL::log( 'transcript_party_bound_manual', $doc_id, $actor_uid,
			'user=' . $user_id . ' label="' . $label . '"' );

		// The first one puts it in use.
		$status = $wpdb->get_var( $wpdb->prepare(
			"SELECT transcript_status FROM {$wpdb->prefix}zkv_documents WHERE id = %d", $doc_id
		) );
		if ( in_array( (string) $status, array( 'latent', 'detected' ), true )
		     && count( ZKV_ACL::party_user_ids( $doc_id ) ) >= 1 ) {
			$wpdb->update( $wpdb->prefix . 'zkv_documents',
				array( 'transcript_status' => 'active', 'updated_at' => current_time( 'mysql' ) ),
				array( 'id' => $doc_id ), array( '%s', '%s' ), array( '%d' )
			);
			ZKV_ACL::log( 'transcript_activated', $doc_id, $actor_uid, 'via manual bind' );
		}
		self::flush_caches();
		return array( 'ok' => (bool) $ok );
	}

	/** That person does not speak in it. With nobody left it waits in the queue again ('latent'). */
	public static function remove_party( $doc_id, $user_id, $actor_uid ) {
		global $wpdb;
		$doc_id = (int) $doc_id;
		$wpdb->delete( $wpdb->prefix . 'zkv_doc_parties',
			array( 'document_id' => $doc_id, 'user_id' => (int) $user_id ),
			array( '%d', '%d' )
		);
		ZKV_ACL::log( 'transcript_party_removed', $doc_id, $actor_uid, 'user=' . (int) $user_id );
		ZKV_ACL::reset_cache();
		if ( ZKV_ACL::is_transcript( $doc_id ) && 0 === count( ZKV_ACL::party_user_ids( $doc_id ) ) ) {
			$wpdb->update( $wpdb->prefix . 'zkv_documents',
				array( 'transcript_status' => 'latent', 'updated_at' => current_time( 'mysql' ) ),
				array( 'id' => $doc_id ), array( '%s', '%s' ), array( '%d' )
			);
			ZKV_ACL::log( 'transcript_latent', $doc_id, $actor_uid, 'last party removed' );
		}
		self::flush_caches();
		return true;
	}

	/**
	 * The labels nobody was matched to, for the queue.
	 *
	 * @return array label => line count.
	 */
	public static function unmatched_labels( $doc_id ) {
		$speakers = self::speakers_from_lines( self::lines( (int) $doc_id ) );
		$bound    = array();
		foreach ( ZKV_ACL::parties( (int) $doc_id ) as $p ) {
			$bound[] = self::normalize_label( $p['speaker_label'] );
		}
		$out = array();
		foreach ( $speakers as $label => $count ) {
			if ( ! in_array( self::normalize_label( $label ), $bound, true ) ) {
				$out[ $label ] = $count;
			}
		}
		return $out;
	}

	/**
	 * Where a label speaks first, with one line before and after, cut short: enough to tell who it is. Each look is logged.
	 *
	 * @return array[] Up to $max snippets of array( 'prev', 'line', 'next' ).
	 */
	public static function context_snippets( $doc_id, $label, $actor_uid, $max = 2 ) {
		$lines = self::lines( (int) $doc_id );
		$want  = self::normalize_label( $label );
		$out   = array();
		$trunc = function ( $row ) {
			if ( ! $row ) { return ''; }
			$t = ( '' !== $row['speaker'] ? $row['speaker'] . ': ' : '' ) . $row['line_text'];
			return mb_substr( $t, 0, 140, 'UTF-8' );
		};
		foreach ( $lines as $i => $row ) {
			if ( self::normalize_label( $row['speaker'] ) !== $want ) { continue; }
			$out[] = array(
				'prev' => $trunc( $lines[ $i - 1 ] ?? null ),
				'line' => $trunc( $row ),
				'next' => $trunc( $lines[ $i + 1 ] ?? null ),
			);
			if ( count( $out ) >= $max ) { break; }
		}
		ZKV_ACL::log( 'transcript_ctx_viewed', $doc_id, $actor_uid,
			'label="' . $label . '" snippets=' . count( $out ) );
		return $out;
	}

	// ══════════════════════════════════════════════════════════════
	//  EXCERPTS: take away, never cover up
	// ══════════════════════════════════════════════════════════════

	/**
	 * An excerpt's text from ranges of lines.
	 *
	 * @param int    $doc_id
	 * @param string $mode   'select' (share ONLY these ranges) or
	 *                       'redact' (share everything EXCEPT these ranges).
	 * @param array  $ranges Array of [start_line, end_line] (1-based, inclusive).
	 * @return array|WP_Error array( 'text' => string, 'span_map' => string(json),
	 *                               'kept' => int, 'removed' => int )
	 */
	public static function materialize_excerpt( $doc_id, $mode, array $ranges ) {
		$lines = self::lines( (int) $doc_id );
		if ( empty( $lines ) ) {
			return new WP_Error( 'zkv_no_lines', 'No line rendition exists for this transcript.' );
		}
		$mode = ( 'redact' === $mode ) ? 'redact' : 'select';

		// Normalize ranges → a set of selected line numbers.
		$selected = array();
		foreach ( $ranges as $r ) {
			$s = max( 1, (int) ( $r[0] ?? 0 ) );
			$e = min( count( $lines ), (int) ( $r[1] ?? 0 ) );
			if ( $e < $s ) { continue; }
			for ( $n = $s; $n <= $e; $n++ ) { $selected[ $n ] = true; }
		}
		if ( empty( $selected ) ) {
			return new WP_Error( 'zkv_empty_ranges', 'No valid line ranges given.' );
		}

		$kept_rows    = array();
		$removed_rows = array();
		foreach ( $lines as $row ) {
			$n       = (int) $row['line_no'];
			$in_sel  = isset( $selected[ $n ] );
			$is_kept = ( 'select' === $mode ) ? $in_sel : ! $in_sel;
			if ( $is_kept ) { $kept_rows[ $n ] = $row; } else { $removed_rows[ $n ] = $row; }
		}
		if ( empty( $kept_rows ) ) {
			return new WP_Error( 'zkv_empty_excerpt', 'The excerpt would contain nothing.' );
		}

		// The kept lines in order, with one "[redacted]" where something was left out. What was left out is not in the text.
		$parts   = array();
		$prev_no = 0;
		foreach ( $kept_rows as $n => $row ) {
			if ( $prev_no && $n > $prev_no + 1 ) {
				$parts[] = '[redacted]';
			} elseif ( ! $prev_no && $n > 1 ) {
				$parts[] = '[redacted]';
			}
			$parts[] = ( '' !== $row['speaker'] ? $row['speaker'] . ': ' : '' ) . $row['line_text'];
			$prev_no = $n;
		}
		if ( $prev_no < count( $lines ) ) { $parts[] = '[redacted]'; }
		$text = implode( "\n", $parts );

		// Check it: a line that was left out may not appear, unless the same words stand on a line that is shared.
		$kept_texts = array();
		foreach ( $kept_rows as $row ) { $kept_texts[ $row['line_text'] ] = true; }
		foreach ( $removed_rows as $row ) {
			$t = (string) $row['line_text'];
			if ( '' === trim( $t ) || isset( $kept_texts[ $t ] ) ) { continue; }
			if ( false !== strpos( $text, $t ) ) {
				return new WP_Error( 'zkv_redaction_leak',
					'Excerpt build failed verification: removed text found in output. Nothing was saved.' );
			}
		}

		// span_map: which lines were kept, for the log.
		$span_map = array();
		$run_s    = null;
		$run_e    = null;
		foreach ( array_keys( $kept_rows ) as $n ) {
			if ( null === $run_s ) { $run_s = $run_e = $n; continue; }
			if ( $n === $run_e + 1 ) { $run_e = $n; continue; }
			$span_map[] = array( $run_s, $run_e );
			$run_s = $run_e = $n;
		}
		if ( null !== $run_s ) { $span_map[] = array( $run_s, $run_e ); }

		return array(
			'text'     => $text,
			'span_map' => wp_json_encode( array( 'mode' => $mode, 'kept' => $span_map ) ),
			'kept'     => count( $kept_rows ),
			'removed'  => count( $removed_rows ),
		);
	}

	// ══════════════════════════════════════════════════════════════
	//  What is kept elsewhere
	// ══════════════════════════════════════════════════════════════

	/** Drop whatever still knows who could see it before. */
	public static function flush_caches() {
		ZKV_ACL::reset_cache();
		if ( class_exists( 'ZKV_ZANA_Bridge' ) && method_exists( 'ZKV_ZANA_Bridge', 'invalidate_cache' ) ) {
			ZKV_ZANA_Bridge::invalidate_cache();
		}
	}
}
