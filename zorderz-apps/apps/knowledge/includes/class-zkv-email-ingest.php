<?php
/**
 * ZKV_Email_Ingest - an email sent to the Vault's mailbox becomes documents. ZKV_Mailbox::poll() hands each message here.
 *
 *   1. WHO SENT IT. The From address must belong to an account on this site that may use it. The shared device and whoever has
 *      left file nothing, and mail from anyone else is put aside without an answer, so nobody can make this site write to
 *      strangers. What a program wrote (an out-of-office message) is put aside too, and never answered: two programs would
 *      write to each other for good. For the same reason one of our own answers that comes back is refused and not answered
 *      (is_ours()): somebody's mailbox may forward everything here. A person whose letter is not filed is told why, once; also
 *      somebody whose account may not add documents (ZKV_ACL::may_upload()).
 *   2. THE EMAIL ITSELF becomes a text document of the person who sent it, on the same road as pasted text: a file in the
 *      Vault folder, a row (source_type 'email'), and a turn with the Ai for its title, category, summary, and facts.
 *   3. EACH ATTACHED FILE of a kind the Vault takes becomes a document of its own. What kind it is, its name's ending says
 *      (mime_of()), not the program that sent it.
 *   4. AFTERWARDS the indexer calls after_indexed(): the tag "Email Correspondence" and the original sender are added to
 *      what the search reads, and the person gets an email with the link, or with what went wrong. Whatever of an email is not
 *      filed, or is not read, or is open to more people than its subject asks for, that person hears of ($notes in ingest()).
 *
 * AN ANSWER TO A DIRECT MESSAGE IS NEVER A DOCUMENT: it is private, and a document is for the team. Messages takes it; while
 * Messages is off, it waits, and then the person is told.
 *
 * The same email twice from one person (the same subject, words, and files) makes one document, and a letter that was begun
 * before and not finished is gone on with: each document says which letter made it (made_before()). One whose files Microsoft
 * does not give waits for them, and those that came are kept.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class ZKV_Email_Ingest {

	const NOTIFY_OPT      = 'zkv_mail_notify'; // doc_id → { to, name, attachments[], notes[], mid }, and for each file { to, file_of: [ the email's title, its mid ] }: whom to tell when it is read, or cannot be
	const TAG_LABEL       = 'Email Correspondence';
	const MAX_BODY_CHARS  = 300000;
	const MAX_ATTACHMENTS = 10;
	/** The mark of an answer to a direct message, in its address and in its words (ZIM_Email_Reply has the same). */
	const ANSWER_TAG      = '+dm-';
	const ANSWER_MARK     = '[[zim-dm:';

	/** The kinds of file the Vault takes, as ZKV_Dashboard::allowed_mimes(). */
	private static function allowed_mimes() {
		return array(
			'pdf'      => 'application/pdf',
			'txt'      => 'text/plain',
			'md'       => 'text/markdown',
			'csv'      => 'text/csv',
			'doc'      => 'application/msword',
			'docx'     => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'xls'      => 'application/vnd.ms-excel',
			'xlsx'     => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			'jpg|jpeg' => 'image/jpeg',
			'png'      => 'image/png',
			'webp'     => 'image/webp',
			'heic'     => 'image/heic',
			'srt'      => 'application/x-subrip',
			'vtt'      => 'text/vtt',
			'itt'      => 'application/xml',
			'sbv'      => 'text/plain',
			'ass'      => 'text/plain',
			'ssa'      => 'text/plain',
			'sub'      => 'text/plain',
			'lrc'      => 'text/plain',
			'xml'      => 'application/xml',
			'json'     => 'application/json',
			'rtf'      => 'application/rtf',
		);
	}

	/** The kind of a file by its name's ending; '' when it is none the Vault takes. */
	public static function mime_of( string $name ): string {
		$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		foreach ( self::allowed_mimes() as $exts => $mime ) {
			if ( '' !== $ext && in_array( $ext, explode( '|', $exts ), true ) ) { return $mime; }
		}
		return '';
	}

	/**
	 * For another app: is a letter that is sent to the Vault's mailbox now really read? True while email-in is set up and
	 * switched on, and its last look went through to its end less than an hour ago. One option is read; nothing is asked.
	 */
	public static function is_reading(): bool {
		return class_exists( 'ZKV_Mailbox' ) && ZKV_Mailbox::is_reading();
	}

	// ──────────────────────────────────────────────────────────────
	//  Entry point
	// ──────────────────────────────────────────────────────────────

	/**
	 * File one message, as Microsoft Graph gives it.
	 *
	 * @param array $msg   Graph message resource (id, subject, from, body, …).
	 * @param bool  $again it was begun before.
	 * @param bool  $last  it has waited for its files long enough: file it with those that come, and say which did not.
	 * @return array{status:string,reason:string,doc_id:int,title:string}
	 *         status ∈ stored | duplicate | rejected | failed | later | messaging | messaging_failed
	 */
	public static function ingest( $msg, bool $again = false, bool $last = false ) {
		global $wpdb;

		$mid = (string) ( $msg['id'] ?? '' );

		// ── 0. An answer to a direct message? ──────────────────
		// Messages' emails about direct messages are answered to this mailbox too. Messages takes them (the address
		// <mailbox>+dm-<token>@..., or the token in the text): what it takes is posted into that conversation and is no document.
		// This is the only reader of the mailbox, so nothing is taken twice.
		if ( self::is_answer( $msg ) ) {
			if ( class_exists( 'ZIM_Email_Reply' ) ) { return self::answered( ZIM_Email_Reply::handle_graph_message( $msg ) ); }
			if ( ! $last ) { return self::result( 'later', __( 'Messages is not there to take it.', 'zorderz' ) ); }   // switched off, or just being updated
			self::tell_undelivered( $msg );
			return self::result( 'messaging_failed', __( 'Messages is not there to take it.', 'zorderz' ) );
		}

		// ── 1. Who sent it ─────────────────────────────────────
		if ( self::by_a_machine( $msg ) ) {
			return self::quiet( 'a program wrote it, no person' );
		}
		list( $user, $from_email, $from_name, $why ) = self::sender( $msg );
		if ( ! $user ) {
			return self::quiet( $why );
		}
		if ( ! ZKV_ACL::may_upload( (int) $user->ID ) ) {
			return self::refused( $msg, 'rejected', 'the account may not add documents', ZKV_ACL::no_upload() );
		}
		$forwarder_name = $user->display_name ?: ( $from_name ?: $from_email );

		// ── 2. The subject: the title, and [admin], [transcript], [private] ─
		$raw_subject = sanitize_text_field( $msg['subject'] ?? '' );
		$visibility  = 'all_employees';
		$subject     = $raw_subject;
		if ( preg_match( '/\[admin\]/i', $subject ) ) {
			$visibility = 'admin_only';
			$subject    = trim( preg_replace( '/\[admin\]/i', '', $subject ) );
		}
		// [transcript]: the person says this is a private transcript, as the choice in the upload form does. It is hidden from
		// everyone else from the first moment, and they are asked who of its speakers may see it.
		$is_transcript_mail = false;
		if ( preg_match( '/\[transcript\]/i', $subject ) ) {
			$is_transcript_mail = true;
			$visibility         = 'transcript_private';
			$subject            = trim( preg_replace( '/\[transcript\]/i', '', $subject ) );
		}
		// [private]: never read by an Ai, and stored encrypted. It cannot go with [transcript] yet.
		$is_private_mail = false;
		if ( preg_match( '/\[private\]/i', $subject ) ) {
			// Both: refused, and never quietly one of them. They send it again with one.
			if ( $is_transcript_mail ) {
				return self::refused( $msg, 'rejected', 'both [private] and [transcript] - a transcript cannot also be Private yet; send it again with one of them',
					__( 'Its subject says both [private] and [transcript]. A transcript cannot be Private yet. Send it again with one of the two.', 'zorderz' ) );
			}
			// Private needs its key BEFORE anything is written: a locked key must not leave plain files behind.
			if ( ! class_exists( 'ZKV_Private' ) || ! ZKV_Private::available() || null === ZKV_Private::key( true ) ) {
				return self::refused( $msg, 'rejected', '[private] mail while Private documents are unavailable (the key is locked, or this server cannot encrypt)',
					__( 'Its subject says [private], and Private documents cannot be stored right now. Nothing of it was kept. Ask an administrator, and send it again later.', 'zorderz' ) );
			}
			$is_private_mail = true;
			$subject         = trim( preg_replace( '/\[private\]/i', '', $subject ) );
		}
		$title = self::clean_subject( $subject );

		$received_local = self::format_received( (string) ( $msg['receivedDateTime'] ?? '' ) );
		if ( '' === $title ) {
			$title = 'Email from ' . $forwarder_name . ' · ' . $received_local;
		}
		$title = mb_substr( $title, 0, 500, 'UTF-8' ); // as long as the column is: a longer one was refused

		// ── 3. Body → plain text ───────────────────────────────────
		$body_text    = '';
		$body_content = (string) ( $msg['body']['content'] ?? '' );
		$body_type    = strtolower( (string) ( $msg['body']['contentType'] ?? 'text' ) );
		if ( '' !== trim( $body_content ) ) {
			$body_text = ( 'html' === $body_type ) ? self::html_to_text( $body_content ) : trim( $body_content );
		}
		$lacks = array(); // what of it is not filed
		if ( strlen( $body_text ) > self::MAX_BODY_CHARS ) {
			/* translators: %s: a number */
			$lacks[]   = sprintf( __( 'Only the first %s characters of its words are filed.', 'zorderz' ), number_format_i18n( self::MAX_BODY_CHARS ) );
			$body_text = ZKV_Words::cut( mb_strcut( $body_text, 0, self::MAX_BODY_CHARS, 'UTF-8' ), false, true ) . "\n\n[...truncated...]"; // not through a name
		}

		// ── 4. Attachments (real files on the allowlist only) ─────
		$attachment_rows  = array(); // stored docs: [doc_id, filename, title]
		$attachment_notes = array(); // lines for the provenance header
		$files            = array(); // their names and contents: what makes this letter this letter
		$missed           = array(); // the files that are not in the vault, and why
		$open             = array(); // files that are there already, for more people than this email wants
		$pictures         = array(); // pictures that came with a transcript: the team sees them
		$known            = array(); // files that are there already, as this email wants them
		$closed           = array(); // files that are there already, and not open to everybody this email is for
		$ref              = ZKV_Mailbox::letter_key( $msg );
		$atts             = array();
		$short            = $lacks;  // the same for the settings page: without the names of files
		// Asked for also when it says that it has none: Microsoft does not count what is marked as inside the text.
		if ( isset( $msg['hasAttachments'] ) && class_exists( 'ZKV_Mailbox' ) ) {
			$atts = ZKV_Mailbox::list_attachments( $mid );
			if ( null === $atts ) {
				if ( ! $last ) { return self::result( 'later', __( 'Microsoft did not say which files it has.', 'zorderz' ) ); }
				if ( ! empty( $msg['hasAttachments'] ) ) {
					return self::refused( $msg, 'failed', 'Microsoft never said which files it has',
						__( 'It has files, and Microsoft did not give them to this site for a day. Send it again, or add the files in the Knowledge app.', 'zorderz' ) );
				}
				$atts = array();
			}
			$kept  = $again ? ZKV_Mailbox::letter_file( $msg ) : array(); // what was stored of it at an earlier look
			$waits = false;
			$n     = 0;
			$same  = array();
			foreach ( $atts as $att ) { $same[ $att['name'] . '|' . $att['size'] ][] = (string) $att['id']; }
			foreach ( $atts as $att ) {
				// A file's own mark: its name, its size, and the how manieth of that name and size it is, by their ids, in whatever order
				// they are listed. The id itself changes when the letter is moved.
				$like = $att['name'] . '|' . $att['size'];
				sort( $same[ $like ], SORT_STRING );
				$file = substr( md5( $like . '|' . ( 1 + (int) array_search( (string) $att['id'], $same[ $like ], true ) ) ), 0, 16 );
				$stored        = is_array( $kept[ $file ] ?? null ) ? $kept[ $file ] : null;
				$wanted = '' === self::not_wanted( $att );
				if ( $wanted ) { $n++; }
				if ( null === $stored ) {
					$stored = $wanted && $n > self::MAX_ATTACHMENTS
						/* translators: %d: how many files */
						? self::not_stored( sprintf( __( 'an email may bring %d files', 'zorderz' ), self::MAX_ATTACHMENTS ) )
						: self::store_attachment( $mid, $att, $user, $forwarder_name, $from_email, $title, $received_local, $visibility, $is_private_mail, '' !== $ref ? $ref . '-' . $file : '' );
					// Whom to tell when it cannot be read is written down at once: the letter may wait for another file, and this one be read meanwhile.
					$to_read = (int) ( empty( $stored['read'] ) ? 0 : ( $stored['doc_id'] ?: $stored['again'] ) );
					if ( $to_read ) { self::queue_notify( array( $to_read => array( 'to' => $from_email, 'file_of' => array( $title, $ref ) ) ) ); }
					if ( empty( $stored['later'] ) ) { ZKV_Mailbox::letter_file( $msg, $file, $stored ); }
				}
				$waits              = $waits || ! empty( $stored['later'] );
				$files[]            = $att['name'] . ' ' . ( $stored['hash'] ?? '' );
				$attachment_notes[] = $att['name'] . ': ' . $stored['note'];
				if ( ! empty( $stored['here'] ) ) {
					if ( ! empty( $stored['open'] ) ) { $open[] = $att['name']; } elseif ( ! empty( $stored['closed'] ) ) { $closed[] = $att['name']; } else { $known[] = $att['name']; }
				}
				if ( ! empty( $stored['picture'] ) ) { $pictures[] = $att['name']; }
				if ( ! empty( $stored['why'] ) ) { $missed[] = $att['name'] . ' (' . $stored['why'] . ')'; }
				if ( $stored['doc_id'] ) {
					$attachment_rows[] = array(
						'doc_id'   => $stored['doc_id'],
						'filename' => $att['name'],
					);
				}
			}
			if ( $waits && ! $last ) {
				return self::result( 'later', __( 'Microsoft did not give all of its files.', 'zorderz' ) );   // those that came are kept, and known the next time
			}
			if ( $waits ) { $short[] = __( 'Microsoft did not give all of its files.', 'zorderz' ); }
			/* translators: 1: a number, 2: how many files */
			if ( $n > self::MAX_ATTACHMENTS ) { $short[] = sprintf( __( 'Only the first %1$d of its %2$d files are filed.', 'zorderz' ), self::MAX_ATTACHMENTS, $n ); }
		}
		// A rule that forwards all mail would have each of our answers filed, and answered, for good. But whoever puts a new file
		// into one means the file.
		if ( ! $attachment_rows && self::is_ours( $raw_subject ) ) {
			if ( $missed && ! self::is_passed_on( $raw_subject ) ) {   // a person answered it, with a file that did not come in
				/* translators: %s: names of files, each with why it is not there */
				return self::refused( $msg, 'rejected', 'an answer to one of the Vault\'s own, with a file that is not taken', sprintf( __( 'Attachments NOT filed: %s', 'zorderz' ), implode( '; ', $missed ) ) );
			}
			return self::quiet( 'one of the Vault\'s own answers, sent back' );
		}
		$notes = $lacks; // what the sender has to know beside "it is filed"
		/* translators: %s: names of files, each with why it is not there */
		if ( $missed ) { $notes[] = sprintf( __( 'Attachments NOT filed: %s', 'zorderz' ), implode( '; ', $missed ) ); }
		if ( $open ) {
			$notes[] = sprintf( $is_private_mail || $is_transcript_mail
				/* translators: %s: names of files */
				? __( 'Not Private: %s. It was in the Vault already, as an ordinary document.', 'zorderz' )
				/* translators: %s: names of files */
				: __( 'Not for administrators only: %s. It was in the Vault already, as an ordinary document.', 'zorderz' ), implode( ', ', $open ) );
		}
		/* translators: %s: names of files */
		if ( $known ) { $notes[] = sprintf( __( 'In the Vault already, so not filed again: %s.', 'zorderz' ), implode( ', ', $known ) ); }
		/* translators: %s: names of files */
		if ( $closed ) { $notes[] = sprintf( __( 'Not filed: %s. It is in the Vault already, but not open to everybody. An administrator can change that.', 'zorderz' ), implode( ', ', $closed ) ); }
		/* translators: %s: names of files */
		if ( $pictures ) { $notes[] = sprintf( __( 'Not Private: %s. A picture is no transcript, and the team can open it.', 'zorderz' ), implode( ', ', $pictures ) ); }

		// ── 5. Here already? ──────────────────────────────────────
		// Known by who sent it, its subject, its words, and what is in its files; not by when it came. One that was filed without a
		// file is another than the whole one.
		$file_hash  = hash( 'sha256', implode( "\n", array( strtolower( $from_email ), $raw_subject, $body_text, implode( '|', $files ) ) ) );
		$confirm    = array( 'to' => $from_email, 'name' => $forwarder_name, 'attachments' => array_values( wp_list_pluck( $attachment_rows, 'filename' ) ), 'notes' => $notes, 'mid' => $ref );
		$provenance = 'Email correspondence forwarded to the Knowledge Vault by '
			. $forwarder_name . ' (' . $from_email . ') on ' . $received_local
			. ( '' !== $raw_subject ? '. Original subject: ' . $raw_subject : '' ) . '.';
		$own        = self::made_before( $ref );
		if ( $own ) {
			// This letter made it, and the server stopped behind it.
			if ( 'pending' === $own['status'] || ( ! empty( $own['is_private'] ) && ! get_transient( 'zkv_told_' . (int) $own['id'] ) ) ) {   // a Private one is never read, so nothing on it says whether its sender knows
				self::queue_notify( array( (int) $own['id'] => $confirm ) );
				wp_schedule_single_event( time(), 'zkv_process_pending_doc', array( (int) $own['id'] ) );
			}
			return self::result( 'stored', '', (int) $own['id'], $own['title'] );
		}
		$existing = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, title, status FROM {$wpdb->prefix}zkv_documents WHERE file_hash = %s LIMIT 1",
			$file_hash
		), ARRAY_A );
		if ( $existing && self::read_again( $existing ) ) {   // the usual email about it follows
			self::queue_notify( array( (int) $existing['id'] => $confirm ) );
			return self::result( 'duplicate', '', (int) $existing['id'], $existing['title'] );
		}
		if ( $existing ) {
			self::send_mail( $from_email, self::subjects()['known'], array_merge(
				/* translators: %s: a document's title */
				array( sprintf( __( 'This email is already in the Knowledge Vault as "%s", so nothing new was created.', 'zorderz' ), $existing['title'] ) ),
				$notes ?: array( __( 'Nothing to do: it is already remembered.', 'zorderz' ) )
			) );
			return self::result( 'duplicate', '', (int) $existing['id'], $existing['title'] );
		}

		if ( '' === trim( $body_text ) && empty( $attachment_rows ) && ! $known && ! $open && ! $closed ) {
			return self::refused( $msg, 'rejected', 'empty email (no body text, no storable attachments)', $attachment_notes
				/* translators: %s: names of files, each with what became of it */
				? sprintf( __( 'It has no text, and none of its files is new here: %s.', 'zorderz' ), implode( '; ', $attachment_notes ) )
				: __( 'There is no text in it, and no file.', 'zorderz' ) );
		}
		if ( '' === trim( $body_text ) ) {
			$body_text = '(No body text: this email carried only the attached file' . ( count( $atts ) > 1 ? 's' : '' ) . '.)';
		}

		// ── 6. Compose the stored document text ───────────────────
		$header_lines   = array();
		$header_lines[] = 'FORWARDED EMAIL: filed to the Knowledge Vault';
		$header_lines[] = 'Forwarded by: ' . $forwarder_name . ' <' . $from_email . '>';
		$header_lines[] = 'Received: ' . $received_local;
		if ( '' !== $raw_subject ) {
			$header_lines[] = 'Subject: ' . $raw_subject;
		}
		if ( ! empty( $attachment_notes ) ) {
			$header_lines[] = 'Attachments: ' . implode( '; ', $attachment_notes );
		}
		$doc_text = implode( "\n", $header_lines ) . "\n\n────────────────────────\n\n" . $body_text;

		// ── 7. Write the .txt into the protected vault dir ────────
		if ( function_exists( 'zkv_create_secure_vault_dir' ) ) {
			zkv_create_secure_vault_dir();
		}
		$safe_name = sanitize_file_name( mb_strlen( $title, 'UTF-8' ) > 150 ? 'message' : $title ); // the whole subject or none: the Ai reads this name, and half a person's name is not coded
		$filename  = current_time( 'Y-m-d' ) . '-email-' . ( $safe_name ?: 'message' ) . '.txt';
		$file_path = ZKV_VAULT_DIR . '/' . ZKV_File_Names::random_name( $filename ); // a random name
		if ( false === file_put_contents( $file_path, $doc_text ) ) {
			return self::refused( $msg, 'failed', 'could not write email text to the vault directory', self::wrong_here() );
		}

		// ── 8. Insert the document row (owner = the forwarder) ────
		$inserted = $wpdb->insert( $wpdb->prefix . 'zkv_documents', array(
			'attachment_id' => 0,
			'uploaded_by'   => (int) $user->ID,
			'slug'          => '',
			'title'         => $title,
			'original_name' => $filename, // the readable name; the file itself has a random one
			'mime_type'     => 'text/plain',
			'file_size'     => strlen( $doc_text ),
			'file_url'      => $file_path,
			'file_hash'     => $file_hash,
			'source_type'   => 'email',
			'description'   => 'Email correspondence, forwarded by ' . $forwarder_name,
			'user_context'  => $provenance,
			'category_id'   => null, // the Ai picks one
			'status'        => 'pending',
			'visibility'    => $visibility,
			'is_private'    => $is_private_mail ? 1 : 0,
			'transcript_status' => $is_transcript_mail ? 'detected' : '',
			'letter'        => $ref,
			'version'       => 1,
			'created_at'    => current_time( 'mysql' ),
			'updated_at'    => current_time( 'mysql' ),
		) );

		if ( false === $inserted ) {
			@unlink( $file_path );
			return self::refused( $msg, 'failed', 'could not create the document record', self::wrong_here() );
		}
		$doc_id = (int) $wpdb->insert_id;

		// Slug (uniqueness needs the id).
		if ( function_exists( 'zkv_generate_slug' ) ) {
			$wpdb->update( $wpdb->prefix . 'zkv_documents',
				array( 'slug' => zkv_generate_slug( $title, $doc_id ) ),
				array( 'id' => $doc_id ), array( '%s' ), array( '%d' )
			);
		}

		// A [private] email is encrypted now, not when the indexing job runs; if that fails nothing stays.
		if ( $is_private_mail && class_exists( 'ZKV_Private' ) ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zkv_documents WHERE id = %d", $doc_id ), ARRAY_A );
			if ( ! $row || true !== ZKV_Private::finish_private( $row ) ) {
				$wpdb->delete( $wpdb->prefix . 'zkv_index', array( 'document_id' => $doc_id ), array( '%d' ) );
				$wpdb->delete( $wpdb->prefix . 'zkv_documents', array( 'id' => $doc_id ), array( '%d' ) );
				@unlink( $file_path );
				return self::refused( $msg, 'failed', 'could not encrypt the [private] email', self::wrong_here() );
			}
		}

		// ── 9. Queue the forwarder's confirmation + schedule indexing ─
		self::queue_notify( array( $doc_id => $confirm ) );
		wp_schedule_single_event( time(), 'zkv_process_pending_doc', array( $doc_id ) );

		// For the log.
		$wpdb->insert( $wpdb->prefix . 'zkv_access_log', array(
			'user_id'     => (int) $user->ID,
			'action'      => 'email_ingest',
			'document_id' => $doc_id,
			'context'     => 'mail-in',
			'created_at'  => current_time( 'mysql' ),
		) );

		return self::result( 'stored', implode( ' ', $short ), $doc_id, $title );
	}

	// ──────────────────────────────────────────────────────────────
	//  Who wrote it, and what they are told
	// ──────────────────────────────────────────────────────────────

	/**
	 * Did a program write this letter: an out-of-office message, a notice that something could not be delivered? Messages knows
	 * them, in many languages; without it the head of the letter says so.
	 */
	public static function by_a_machine( array $msg ): bool {
		if ( class_exists( 'ZIM_Email_Reply' ) && method_exists( 'ZIM_Email_Reply', 'is_automatic' ) ) {
			return (bool) ZIM_Email_Reply::is_automatic( $msg );
		}
		foreach ( (array) ( $msg['internetMessageHeaders'] ?? array() ) as $h ) {
			$name = strtolower( trim( (string) ( $h['name'] ?? '' ) ) );
			$is   = strtolower( trim( (string) ( $h['value'] ?? '' ) ) );
			if ( ( 'auto-submitted' === $name && '' !== $is && 0 !== strpos( $is, 'no' ) ) || ( 'precedence' === $name && in_array( $is, array( 'auto_reply', 'bulk', 'junk' ), true ) )
				|| in_array( $name, array( 'x-autoreply', 'x-autorespond' ), true ) ) { return true; }
		}
		return 1 === preg_match( '/^(?:mailer-daemon|postmaster)@/i', (string) ( $msg['from']['emailAddress']['address'] ?? '' ) );
	}

	/** The address a letter says it comes from, as it stands there. */
	public static function address_of( array $msg ): string {
		foreach ( array( 'from', 'sender' ) as $k ) {
			$a = $msg[ $k ]['emailAddress']['address'] ?? '';
			if ( is_string( $a ) && '' !== $a ) { return trim( $a ); }
		}
		return '';
	}

	/** Would a letter from this address be filed? */
	public static function may_file( string $address ): bool {
		$who = self::account( $address );
		return is_object( $who ) && ZKV_ACL::may_upload( (int) $who->ID );
	}

	/** The account behind an address, or why there is none that may file. */
	private static function account( string $address ) {
		$email = sanitize_email( $address );
		if ( '' === $email ) { return 'no sender address'; }
		// "kay@peopleö.example" is not kay@people.example, though cleaning makes it so.
		$user = 0 === strcasecmp( trim( $address ), $email ) ? get_user_by( 'email', $email ) : false;
		if ( ! $user ) { return 'the sender has no account here: ' . $email; }
		if ( in_array( 'zdz_general', (array) $user->roles, true ) || ( class_exists( 'ZKV_ACL' ) && ZKV_ACL::is_shared_device( $user ) ) ) { return 'the shared device files nothing'; }
		if ( get_user_meta( $user->ID, 'zdz_inactive', true ) || ( ! user_can( $user->ID, 'zdz_access_app' ) && ! user_can( $user->ID, 'manage_options' ) ) ) { return 'the sender may not use this site any more'; }
		return $user;
	}

	/** Who sent it: { the account, or null; the address; the name beside it; why it is nobody who may file }. */
	private static function sender( array $msg ): array {
		$who  = self::account( self::address_of( $msg ) );
		$name = sanitize_text_field( $msg['from']['emailAddress']['name'] ?? ( $msg['sender']['emailAddress']['name'] ?? '' ) );
		return array( is_object( $who ) ? $who : null, sanitize_email( self::address_of( $msg ) ), $name, is_object( $who ) ? '' : $who );
	}

	/**
	 * Is it an answer to a direct message? Its address (<mailbox>+dm-...) says so, or the mark that our email carries in its words,
	 * whether the rest of them is whole or damaged. Messages is asked too: it may know more.
	 */
	public static function is_answer( $msg ): bool {
		if ( ! is_array( $msg ) ) { return false; }
		foreach ( array( 'toRecipients', 'ccRecipients' ) as $k ) {
			foreach ( (array) ( $msg[ $k ] ?? array() ) as $r ) {
				if ( false !== stripos( (string) ( $r['emailAddress']['address'] ?? '' ), self::ANSWER_TAG ) ) { return true; }
			}
		}
		$words = (string) ( $msg['body']['content'] ?? '' );
		// A mail program may write the mark's signs as codes, or put a tag into the middle of it.
		if ( false !== strpos( $words, self::ANSWER_MARK ) || false !== strpos( html_entity_decode( wp_strip_all_tags( $words ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), self::ANSWER_MARK ) ) { return true; }
		return class_exists( 'ZIM_Email_Reply' ) && ZIM_Email_Reply::message_is_dm_reply( $msg );
	}

	/** The subjects of our answers. The words a new one gets here, is_ours() knows. */
	private static function subjects(): array {
		return array(
			/* translators: %s: a document's title */
			'filed'  => __( 'Knowledge Vault · filed: %s', 'zorderz' ),
			'known'  => __( 'Knowledge Vault: already filed', 'zorderz' ),
			'not'    => __( 'Knowledge Vault: not filed', 'zorderz' ),
			'unread' => __( 'Knowledge Vault: saved, but not read yet', 'zorderz' ),
			'answer' => __( 'Your answer to a message was not delivered', 'zorderz' ),
		);
	}

	/** Is this the subject of one of our own answers, with whatever a mail program put before it? In the site's language, or as they ship. */
	private static function is_ours( string $subject ): bool {
		foreach ( array_merge( array_values( self::subjects() ), array( 'Knowledge Vault · filed: %s', 'Knowledge Vault: already filed', 'Knowledge Vault: not filed', 'Knowledge Vault: saved, but not read yet', 'Your answer to a message was not delivered' ) ) as $s ) {
			$parts = array_map( 'trim', explode( '%s', $s ) );
			usort( $parts, static function ( $a, $b ) { return strlen( $b ) <=> strlen( $a ); } );
			if ( strlen( $parts[0] ) > 8 && false !== mb_stripos( $subject, $parts[0], 0, 'UTF-8' ) ) { return true; }
		}
		return false;
	}

	/** Was one of our emails passed on, by a person or by a rule, and not answered? PURE. */
	private static function is_passed_on( string $subject ): bool {
		return 1 === preg_match( '/^\s*(?:fwd?|wg|tr|rv|enc|i|vb|vl|doorst|pd|ilt|továbbítás|転送|转发|轉寄)\s*[:：]/iu', $subject );
	}

	/** An answer to a direct message that nobody could take: whoever of us wrote it hears of it. */
	private static function tell_undelivered( array $msg ): void {
		list( $user ) = self::sender( $msg );
		$subject      = sanitize_text_field( (string) ( $msg['subject'] ?? '' ) );
		// Our own email about a direct message, forwarded by a rule: nobody has answered anything.
		if ( ! $user || self::by_a_machine( $msg ) || self::is_passed_on( $subject ) ) { return; }
		self::send_mail( $user->user_email, self::subjects()['answer'], array(
			__( 'Your answer by email to a direct message could not be put into the conversation. Please write it in the app.', 'zorderz' ),
		) );
	}

	/** Tell the person who sent a letter that it was not filed, and why. Nobody without an account here, not the shared device, and no program. */
	public static function tell_refused( array $msg, string $why ): void {
		list( $user, $email ) = self::sender( $msg );
		if ( ! $user || self::by_a_machine( $msg ) ) { return; }
		$title = self::clean_subject( sanitize_text_field( (string) ( $msg['subject'] ?? '' ) ) );
		self::send_mail( $email, self::subjects()['not'], array(
			/* translators: %s: an email's subject, or when it came */
			sprintf( __( 'Your email "%s" was not filed in the Knowledge Vault.', 'zorderz' ), '' !== $title ? $title : self::format_received( (string) ( $msg['receivedDateTime'] ?? '' ) ) ),
			$why,
		) );
	}

	/** Not filed: for the log ($reason) and for the person ($why). The mailbox hands no letter here twice that was refused. */
	private static function refused( array $msg, string $status, string $reason, string $why ): array {
		self::tell_refused( $msg, $why );
		return self::result( $status, $reason );
	}

	private static function wrong_here(): string {
		return __( 'Something went wrong on the server. Send it again later, or ask an administrator.', 'zorderz' );
	}

	/** What Messages said about a letter that answers one of its emails. One that could not be placed goes into Messages' own folder. */
	public static function answered( array $r ): array {
		if ( ! empty( $r['ok'] ) ) {
			return self::result( 'messaging', 'posted into DM' );
		}
		return array( 'folder' => ZIM_Email_Reply::FOLDER_FAILED, 'quiet' => ! empty( $r['quiet'] ) ) + self::result( 'messaging_failed', $r['reason'] ?? 'DM reply unroutable' );
	}

	/** The document that this same letter, or this file of it, made when it was begun before. */
	private static function made_before( string $letter ): array {
		global $wpdb;
		if ( '' === $letter ) { return array(); }
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, title, status, is_private FROM {$wpdb->prefix}zkv_documents WHERE letter = %s LIMIT 1", $letter ), ARRAY_A );
		return is_array( $row ) ? $row : array();
	}

	/**
	 * A document that is there, but that the Ai could not read, is read once more when it is sent again.
	 *
	 * @param array $doc id, status
	 */
	private static function read_again( array $doc ): bool {
		if ( 'failed' !== $doc['status'] ) { return false; }
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'zkv_documents', array( 'status' => 'pending', 'processing_error' => null, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => (int) $doc['id'] ) );
		wp_schedule_single_event( time(), 'zkv_process_pending_doc', array( (int) $doc['id'] ) );
		return true;
	}

	// ──────────────────────────────────────────────────────────────
	//  Attachments
	// ──────────────────────────────────────────────────────────────

	/** A file that is not stored: why, for the document and for whoever sent it. */
	private static function not_stored( string $why ): array {
		return array( 'doc_id' => 0, 'note' => 'not stored (' . $why . ')', 'why' => $why );
	}

	/** Why a file is not wanted (it is none, or its ending or its size); '' when it is. */
	private static function not_wanted( array $att ): string {
		if ( ! empty( $att['no_file'] ) ) { return (string) $att['no_file']; }
		$name = sanitize_file_name( $att['name'] ?: 'attachment' );
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( '' === $ext ) { return __( 'its name has no ending, such as .pdf', 'zorderz' ); }
		/* translators: %s: a file's ending */
		if ( '' === self::mime_of( $name ) ) { return sprintf( __( 'file type .%s not allowed', 'zorderz' ), $ext ); }
		return $att['size'] > ZKV_MAX_UPLOAD_BYTES ? self::too_large() : '';
	}

	private static function too_large(): string {
		/* translators: %s: a size, like 50 MB */
		return sprintf( __( 'exceeds %s', 'zorderz' ), size_format( ZKV_MAX_UPLOAD_BYTES ) );
	}

	/**
	 * Store one email attachment as its own vault document.
	 *
	 * @param string $letter Which letter's file it is, and which of them: the document keeps it (made_before()).
	 * @return array{doc_id:int,note:string} and, each where it applies:
	 *         why     it is not stored, and this is the reason; later: Microsoft did not give it this time
	 *         hash    of its contents
	 *         read    it is to be read now
	 *         here    it is in the Vault already; again: its doc id, when it is read once more
	 *         open    it is there for more people than this email wants; closed: for fewer
	 *         picture it came with a transcript, and the team sees it
	 */
	private static function store_attachment( $mid, $att, $user, $forwarder_name, $from_email, $email_title, $received_local, $visibility, $is_private = false, string $letter = '' ) {
		global $wpdb;

		$no = self::not_wanted( $att );
		if ( '' !== $no ) { return self::not_stored( $no ); }
		$name = sanitize_file_name( $att['name'] ?: 'attachment' );
		// By its ending, not as the sender's mail program calls it: a PDF that is called "octet-stream" is not read, and a text that
		// calls itself a web page would be handed out as one.
		$mime  = self::mime_of( $name );
		$bytes = ZKV_Mailbox::attachment_bytes( $mid, $att['id'] );
		if ( null === $bytes ) { return array( 'later' => true ) + self::not_stored( __( 'Microsoft did not give it', 'zorderz' ) ); }
		if ( '' === $bytes ) { return self::not_stored( __( 'it is empty', 'zorderz' ) ); }
		if ( strlen( $bytes ) > ZKV_MAX_UPLOAD_BYTES ) { return self::not_stored( self::too_large() ); }

		// The email's title stays out of a picture that came with a private transcript: the team can open that one, and search in this.
		$shown     = 'transcript_private' === $visibility && 0 === strpos( $mime, 'image/' );
		$context   = 'Attachment from ' . ( $shown ? 'an email' : 'the email "' . $email_title . '"' ) . ' forwarded to the Knowledge Vault by '
			. $forwarder_name . ' (' . $from_email . ') on ' . $received_local . '.';
		$file_hash = hash( 'sha256', $bytes );
		$own       = self::made_before( $letter );
		if ( $own ) {
			// This letter filed it, and was not finished.
			if ( 'pending' === $own['status'] ) { wp_schedule_single_event( time() + 5, 'zkv_process_pending_doc', array( (int) $own['id'] ) ); }
			return array( 'doc_id' => (int) $own['id'], 'note' => 'stored in the vault', 'hash' => $is_private ? '' : $file_hash, 'read' => (int) ( 'pending' === $own['status'] ), 'picture' => (int) $shown );
		}

		// The same file again is one document.
		$existing  = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, title, status, visibility FROM {$wpdb->prefix}zkv_documents WHERE file_hash = %s LIMIT 1",
			$file_hash
		), ARRAY_A );
		if ( $existing ) {
			// To read it is to send it to the Ai, and to open it to the search: not for an email that wants it Private, or for other people.
			$shut  = $visibility === $existing['visibility'] && 'transcript_private' === $visibility && '' === ZKV_ACL::title_for( (int) $user->ID, (int) $existing['id'] );   // somebody else's: Private to them
			$read  = ! $is_private && ! $shut && $visibility === $existing['visibility'] && self::read_again( $existing );
			$known = in_array( $existing['visibility'], array( 'all_employees', 'admin_only' === $visibility ? 'admin_only' : 'all_employees' ), true ); // else its title is not for everybody who reads this email
			return array(
				'doc_id' => 0,
				'note'   => 'already in the vault' . ( $known ? ' as "' . $existing['title'] . '"' : '' ),
				'hash'   => $is_private ? '' : $file_hash,
				'here'   => 1,
				'read'   => (int) $read,
				'again'  => $read ? (int) $existing['id'] : 0,
				// of a Private one no mark of its content is kept, so what is found is an ordinary one
				'open'   => (int) ( $is_private || ( 'all_employees' !== $visibility && 'all_employees' === $existing['visibility'] ) ),
				'closed' => (int) ( $shut || ( 'all_employees' !== $existing['visibility'] && $visibility !== $existing['visibility'] ) ),
			);
		}

		if ( function_exists( 'zkv_create_secure_vault_dir' ) ) {
			zkv_create_secure_vault_dir();
		}
		$file_path = ZKV_VAULT_DIR . '/' . ZKV_File_Names::random_name( $name ); // a random name; the row keeps $name
		if ( false === file_put_contents( $file_path, $bytes ) ) {
			return self::not_stored( __( 'it could not be written', 'zorderz' ) );
		}

		$title = pathinfo( $name, PATHINFO_FILENAME );
		$title = ucwords( trim( preg_replace( '/\s+/', ' ', str_replace( array( '-', '_' ), ' ', $title ) ) ) );

		// [transcript] holds for the attachments too, since the transcript is often one of them. A picture is none: it is filed
		// like any other document.
		$att_visibility = $visibility;
		$att_tstatus    = '';
		if ( 'transcript_private' === $visibility ) {
			if ( 0 === strpos( (string) $mime, 'image/' ) ) {
				$att_visibility = 'all_employees';
			} else {
				$att_tstatus = 'detected';
			}
		}

		$inserted = $wpdb->insert( $wpdb->prefix . 'zkv_documents', array(
			'attachment_id' => 0,
			'uploaded_by'   => (int) $user->ID,
			'slug'          => '',
			'title'         => $title ?: $name,
			'original_name' => $name,
			'mime_type'     => $mime,
			'file_size'     => strlen( $bytes ),
			'file_url'      => $file_path,
			'file_hash'     => $file_hash,
			'source_type'   => 'email',
			'description'   => 'Email attachment, forwarded by ' . $forwarder_name,
			'user_context'  => $context,
			'category_id'   => null, // the Ai picks one
			'status'        => 'pending',
			'visibility'    => $att_visibility,
			'is_private'    => ( $is_private && '' === $att_tstatus ) ? 1 : 0,
			'transcript_status' => $att_tstatus,
			'letter'        => $letter,
			'version'       => 1,
			'created_at'    => current_time( 'mysql' ),
			'updated_at'    => current_time( 'mysql' ),
		) );

		if ( false === $inserted ) {
			@unlink( $file_path );
			return self::not_stored( __( 'its record could not be saved', 'zorderz' ) );
		}
		$doc_id = (int) $wpdb->insert_id;

		if ( function_exists( 'zkv_generate_slug' ) ) {
			$wpdb->update( $wpdb->prefix . 'zkv_documents',
				array( 'slug' => zkv_generate_slug( $title ?: $name, $doc_id ) ),
				array( 'id' => $doc_id ), array( '%s' ), array( '%d' )
			);
		}

		// A [private] attachment is encrypted now, not when the indexing job runs; on failure nothing stays.
		if ( $is_private && '' === $att_tstatus && class_exists( 'ZKV_Private' ) ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zkv_documents WHERE id = %d", $doc_id ), ARRAY_A );
			if ( ! $row || true !== ZKV_Private::finish_private( $row ) ) {
				$wpdb->delete( $wpdb->prefix . 'zkv_index', array( 'document_id' => $doc_id ), array( '%d' ) );
				$wpdb->delete( $wpdb->prefix . 'zkv_documents', array( 'id' => $doc_id ), array( '%d' ) );
				@unlink( $file_path );
				return self::not_stored( __( 'it could not be encrypted', 'zorderz' ) );
			}
		}

		wp_schedule_single_event( time() + 5, 'zkv_process_pending_doc', array( $doc_id ) );

		// (of a Private one no mark of its content is kept, not even until the letter is done)
		return array( 'doc_id' => $doc_id, 'note' => 'stored in the vault', 'hash' => $is_private ? '' : $file_hash, 'read' => 1, 'picture' => (int) ( $att_visibility !== $visibility ) );
	}

	// ──────────────────────────────────────────────────────────────
	//  Indexer callbacks (deterministic tag + forwarder notification)
	// ──────────────────────────────────────────────────────────────

	/**
	 * A document of an email has been read: put the "Email Correspondence" tag and the sender into what the search reads, and
	 * write to the person who sent it. Read again later, the tag is there already and nobody is written to twice.
	 *
	 * @param int   $document_id
	 * @param array $doc Document row as loaded at the START of indexing.
	 */
	public static function after_indexed( $document_id, $doc ) {
		if ( empty( $doc['source_type'] ) || 'email' !== $doc['source_type'] ) {
			return;
		}
		global $wpdb;

		// The tag and the sender.
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, tags, search_text FROM {$wpdb->prefix}zkv_index WHERE document_id = %d AND is_current = 1 ORDER BY id DESC LIMIT 1",
			(int) $document_id
		), ARRAY_A );

		if ( $row ) {
			$tags = (string) $row['tags'];
			if ( false === stripos( $tags, self::TAG_LABEL ) ) {
				$tags = '' === trim( $tags ) ? self::TAG_LABEL : $tags . ', ' . self::TAG_LABEL;
				$tags = substr( $tags, 0, 500 ); // column is varchar(500)
			}
			$search = (string) $row['search_text'];
			$extra  = self::TAG_LABEL . ' ' . (string) ( $doc['user_context'] ?? '' );
			if ( false === stripos( $search, self::TAG_LABEL ) ) {
				$search .= ' ' . $extra;
			}
			$wpdb->update( $wpdb->prefix . 'zkv_index',
				array( 'tags' => $tags, 'search_text' => $search ),
				array( 'id' => (int) $row['id'] ),
				array( '%s', '%s' ), array( '%d' )
			);
		}

		// The email about it, the first time only.
		$notify = self::pop_notify( $document_id );
		if ( empty( $notify['to'] ) ) {
			return;
		}

		$final = $wpdb->get_row( $wpdb->prepare(
			"SELECT d.title, d.slug, d.visibility, d.is_private, d.processing_error, c.label AS category_label
			 FROM {$wpdb->prefix}zkv_documents d
			 LEFT JOIN {$wpdb->prefix}zkv_categories c ON d.category_id = c.id
			 WHERE d.id = %d",
			(int) $document_id
		), ARRAY_A );
		if ( ! $final ) {
			return;
		}
		$note = (string) $final['processing_error'];   // nothing in it could be opened, or only some of its parts were read
		if ( ! empty( $notify['file_of'] ) ) {          // a file that was read is named in the email's own answer
			if ( '' !== $note ) { self::file_not_read( $notify, $doc, $note ); }
			return;
		}

		$lines   = array();
		$lines[] = 'Filed in the Knowledge Vault: "' . $final['title'] . '"';
		if ( ! empty( $final['is_private'] ) ) {
			set_transient( 'zkv_told_' . (int) $document_id, 1, 2 * DAY_IN_SECONDS );   // for a look that was stopped before it had finished with the letter
			$lines[] = 'Kept Private: never sent to an Ai service, stored encrypted · Tagged: ' . self::TAG_LABEL;
		} else {
			$lines[] = 'Category: ' . ( $final['category_label'] ?: 'General' ) . ' (Ai-chosen) · Tagged: ' . self::TAG_LABEL;
		}
		if ( 'admin_only' === $final['visibility'] ) {
			$lines[] = 'Visibility: Admin only';
		}
		if ( ! empty( $notify['attachments'] ) ) {
			$lines[] = 'Attachments also filed: ' . implode( ', ', (array) $notify['attachments'] );
		}
		/* translators: %s: why */
		if ( '' !== $note ) { $lines[] = sprintf( __( 'Not all of it was read: %s', 'zorderz' ), $note ); }
		$lines = array_merge( $lines, (array) ( $notify['notes'] ?? array() ) );
		// A private transcript: say who can open it.
		if ( 'transcript_private' === ( $final['visibility'] ?? '' ) ) {
			$lines[] = 'Visibility: PRIVATE TRANSCRIPT. Only you can open it until you confirm, in the Knowledge app, which of its speakers may.';
			$lines[] = 'Nobody else finds it in the search or in the chat.';
		} else {
			if ( ! empty( $final['slug'] ) ) {
				$lines[] = 'View it: ' . home_url( '/vault/' . $final['slug'] );
			}
			$lines[] = '';
			$lines[] = empty( $final['is_private'] ) ? 'It is now searchable in the Knowledge app and available to the assistant.'
				: 'It is found in the Knowledge app by its title. The assistant does not see it.';
		}

		self::send_mail( $notify['to'], sprintf( self::subjects()['filed'], $final['title'] ), $lines );
	}

	/**
	 * Reading it failed: the person is told instead of left waiting. The document stays, marked as failed, and an
	 * administrator can have it read again.
	 */
	public static function after_failed( $document_id, $doc, $error ) {
		if ( empty( $doc['source_type'] ) || 'email' !== $doc['source_type'] ) {
			return;
		}
		$notify = self::pop_notify( $document_id );
		if ( empty( $notify['to'] ) ) {
			return;
		}
		if ( ! empty( $notify['file_of'] ) ) {
			self::file_not_read( $notify, $doc, (string) $error );
			return;
		}
		$files = (array) ( $notify['attachments'] ?? array() );
		self::forget_files( (string) ( $notify['mid'] ?? '' ) );
		self::send_mail( $notify['to'], self::subjects()['unread'], array_merge( array(
			'Your forwarded email "' . ( $doc['title'] ?? '' ) . '" was received and saved, but the Ai could not read it:',
			$error,
			'',
			( $files ? 'Its files are saved too (' . implode( ', ', $files ) . '). Look in the Knowledge app whether they were read. ' : '' )
				. 'Open it in the Knowledge app and press "Read it again", or ask an administrator.',
		), (array) ( $notify['notes'] ?? array() ) ) );
	}

	/** A file of an email was not read, or not all of it: one word for all files of that email. */
	private static function file_not_read( array $notify, $doc, string $why ): void {
		$name = (string) ( $doc['original_name'] ?? '' );
		$help = __( 'Open it in the Knowledge app and press "Read it again", or ask an administrator.', 'zorderz' );
		if ( preg_match( '/\.(doc|xls|rtf)$/i', $name ) ) {
			$help = __( 'Save it as .docx, .xlsx, or PDF, and send that.', 'zorderz' );
		} elseif ( 0 === strpos( $why, ZKV_Indexer::NOT_OPENED ) ) {   // to read it again would give the same
			$help = __( 'Send it in another form: as a PDF, or a photo as a JPEG.', 'zorderz' );
		}
		self::forget_files( (string) $notify['file_of'][1] );
		self::send_mail( $notify['to'], self::subjects()['unread'], array(
			/* translators: 1: an email's title, 2: a file's name */
			sprintf( __( 'Your email "%1$s" came with "%2$s". It is saved, but it was not read, or not all of it:', 'zorderz' ), $notify['file_of'][0], $name ),
			$why,
			'',
			$help,
			__( 'If more files came with it, look in the Knowledge app whether they were read.', 'zorderz' ),
		) );
	}

	/** Whoever has heard of one trouble with an email need not hear of each of its files. */
	private static function forget_files( string $mid ): void {
		update_option( self::NOTIFY_OPT, array_filter( self::queue(), static function ( $x ) use ( $mid ) { return ! is_array( $x ) || ( $x['file_of'][1] ?? false ) !== $mid; } ), false );
	}

	// ──────────────────────────────────────────────────────────────
	//  Who is waiting to hear about which document
	// ──────────────────────────────────────────────────────────────

	/** As the database has it now: a look and the indexing jobs write it from different requests. */
	private static function queue(): array {
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( self::NOTIFY_OPT, 'options' );
		$q = get_option( self::NOTIFY_OPT, array() );
		return is_array( $q ) ? $q : array();
	}

	/** @param array $new doc id → whom to tell (NOTIFY_OPT). An email and its files are written down at once. */
	private static function queue_notify( array $new ) {
		$q = array_diff_key( self::queue(), $new ) + $new;
		// Never more than 1000.
		if ( count( $q ) > 1000 ) {
			$q = array_slice( $q, -1000, null, true );
		}
		update_option( self::NOTIFY_OPT, $q, false );
	}

	private static function pop_notify( $doc_id ) {
		$q = self::queue();
		if ( empty( $q[ (string) $doc_id ] ) ) {
			return array();
		}
		$entry = $q[ (string) $doc_id ];
		unset( $q[ (string) $doc_id ] );
		update_option( self::NOTIFY_OPT, $q, false );
		return is_array( $entry ) ? $entry : array();
	}

	// ──────────────────────────────────────────────────────────────
	//  Small helpers
	// ──────────────────────────────────────────────────────────────

	/** Strip any pile of Fwd:/FW:/Re:/AW: prefixes off a subject. */
	public static function clean_subject( $subject ) {
		$s = trim( (string) $subject );
		$guard = 0;
		while ( $guard < 10 && preg_match( '/^(fwd?|fw|re|aw)\s*:\s*/i', $s ) ) {
			$s = preg_replace( '/^(fwd?|fw|re|aw)\s*:\s*/i', '', $s );
			$guard++;
		}
		return trim( $s );
	}

	/**
	 * HTML email body → readable plain text.
	 * Kills style/script/head blocks, keeps line structure, decodes entities.
	 */
	public static function html_to_text( $html ) {
		$text = (string) $html;
		$text = preg_replace( '/<(style|script|head|title)\b[^>]*>.*?<\/\1>/is', ' ', $text );
		$text = preg_replace( '/<!--.*?-->/s', ' ', $text );
		$text = preg_replace( '/<br\s*\/?>/i', "\n", $text );
		$text = preg_replace( '/<\/t[dh]>(?=\s*<t[dh]\b)/i', ' | ', $text ); // the cells of a row stand apart
		$text = preg_replace( '/<\/(p|div|tr|li|h[1-6]|blockquote|table)>/i', "\n", $text );
		$text = preg_replace( '/<li\b[^>]*>/i', '- ', $text );
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( array( "\xC2\xA0", "\xE2\x80\x8B" ), array( ' ', '' ), $text ); // nbsp, zero-width
		$text = preg_replace( "/[ \t]+/", ' ', $text );
		$text = preg_replace( "/ *\n */", "\n", $text );
		$text = preg_replace( "/\n{3,}/", "\n\n", $text );
		return trim( $text );
	}

	/** Graph ISO-8601 UTC → site-local human string. */
	private static function format_received( $iso ) {
		if ( '' === $iso ) {
			return current_time( 'M j, Y g:ia' );
		}
		$mysql_gmt = gmdate( 'Y-m-d H:i:s', strtotime( $iso ) );
		$local     = get_date_from_gmt( $mysql_gmt, 'M j, Y g:ia' );
		return $local ?: $mysql_gmt . ' UTC';
	}

	/** A plain email through wp_mail(), from whatever address the site sends as. */
	private static function send_mail( $to, $subject, $lines ) {
		if ( ! is_email( $to ) ) { return; }
		$send = static function () use ( $to, $subject, $lines ) { return wp_mail( $to, $subject, implode( "\n", (array) $lines ) ); };
		if ( is_callable( array( 'ZDZ_Mail_Address', 'from_a_program' ) ) ) { ZDZ_Mail_Address::from_a_program( $send ); } else { $send(); }   // no "out of the office" comes back
	}

	/** Refused, and nobody is told: a stranger's letter, a program's, or our own. It is no trouble either. */
	private static function quiet( string $reason ): array {
		return array( 'quiet' => true ) + self::result( 'rejected', $reason );
	}

	private static function result( $status, $reason = '', $doc_id = 0, $title = '' ) {
		return array( 'status' => $status, 'reason' => $reason, 'doc_id' => $doc_id, 'title' => $title );
	}
}
