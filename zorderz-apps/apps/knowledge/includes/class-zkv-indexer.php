<?php
/**
 * ZKV_Indexer - reads a document's text, asks the Ai what it is, and keeps both for the search.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-zkv-file-text.php';
require_once __DIR__ . '/class-zkv-words.php';

class ZKV_Indexer {

	/** What is said of a document of which nothing could be read, and nothing will be. */
	const NOT_OPENED = 'Nothing in the file could be opened here.';

	public static function process_document( $document_id ) {
		global $wpdb;
		$doc = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}zkv_documents WHERE id = %d", (int) $document_id
		), ARRAY_A );

		if ( ! $doc ) {
			return array( 'success' => false, 'error' => 'Document not found.' );
		}

		// A Private document is never read for an Ai: not its text, its pages, or its name. It is "indexed" from the person's
		// own words only (ZKV_Private::finish_private), which also encrypts its file if it arrived plain (an email, an upload
		// that chose Private). Fails closed: without ZKV_Private there is no indexing at all.
		if ( ! empty( $doc['is_private'] ) ) {
			if ( ! class_exists( 'ZKV_Private' ) ) {
				return array( 'success' => false, 'error' => 'Private documents need ZKV_Private.' );
			}
			$r = ZKV_Private::finish_private( $doc );
			if ( true === $r && class_exists( 'ZKV_Email_Ingest' ) ) {
				ZKV_Email_Ingest::after_indexed( (int) $document_id, $doc );
			}
			return true === $r ? array( 'success' => true, 'synopsis' => '' ) : array( 'success' => false, 'error' => (string) $r );
		}

		// Take the document in one UPDATE that also says "not Private". A "make Private" sets its flag the same way, so of the
		// two only one can go ahead: the other UPDATE matches nothing.
		$claimed = $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->prefix}zkv_documents SET status = 'processing', updated_at = %s WHERE id = %d AND is_private = 0",
			current_time( 'mysql' ), (int) $document_id
		) );
		if ( 1 !== (int) $claimed ) {
			$fresh = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zkv_documents WHERE id = %d", (int) $document_id ), ARRAY_A );
			if ( $fresh && ! empty( $fresh['is_private'] ) && class_exists( 'ZKV_Private' ) ) {
				ZKV_Private::finish_private( $fresh );
				return array( 'success' => true, 'synopsis' => '' );
			}
			if ( ! $fresh ) { return array( 'success' => false, 'error' => 'Document not found.' ); }
		}

		// Its words, uncut, when it has any that read as words; and the same on one line.
		$whole    = self::validate_text_quality( self::extract_full_text( $doc ) );
		$has_text = '' !== $whole;
		$text     = trim( (string) preg_replace( '/\s+/', ' ', $whole ) );

		$api_key = class_exists( 'ZKV_Dashboard' ) ? ZKV_Dashboard::get_poe_api_key() : '';
		if ( ! class_exists( 'ZKV_Dashboard' ) || ! ZKV_Dashboard::ai_ready() ) {
			return self::not_read( (int) $document_id, $doc, $text, 'The Ai is not set up yet. An administrator sets it up under Zorderz → Credentials and Zorderz → Ai usage.' );
		}
		$model = ZKV_Dashboard::get_ai_model(); // the registry's model; '' = none configured

		// No text in it: a PDF of pictures, or a picture. Then its pages are looked at.
		$file_path   = self::resolve_file_path( $doc );
		$page_images = array();
		if ( ! $has_text && '' !== $file_path ) {
			if ( 'application/pdf' === $doc['mime_type'] && class_exists( 'ZKV_PDF_Reader' ) ) {
				$page_images = ZKV_PDF_Reader::extract_page_images( $file_path, self::vision_max_pages(), 1000 );
			} elseif ( 0 === strpos( (string) $doc['mime_type'], 'image/' ) ) {
				$page_images = array_filter( array( self::picture( $file_path ) ) );
			}
			error_log( 'ZKV indexer [' . $document_id . ']: no text; pictures of its pages: ' . count( $page_images ) . '.' );
		}
		if ( ! $has_text && ! $page_images && self::was_read( (int) $document_id ) ) {   // its file cannot be opened: no reason to forget what stood in it
			return self::not_read( (int) $document_id, $doc, '', 'Nothing could be taken out of its file this time.' );
		}

		if ( self::given_up( (int) $document_id ) ) { return self::nothing_kept( (int) $document_id ); }
		self::still_reading( (int) $document_id );   // the pictures of many pages take a while
		$prices = self::has_prices( $doc );
		$how    = array( 'note' => '' );
		if ( $page_images ) {
			// The Ai reads the pictures.
			$content_parts = array();
			foreach ( $page_images as $b64 ) {
				$content_parts[] = array(
					'type'      => 'image_url',
					'image_url' => array( 'url' => 'data:image/jpeg;base64,' . $b64 ),
				);
			}
			$response = ZKV_Dashboard::poe_query( $api_key, array_merge( $content_parts, self::build_prompt( $doc, 'DOCUMENT PAGES ARE PROVIDED AS IMAGES BELOW. Read ALL visible text from the page images and analyze the document thoroughly.' ) ), $model );
		} elseif ( strlen( $whole ) > self::summary_max_chars() ) {
			$response = self::read_in_parts( (int) $document_id, $doc, $whole, $api_key, $model, $how );
			if ( null === $response ) { return self::nothing_kept( (int) $document_id ); }
			if ( ! empty( $how['goes_on'] ) ) { return array( 'success' => true, 'synopsis' => '', 'goes_on' => $how['goes_on'] ); }
		} else {
			// The Ai reads the text (or, without any, the name).
			$response = ZKV_Dashboard::poe_query( $api_key, self::build_prompt( $doc, $has_text ? ZKV_Words::ready( $whole, $prices )
				: 'FILENAME: ' . self::name_for_ai( (string) $doc['original_name'] ) . "\n"
				. 'MIME TYPE: ' . $doc['mime_type'] . "\n"
				. 'FILE SIZE: ' . size_format( (int) $doc['file_size'] ) . "\n"
				. "\nNo text could be read from this file. Say only what its name and type show, and that its text could not be read. Do not guess what is in it: no facts, amounts, or names that the file name does not have." ), $model );
		}

		if ( self::given_up( (int) $document_id ) ) { return self::nothing_kept( (int) $document_id ); }

		if ( strpos( $response, 'Error:' ) === 0 ) {
			return self::not_read( (int) $document_id, $doc, $text, $response );
		}

		// Parse JSON.
		$parsed = ZKV_Dashboard::parse_llm_json( $response );
		if ( ! $parsed || ! is_array( $parsed ) ) {
			return self::not_read( (int) $document_id, $doc, $text, 'The Ai gave no answer that can be used.' );
		}
		$parsed = self::one_answer( array( $parsed ) );   // only what belongs in it, each in its shape
		$note   = (string) ( $how['note'] ?? '' );
		if ( ! $has_text && ! $page_images ) {
			// Nobody saw what is in it: whatever the answer says of that is made up.
			$note                   = self::NOT_OPENED . ' It is filed by its name, and by what was typed with it.';
			$parsed['synopsis']     = $note;
			$parsed['key_facts']    = array();
			$parsed['key_entities'] = array();
			$parsed['tags']         = array();
		}

		// What a person changed while it was being read is theirs.
		$doc = self::as_it_is_now( $doc );
		if ( ! $doc ) { return self::nothing_kept( (int) $document_id ); }

		$synopsis = sanitize_textarea_field( $parsed['synopsis'] );
		$tags     = self::tags_line( $parsed['tags'] );
		$doc_type = self::valid_type( $parsed['document_type'] );
		$ai_title = mb_substr( sanitize_text_field( $parsed['title'] ), 0, 200, 'UTF-8' );   // as long as a person may type one

		// What the search looks through. A title the person chose is kept; the Ai's still helps the search find it.
		$locked      = ! empty( $doc['title_locked'] );
		$search_text = implode( ' ', array_filter( array(
			$locked ? $doc['title'] : ( $ai_title ?: $doc['title'] ), $locked ? $ai_title : '', $has_text || $page_images ? $synopsis : '',
			implode( ', ', array_merge( array(), ...array_values( $parsed['key_entities'] ) ) ), implode( '. ', $parsed['key_facts'] ), $tags,
			$doc['description'] ?? '', $doc['user_context'] ?? '',
		) ) );

		if ( ! self::keep_index( $doc, $parsed, $synopsis, $doc_type, $tags, $search_text, strlen( $response ) ) ) {
			return self::not_read( (int) $document_id, $doc, $text, 'It was read, but what was found in it could not be saved.' );
		}

		// Update document status + Ai title.
		$update = array(
			'status'           => 'indexed',
			'processing_error' => trim( $note . ' ' . ( $how['long'] ?? '' ) ) ?: null,
			'indexed_at'       => current_time( 'mysql' ),
			'updated_at'       => current_time( 'mysql' ),
			'retry_count'      => 0,
		);
		if ( '' !== $ai_title && ! $locked ) { $update['title'] = $ai_title; }   // never over a title a person chose
		$wpdb->update( $wpdb->prefix . 'zkv_documents', $update, array( 'id' => (int) $document_id ) );
		if ( '' === $note ) { self::forget_parts( (int) $document_id ); }   // else the next reading asks for what is missing alone

		// Set Ai-determined category + generate pretty URL slug.
		self::apply_category_and_slug( $document_id, $parsed, empty( $doc['title_locked'] ) ? ( $ai_title ?: $doc['title'] ) : $doc['title'], $doc );

		// Keep the whole text too, so the search finds what the summary leaves out: a price, a dimension, a part number.
		if ( strlen( $text ) > 50 ) {
			self::store_content_chunks( $document_id, $whole, $doc );
		}
		if ( self::given_up( (int) $document_id ) ) { return self::nothing_kept( (int) $document_id ); }   // while that was being saved

		// Private transcripts. One the uploader said is a transcript (transcript_private since the insert) gets its lines, and,
		// the first time, its speakers are proposed to the uploader. Read again later, only its lines are made anew: who may see
		// it was decided by people. An ordinary document that looks like a transcript is only put in the administrators' queue;
		// who sees it does not change here.
		if ( class_exists( 'ZKV_Transcript' ) && class_exists( 'ZKV_ACL' ) ) {
			try {
				if ( ZKV_ACL::is_transcript_visibility( $doc['visibility'] ) ) {
					if ( 'detected' === (string) ( $doc['transcript_status'] ?? '' ) ) {
						// Proposed to the uploader; nobody is let in until they confirm.
						$tr = ZKV_Transcript::stage_pending_confirmation( (int) $document_id, (int) $doc['uploaded_by'] );
						error_log( 'ZKV transcript [' . $document_id . ']: staged → '
							. ( $tr['status'] ?? '?' ) . ' (' . ( ! empty( $tr['detected'] ) ? count( $tr['detected'] ) : 0 ) . ' detected, '
							. ( $tr['lines'] ?? 0 ) . ' lines'
							. ( ! empty( $tr['unmatched'] ) ? ', unmatched: ' . count( $tr['unmatched'] ) : '' ) . ').' );   // how many, not who
					} else {
						ZKV_Transcript::store_lines( (int) $document_id, ZKV_Transcript::build_lines( $doc ) );
					}
				} elseif ( 'transcript' === $doc_type
					|| ( $has_text && ZKV_Transcript::looks_like_transcript( $text ) ) ) {
					ZKV_Transcript::suggest( (int) $document_id,
						'transcript' === $doc_type ? 'ai_document_type' : 'structural', 0 );
				}
			} catch ( \Throwable $e ) {
				error_log( 'ZKV transcript [' . $document_id . ']: pipeline error (non-fatal): ' . $e->getMessage() );
			}
		}

		// The chat's list of documents and its price sources are stale now.
		if ( class_exists( 'ZKV_Bridge' ) ) { ZKV_Bridge::invalidate_cache(); }
		if ( class_exists( 'ZKV_ZANA_Bridge' ) && method_exists( 'ZKV_ZANA_Bridge', 'invalidate_cache' ) ) {
			ZKV_ZANA_Bridge::invalidate_cache();
		}

		// An emailed document: its tag, its sender as search words, and the answer to whoever sent it.
		if ( class_exists( 'ZKV_Email_Ingest' ) ) {
			ZKV_Email_Ingest::after_indexed( (int) $document_id, $doc );
		}

		return array( 'success' => true, 'synopsis' => $synopsis );
	}

	// ──────────────────────────────────────────────────────────────
	//  pdftotext, in one place: whether the host allows exec(), where the
	//  program is (fixed paths first, then the shell's PATH), and how it is
	//  run. A host that blocks exec() gets null, and the browser reads the
	//  PDF instead (ZKV_Dashboard::ajax_browser_chunks()).
	// ──────────────────────────────────────────────────────────────

	/** True when this host lets PHP run exec(). */
	public static function exec_allowed() {
		return function_exists( 'exec' ) && function_exists( 'escapeshellarg' )
			&& ! in_array( 'exec', array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) ), true );
	}

	/**
	 * Absolute path of the pdftotext program, or '' when none is installed.
	 * Fixed locations only; a host that keeps it elsewhere adds the path
	 * with the zkv_pdftotext_paths filter.
	 *
	 * @return string
	 */
	public static function pdftotext_bin() {
		$paths = apply_filters( 'zkv_pdftotext_paths', array( '/usr/bin/pdftotext', '/usr/local/bin/pdftotext', '/bin/pdftotext', '/opt/homebrew/bin/pdftotext', '/opt/local/bin/pdftotext' ) );
		foreach ( (array) $paths as $p ) {
			if ( is_string( $p ) && '' !== $p && '/' === $p[0] && @is_executable( $p ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir may hide the path
				return $p;
			}
		}
		return '';
	}

	/**
	 * Text of a PDF from pdftotext, or null when it cannot run or gives nothing.
	 *
	 * @param string $path PDF on disk.
	 * @param int    $ret  Set to the exit code; -1 when exec() is blocked, 127 when the program is missing.
	 * @return string|null
	 */
	public static function pdftotext( $path, &$ret = null ) {
		$ret = -1;
		if ( ! self::exec_allowed() ) { return null; }
		$bin = self::pdftotext_bin();
		if ( '' === $bin ) { $bin = 'pdftotext'; } // not at a fixed path (or open_basedir hides it): the shell's PATH
		$out = array();
		@exec( escapeshellarg( $bin ) . ' ' . escapeshellarg( (string) $path ) . ' - 2>/dev/null', $out, $ret ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- sentinel:allow both arguments are escapeshellarg()'d; the program is a fixed path or the bare name pdftotext
		return ( 0 === $ret && ! empty( $out ) ) ? implode( "\n", $out ) : null;
	}

	/**
	 * A little of a file's text, for the first look at it before a document exists.
	 *
	 * @param string $file_path Filesystem path.
	 * @param string $mime      MIME type.
	 * @param int    $max_chars Max chars to return (keep small for speed).
	 * @return string Extracted text preview.
	 */
	public static function quick_extract( $file_path, $mime, $max_chars = 4000 ) {
		if ( ! file_exists( $file_path ) ) { return ''; }

		$text = '';
		$ext  = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );

		// Transcripts and captions: the words, without the times.
		$transcript_exts = array( 'srt', 'vtt', 'itt', 'sbv', 'ass', 'ssa', 'sub', 'lrc' );
		if ( in_array( $ext, $transcript_exts, true )
		     || in_array( $mime, array( 'text/vtt', 'application/x-subrip' ), true ) ) {
			$text = self::parse_transcript( ZKV_File_Text::read( $file_path ), $ext );
		} elseif ( in_array( $mime, array( 'text/plain', 'text/markdown', 'text/csv' ), true ) ) {
			$text = ZKV_File_Text::read( $file_path );
		} elseif ( $mime === 'application/json' ) {
			// A transcript as JSON.
			$text = self::parse_json_transcript( ZKV_File_Text::read( $file_path ) );
		} elseif ( $mime === 'application/pdf' ) {
			// Only on hosts that allow exec().
			$pdf = self::pdftotext( $file_path );
			if ( null !== $pdf ) { $text = $pdf; }
			// No text: the caller goes by the file's name. A PDF's text is never guessed from its bytes; fonts inside it make
			// that unreadable, which misleads the Ai more than no text does.
		} elseif ( ZKV_File_Text::is_word( (string) $mime ) || ZKV_File_Text::is_workbook( (string) $mime ) ) {
			$text = ZKV_File_Text::office( $file_path, (string) $mime );
		}
		// A picture, or a kind nobody reads here: no words, and the caller looks at the picture itself.

		$whole = strlen( $text ) <= $max_chars;
		return ZKV_Words::ready( $whole ? $text : mb_strcut( $text, 0, $max_chars, 'UTF-8' ), false, false, ! $whole );   // not cut through a letter, a name, or a row
	}

	/** The question about one document, in parts: this app's own instructions, and what is the vault's and the document's. */
	private static function build_prompt( $doc, $text ) {
		// What is in each category already, so the Ai can put it with its like.
		$cat_context = self::build_category_context();

		// Who it is for, from the Business Profile.
		$biz = function_exists( 'zkv_business_descriptor' ) ? zkv_business_descriptor() : 'the business';

		// Was there little or no text?
		$text_len = strlen( trim( $text ) );
		$extraction_note = '';
		if ( $text_len < 100 || strpos( $text, 'FILENAME:' ) === 0 ) {
			// Then a title and a short summary from the name alone, saying that the text could not be read, and no facts: a guess
			// at what such a document usually says is worse than none.
			$extraction_note = '

NOTE: The document text could not be extracted (often embedded-font encoding in a PDF). Base the title and a brief synopsis on the filename and metadata alone, and state in the synopsis that the full text was not available. Do NOT invent facts, prices, names or figures that are not present — return an empty key_facts list rather than guessing.';
		} elseif ( $text_len < 500 ) {
			$extraction_note = '

NOTE: Only partial text was extracted. Use the filename and metadata to supplement your analysis, and do not invent facts beyond what the text supports.';
		}

		$ours = array( 'type' => 'text', 'company' => true );
		return array( $ours + array( 'text' => 'You are a document indexer for ' . $biz . '. Analyze this document and produce a JSON object.

TITLE RULES:
- Aim for 5 words or fewer. Shorter is better.
- Keep specific, useful info: names, numbers, product types, dates.
- Normalize into a clean professional format (no ALL CAPS, no file extensions, no underscores).
- The filename may contain useful context — incorporate it if relevant.
- Prefer a short human title over a raw filename: e.g. "Holiday Schedule" not "Office_2026_Holiday_Schedule_v2.pdf".
- If the document is very specific, keep the specificity (e.g. a named receipt or report is fine).

CATEGORY RULES:
- You MUST choose exactly ONE category from the list below.
- Review what existing documents are already in each category.
- Place this document where it best fits alongside similar documents.
- If genuinely unsure, use "general".

AVAILABLE CATEGORIES AND THEIR CURRENT CONTENTS:' ), array( 'type' => 'text', 'text' => $cat_context ), $ours + array( 'text' => 'Produce this JSON:
{
  "title": "Short Descriptive Title",
  "category_slug": "the-slug-from-above",
  "synopsis": "2-3 sentence summary of what this document covers and its purpose",
  "document_type": "one of: invoice | policy | technical | correspondence | report | transcript | photo_note | general",
  "key_entities": {
    "people": ["names"], "companies": ["names"], "products": ["names"],
    "locations": ["places"], "amounts": ["money amounts with context"]
  },
  "key_facts": ["Specific queryable fact 1", "Fact 2"],
  "tags": ["keyword1", "keyword2"]
}

RULES: Extract SPECIFIC facts (a concrete price, spec, part number, date or name that appears in the text) — not vague summaries like "discusses pricing". Up to 15 key_facts. Write every price with its currency sign or code in front ("$140", "€140", "CHF 140") and every size with its unit ("36 in"): a bare number behind a word like door, gate, or alarm is taken for an access code, and is cut out. A bar ( | ) in the text only keeps prices and rows apart. Respond ONLY with JSON.' . $extraction_note ), array( 'type' => 'text', 'text' => 'File: ' . self::name_for_ai( (string) $doc['original_name'] ) . ' (' . $doc['mime_type'] . ', ' . size_format( (int) $doc['file_size'] ) . ')' .
( ! empty( $doc['user_context'] ) ? '
User Context (store verbatim in key_facts, include in search tags — this is how the uploader identified this document):
' . ZKV_Words::ready( (string) $doc['user_context'] ) : '' ) . '
Content:
---
' . $text . '
---' ) );
	}

	/** A file's name, or a title, as the Ai reads it: its words apart, so that a customer's name in it is coded. */
	public static function name_for_ai( string $name ): string {
		return ZKV_Words::file_name( $name );
	}

	/**
	 * The categories and some of the titles filed in each: what the Ai needs to choose one.
	 */
	private static function build_category_context() {
		global $wpdb;
		$cats = $wpdb->get_results(
			"SELECT id, slug, label, description FROM {$wpdb->prefix}zkv_categories ORDER BY sort_order ASC",
			ARRAY_A
		);
		if ( empty( $cats ) ) {
			return '(No categories here: use "general")';
		}

		$lines = array();
		foreach ( $cats as $cat ) {
			$cat_id = (int) $cat['id'];
			// Fetch up to 8 document titles in this category for context.
			$docs = $wpdb->get_col( $wpdb->prepare(
				// Only titles every employee may see, and never a Private one: this goes to the Ai.
				"SELECT title FROM {$wpdb->prefix}zkv_documents WHERE category_id = %d AND status = 'indexed' AND visibility = 'all_employees' AND is_private = 0 ORDER BY created_at DESC LIMIT 8",
				$cat_id
			) );
			$line = '- "' . $cat['slug'] . '" (' . $cat['label'] . '): ' . $cat['description'];
			if ( ! empty( $docs ) ) {
				$line .= "\n  Contains: " . implode( ', ', array_map( function( $t ) { return '"' . self::name_for_ai( (string) $t ) . '"'; }, $docs ) );
			} else {
				$line .= "\n  (empty: no documents yet)";
			}
			$lines[] = $line;
		}
		return implode( "\n", $lines );
	}

	/**
	 * After Ai processing, set the category and slug on the document.
	 */
	private static function apply_category_and_slug( $document_id, $parsed, $title, $doc = array() ) {
		global $wpdb;

		// Its address comes from the title; a title a person chose keeps the address it already has.
		$set = array();
		if ( empty( $doc['title_locked'] ) || '' === (string) ( $doc['slug'] ?? '' ) ) {
			$set['slug'] = zkv_generate_slug( $title, $document_id );
		}

		// The Ai's category, unless a person chose one, or the Ai chose none.
		if ( empty( $doc['category_locked'] ) && '' !== trim( (string) ( $parsed['category_slug'] ?? '' ) ) ) {
			$cat_slug = sanitize_title( $parsed['category_slug'] );
			$cat = null;
			if ( class_exists( 'ZKV_Categories' ) ) {
				$cat = ZKV_Categories::get_by_slug( $cat_slug );
			}
			$set['category_id'] = $cat ? (int) $cat['id'] : null;
		}

		if ( ! $set ) {
			return;
		}
		$fmt = array();
		foreach ( array_keys( $set ) as $k ) { $fmt[] = 'slug' === $k ? '%s' : '%d'; }
		$wpdb->update( $wpdb->prefix . 'zkv_documents', $set, array( 'id' => (int) $document_id ), $fmt, array( '%d' ) );
	}

	/**
	 * Resolve a document's file to a filesystem path.
	 * Handles both direct filesystem paths and URL-based file_url values.
	 */
	private static function resolve_file_path( $doc ) {
		// Try file_url as filesystem path first.
		$path = $doc['file_url'] ?? '';
		if ( ! empty( $path ) && file_exists( $path ) ) {
			return $path;
		}

		// Convert URL to filesystem path.
		if ( ! empty( $path ) && strpos( $path, 'http' ) === 0 ) {
			$upload_dir = wp_upload_dir();
			$fs_path = str_replace( $upload_dir['baseurl'], $upload_dir['basedir'], $path );
			if ( file_exists( $fs_path ) ) {
				return $fs_path;
			}
			// Try without scheme difference (http vs https).
			$fs_path2 = str_replace(
				str_replace( 'https://', 'http://', $upload_dir['baseurl'] ),
				$upload_dir['basedir'],
				str_replace( 'https://', 'http://', $path )
			);
			if ( file_exists( $fs_path2 ) ) {
				return $fs_path2;
			}
		}

		// Try via attachment_id.
		if ( ! empty( $doc['attachment_id'] ) ) {
			$att_path = get_attached_file( (int) $doc['attachment_id'] );
			if ( $att_path && file_exists( $att_path ) ) {
				return $att_path;
			}
		}

		// The file was given a random name after this row was read.
		if ( ! empty( $path ) && class_exists( 'ZKV_File_Names' ) ) {
			$renamed = ZKV_File_Names::renamed( $path );
			if ( '' !== $renamed ) {
				return $renamed;
			}
		}

		return '';
	}

	/**
	 * A document's file on this server (resolve_file_path()), for the other classes.
	 *
	 * @param array $doc Document row from wp_zkv_documents.
	 * @return string Filesystem path, or empty string.
	 */
	public static function resolve_file_path_public( $doc ) {
		return self::resolve_file_path( $doc );
	}

	/**
	 * The whole text with its line breaks (quick_extract() folds them), for a transcript's lines (ZKV_Transcript).
	 *
	 * @param array $doc Document row from wp_zkv_documents.
	 * @return string Full extracted text (may be empty).
	 */
	public static function extract_full_text_public( $doc ) {
		return self::extract_full_text( $doc );
	}

	/** How much text (in bytes) goes into one question; a longer document is read in parts (read_in_parts()). */
	public static function summary_max_chars(): int {
		return max( 12000, min( 200000, (int) apply_filters( 'zkv_summary_max_chars', 40000 ) ) );
	}

	/** How many pages of a PDF without text are read as pictures. */
	public static function vision_max_pages(): int {
		return max( 1, min( 30, (int) apply_filters( 'zkv_vision_max_pages', 10 ) ) );
	}

	/** The most parts one document is read in: 25 parts of 40,000 characters are about 400 pages. The search has all of it. */
	const MAX_PARTS = 25;

	/** How often a reading that the server cut off is begun again by itself. */
	const TRIES = 3;

	/** Seconds one question may take (ZDZ_LLM_Road::WAIT_S), and some: a reading that says nothing for so long was cut off. */
	const ANSWERS_IN = 150;

	/**
	 * The parts of a long text that are read: all of them, or MAX_PARTS spread over its whole length. They overlap by more than
	 * what stays behind at a cut (ZKV_Words).
	 *
	 * @param int $of set to how many there are, read or not.
	 * @return array[] each { its words, was something cut off before it, behind it }
	 */
	private static function parts_of( string $whole, int &$of = 0 ): array {
		$all  = self::split_into_chunks( $whole, self::summary_max_chars(), 500 );
		$of   = count( $all );
		$last = count( $all ) - 1;
		$out  = array();
		for ( $i = 0, $n = min( $last + 1, self::MAX_PARTS ); $i < $n; $i++ ) {
			$k     = $n > 1 ? (int) round( $i * $last / ( $n - 1 ) ) : 0;
			$out[] = array( $all[ $k ], $k > 0, $k < $last );
		}
		return $out;
	}

	/** Seconds one request goes on with the parts of a long document; then the next one does. A server stops a request that takes too long. */
	private static function step_seconds(): int {
		return max( 0, (int) apply_filters( 'zkv_step_seconds', 40 ) );
	}

	/** What was read of a long document so far, until all of it is: an option of its own. */
	private static function parts_key( int $document_id ): string {
		return 'zkv_parts_' . $document_id;
	}

	/** Forget it (the document is read, was made Private, or is gone). */
	public static function forget_parts( int $document_id ): void {
		delete_option( self::parts_key( $document_id ) );
	}

	/**
	 * A document longer than one question, read in parts, so that its summary, facts, names, and tags speak of all of it. The
	 * answers are kept after each one: a request reads for step_seconds() and orders the next, and a part that was read is not
	 * asked, and paid for, again: not by the next step, and for a day not by "Re-index" either.
	 *
	 * @param array $how what came of it: goes_on ("3 of its 8 parts are read") when the rest is read by a request of its own,
	 *                   note when not all of it could be read, long when it has more parts than are read of any document.
	 * @return string|null one answer made of the parts' answers, in JSON; "Error: ..." when no part could be read; null when
	 *                     the document was made Private or deleted meanwhile, and nothing the Ai wrote may be kept
	 */
	private static function read_in_parts( int $document_id, array $doc, string $whole, string $api_key, string $model, array &$how = array() ): ?string {
		$has    = 0;
		$parts  = self::parts_of( $whole, $has );
		$of     = count( $parts );
		if ( $has > $of ) {
			/* translators: 1: how many parts were read, 2: how many the document has */
			$how['long'] = sprintf( __( 'It is very long: the Ai read %1$d of its %2$d parts, spread over all of it. The search has every word.', 'zorderz' ), $of, $has );
		}
		$prices = self::has_prices( $doc );
		$sign   = md5( $doc['original_name'] . "\n" . ( $doc['user_context'] ?? '' ) . "\n" . $of . ( $prices ? '$' : '' ) . "\n" . $whole );
		$kept  = get_option( self::parts_key( $document_id ), array() );
		if ( ! is_array( $kept ) || $sign !== ( $kept['of'] ?? '' ) || (int) ( $kept['at'] ?? 0 ) < time() - DAY_IN_SECONDS ) {
			$kept = array( 'of' => $sign, 'got' => array(), 'no' => array(), 'why' => '' );
		}
		$began = microtime( true );
		$asked = 0;
		foreach ( $parts as $i => $part ) {
			if ( isset( $kept['got'][ $i ] ) || ( $kept['no'][ $i ] ?? 0 ) > 1 ) { continue; }   // read, or refused twice
			// Before every part: is it still to be read? And the claim is made fresh, so that a "make Private" waits for this
			// run instead of starting under it.
			if ( self::given_up( $document_id ) ) { return null; }
			if ( $asked > 0 && microtime( true ) - $began > self::step_seconds() ) {
				$how['goes_on'] = self::go_on( $document_id, count( $kept['got'] ), $of );
				return '';
			}
			self::still_reading( $document_id );
			if ( function_exists( 'set_time_limit' ) ) { @set_time_limit( 180 ); } // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a host may forbid it

			$asked++;
			$answer = ZKV_Dashboard::poe_query( $api_key, self::build_prompt( $doc, sprintf( "(Part %d of %d of this document.)\n\n%s", $i + 1, $of, ZKV_Words::ready( $part[0], $prices, $part[1], $part[2] ) ) ), $model );
			if ( self::given_up( $document_id ) ) { return null; }   // before a word of the answer is kept anywhere
			$one = 0 === strpos( $answer, 'Error:' ) ? null : ZKV_Dashboard::parse_llm_json( $answer );
			if ( is_array( $one ) ) {
				$kept['got'][ $i ] = $one;
				self::went_on( $document_id );
			} else {
				$kept['why']      = 0 === strpos( $answer, 'Error:' ) ? $answer : 'Error: The Ai gave no answer that can be used.';
				$kept['no'][ $i ] = 1 + ( $kept['no'][ $i ] ?? 0 );
				error_log( 'ZKV indexer [' . $document_id . ']: part ' . ( $i + 1 ) . ' of ' . $of . ' could not be read.' );
			}
			update_option( self::parts_key( $document_id ), array( 'at' => time() ) + $kept, false );
			if ( ! $kept['got'] && $i > 0 ) { break; } // two in a row from the start: the rest will not go better
		}
		$got = count( $kept['got'] );
		if ( $got < $of ) {
			// What is missing is asked for again when somebody has it read again today, and only that.
			update_option( self::parts_key( $document_id ), array( 'at' => time(), 'no' => array() ) + $kept, false );
		}
		if ( ! $got ) {
			return '' !== $kept['why'] ? $kept['why'] : 'Error: The Ai gave no answer that can be used.';
		}
		if ( $got < $of ) {
			$how['note'] = sprintf( 'Only %d of its %d parts could be read. %s', $got, $of, trim( substr( $kept['why'], 6 ) ) );
			if ( self::was_read( $document_id ) ) { return 'Error: ' . $how['note']; }   // what is known of it stays
		}
		error_log( 'ZKV indexer [' . $document_id . ']: read in ' . $got . ' of ' . $of . ' parts.' );
		ksort( $kept['got'] );
		return (string) wp_json_encode( self::one_answer( array_values( $kept['got'] ) ), JSON_UNESCAPED_UNICODE );
	}

	/** Enough for one request: the next one goes on with the rest, in a moment and by itself. Returns that in words. */
	private static function go_on( int $document_id, int $done, int $of ): string {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zkv_documents SET status = 'pending', updated_at = %s WHERE id = %d AND status = 'processing'", current_time( 'mysql' ), $document_id ) );
		if ( function_exists( 'wp_cache_delete' ) ) { wp_cache_delete( 'alloptions', 'options' ); }   // the job that began this reading would still count as ordered, and the next one as ordered twice
		wp_schedule_single_event( time(), 'zkv_process_pending_doc', array( $document_id ) );
		if ( function_exists( 'spawn_cron' ) ) { spawn_cron(); }
		return $done . ' of its ' . $of . ' parts are read';
	}

	/** This request has the document in hand and is asking now (in_hand(), and a "make Private" waits); also when the sweep took it for one that was cut off. */
	private static function still_reading( int $document_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zkv_documents SET status = 'processing', updated_at = %s WHERE id = %d AND is_private = 0 AND status IN ( 'processing', 'pending' )", current_time( 'mysql' ), $document_id ) );
	}

	/** Something of it was read since it was begun: TRIES counts the times that nothing was. */
	private static function went_on( int $document_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zkv_documents SET retry_count = 0 WHERE id = %d AND retry_count > 0", $document_id ) );
	}

	/** The answers for the parts of one document as one answer. */
	private static function one_answer( array $read ): array {
		$one   = 1 === count( $read );
		$first = static function ( string $key, array $not = array( '' ) ) use ( $read, $one ): string {
			$v = '';
			foreach ( $read as $r ) {
				$v = is_scalar( $r[ $key ] ?? null ) ? trim( (string) $r[ $key ] ) : '';
				if ( ! in_array( $v, $not, true ) ) { return $v; }
			}
			return $one ? $v : '';   // of one answer "general" is its choice; of many, that none had a better one
		};
		// From every part in turn, so that the end of a document counts as much as its beginning.
		$across = static function ( array $lists, int $max ): array {
			$out = array();
			$n   = $lists ? max( array_map( 'count', $lists ) ) : 0;
			for ( $i = 0; $i < $n && count( $out ) < $max; $i++ ) {
				foreach ( $lists as $l ) {
					if ( isset( $l[ $i ] ) && is_scalar( $l[ $i ] ) && count( $out ) < $max && ! in_array( (string) $l[ $i ], $out, true ) ) { $out[] = (string) $l[ $i ]; }
				}
			}
			return $out;
		};
		$lists = static function ( callable $of ) use ( $read ): array {
			return array_map( static function ( $r ) use ( $of ) { $l = $of( $r ); return is_array( $l ) ? array_values( $l ) : array(); }, $read );
		};
		$said     = array_filter( array_map( static function ( $r ) { return is_scalar( $r['synopsis'] ?? null ) ? trim( (string) $r['synopsis'] ) : ''; }, $read ), 'strlen' );
		$synopsis = implode( ' ', array_slice( $said, 0, 3 ) );
		$names    = array();
		$groups   = array( 'people', 'companies', 'products', 'locations', 'amounts' );
		foreach ( $read as $r ) {
			$groups = array_merge( $groups, array_filter( array_keys( is_array( $r['key_entities'] ?? null ) ? $r['key_entities'] : array() ), 'is_string' ) );
		}
		foreach ( array_slice( array_unique( $groups ), 0, 12 ) as $group ) {
			$names[ $group ] = $across( $lists( static function ( $r ) use ( $group ) { return $r['key_entities'][ $group ] ?? null; } ), 100 );
		}
		return array(
			'title'         => $first( 'title' ),
			'category_slug' => $first( 'category_slug', array( '', 'general' ) ),
			'synopsis'      => mb_strlen( $synopsis, 'UTF-8' ) > ( $one ? 2000 : 500 ) ? mb_substr( $synopsis, 0, $one ? 1997 : 497, 'UTF-8' ) . '...' : $synopsis,
			'document_type' => $first( 'document_type', array( '', 'general' ) ),
			'key_entities'  => $names,
			'key_facts'     => $across( $lists( static function ( $r ) { return $r['key_facts'] ?? null; } ), $one ? 40 : 20 ),
			'tags'          => $across( $lists( static function ( $r ) { return $r['tags'] ?? null; } ), $one ? 40 : 15 ),
		);
	}

	private static function valid_type( $t ) {
		$ok = array( 'invoice','policy','technical','correspondence','report','transcript','photo_note','general' );
		return in_array( strtolower( trim( $t ) ), $ok, true ) ? strtolower( trim( $t ) ) : 'general';
	}

	/**
	 * The text when it reads as text in any script, else '': what comes out of some files is noise.
	 */
	private static function validate_text_quality( $text ) {
		$text = trim( $text );
		if ( empty( $text ) ) { return ''; }

		// Our own words about a file without text stay as they are.
		if ( strpos( $text, '[PDF:' ) === 0 || strpos( $text, '[File:' ) === 0 || strpos( $text, 'FILENAME:' ) === 0 ) {
			return $text;
		}

		// Letters, digits, and everyday marks, of every script; text that is not UTF-8 is judged by its plain letters.
		$utf8     = 1 === preg_match( '//u', $text );
		$total    = $utf8 ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
		$readable = (int) preg_match_all( $utf8 ? '/[\p{L}\p{M}\p{N}\s.,;:!?\'"()\-\/]/u' : '/[a-zA-Z0-9\s.,;:!?\'"()\-\/]/', $text );
		if ( $total > 50 && $readable / $total < 0.4 ) {
			return '';
		}

		// Words: three letters in a row, or, in a script written without spaces, two signs.
		$words = (int) preg_match_all( $utf8 ? '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]{2}|\p{L}{3,}/u' : '/[a-zA-Z]{3,}/', $text );
		if ( $total > 200 && $words < 10 ) {
			return '';
		}

		return $text;
	}

	/** So many seconds ago as the tables have it: site time, which is put back an hour every autumn in many places. */
	private static function ago( int $s ): string {
		return gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' UTC' ) - $s );
	}

	/** Is a request reading it at this moment? A second one beside it would ask the same questions again. One that reads in the future was cut off, and the clock put back. */
	public static function in_hand( $document_id ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zkv_documents WHERE id = %d AND is_private = 0 AND status = 'processing' AND updated_at > %s AND updated_at < %s", (int) $document_id, self::ago( self::ANSWERS_IN ), self::ago( -60 ) ) );
	}

	/**
	 * A background job for a document (an upload, an email, the next part of a long one): none beside another, and none for one
	 * that is read. But for a Private one, which costs nothing: one that came by email is done as soon as it is stored, but not
	 * its tag, and not the word to whoever sent it.
	 */
	public static function job( $document_id ): void {
		global $wpdb;
		if ( self::in_hand( $document_id ) || 'indexed' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}zkv_documents WHERE id = %d AND is_private = 0", (int) $document_id ) ) ) {
			return;
		}
		self::process_document( (int) $document_id );
	}

	/**
	 * Read a document again. What is known of it stays until the new finding is saved (keep_index()): on a bad minute, or with
	 * the month's budget used up, it keeps its place in the search.
	 */
	public static function reindex( $document_id ) {
		global $wpdb;
		if ( self::in_hand( $document_id ) ) {
			return array( 'success' => false, 'error' => 'It is being read right now. Look again in a few minutes.' );
		}

		// Reset status so it gets re-processed - never while a "make Private" is encrypting it.
		$reset = $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->prefix}zkv_documents SET status = 'pending', processing_error = NULL, updated_at = %s WHERE id = %d AND status <> 'encrypting'",
			current_time( 'mysql' ), (int) $document_id
		) );
		if ( 1 !== (int) $reset && 'encrypting' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}zkv_documents WHERE id = %d", (int) $document_id ) ) ) {
			return array( 'success' => false, 'error' => 'It is being made Private right now.' );
		}
		return self::process_document( $document_id );
	}

	/**
	 * Hourly: a reading that the server cut off left its document on "Processing", and one that nobody was ordered for on
	 * "Pending", both out of the search. They are ordered again, TRIES times at most; then the document says why it is not read.
	 * Not at once: a reading that only looks so old, because the clock was put on, has its claim back by then (still_reading()).
	 *
	 * @return int how many were ordered.
	 */
	public static function sweep(): int {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}zkv_documents WHERE is_private = 0 AND ( ( status = 'processing' AND updated_at < %s ) OR ( status = 'pending' AND updated_at < %s ) OR ( status IN ( 'processing', 'pending' ) AND updated_at > %s ) ) ORDER BY id DESC LIMIT 20",
			self::ago( 900 ), self::ago( 3600 ), self::ago( -60 )
		), ARRAY_A );
		$n = 0;
		foreach ( (array) $rows as $row ) {
			$id = (int) $row['id'];
			if ( 'pending' === $row['status'] && wp_next_scheduled( 'zkv_process_pending_doc', array( $id ) ) ) { continue; }
			// One of two sweeps at a time, and none after a reading that has just begun.
			$mine = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zkv_documents SET status = 'pending', retry_count = retry_count + 1, updated_at = %s WHERE id = %d AND status = %s AND updated_at = %s", current_time( 'mysql' ), $id, $row['status'], $row['updated_at'] ) );
			if ( 1 !== (int) $mine ) { continue; }
			if ( (int) $row['retry_count'] >= self::TRIES ) {
				self::not_read( $id, $row, '', 'Reading it was cut off ' . ( self::TRIES + 1 ) . ' times: it takes longer than this server allows, or its background jobs do not run.' );
				continue;
			}
			error_log( 'ZKV indexer [' . $id . ']: its reading was cut off or never began; ordered again.' );
			wp_schedule_single_event( time() + self::ANSWERS_IN + 60 * $n++, 'zkv_process_pending_doc', array( $id ) );
		}
		// Parts that were read, and nobody came back for within a day.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'zkv_parts_' ) . '%' ), ARRAY_A ) as $o ) {
			$v = maybe_unserialize( $o['option_value'] );
			if ( (int) ( is_array( $v ) ? ( $v['at'] ?? 0 ) : 0 ) < time() - DAY_IN_SECONDS ) { self::forget_parts( (int) substr( $o['option_name'], strlen( 'zkv_parts_' ) ) ); }
		}
		return $n;
	}

	/** Is something known of the document from an earlier reading? */
	private static function was_read( int $document_id ): bool {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zkv_index WHERE document_id = %d AND is_current = 1", $document_id ) ) > 0;
	}

	/** The document's row, with what a person changed since it was read from the table: its title, category, notes, and who may see it. [] when it is gone. */
	private static function as_it_is_now( array $doc ): array {
		global $wpdb;
		$now = $wpdb->get_row( $wpdb->prepare(
			"SELECT title, title_locked, category_id, category_locked, slug, description, user_context, visibility, transcript_status FROM {$wpdb->prefix}zkv_documents WHERE id = %d", (int) $doc['id']
		), ARRAY_A );
		return is_array( $now ) ? array_merge( $doc, $now ) : array();
	}

	/** Is it a document whose numbers are prices: marked as a price source, or filed in a category for them? */
	private static function has_prices( array $doc ): bool {
		if ( ! empty( $doc['is_pricing_authority'] ) ) { return true; }
		return ! empty( $doc['category_id'] ) && ZKV_Dashboard::pricing_folders() && ZKV_Dashboard::doc_in_pricing_folder( (int) $doc['id'] );
	}

	/** Tags as one line that its column takes (500 characters), cut between two of them. */
	private static function tags_line( array $tags ): string {
		$line = '';
		foreach ( $tags as $t ) {
			$t = sanitize_text_field( (string) $t );
			if ( '' === $t || mb_strlen( $line . ', ' . $t, 'UTF-8' ) > 500 ) { continue; }
			$line .= ( '' !== $line ? ', ' : '' ) . $t;
		}
		return $line;
	}

	/** A list, or a group of lists, as JSON that its column takes (64 KB): of a very long one the end goes. */
	private static function json_that_fits( array $x ): string {
		$short = static function ( $v, int $n ) use ( &$short ) {
			if ( is_array( $v ) ) {
				return array_map( static function ( $w ) use ( $n, $short ) { return $short( $w, $n ); }, array_slice( $v, 0, $n, true ) );
			}
			return is_string( $v ) ? mb_substr( $v, 0, 1000, 'UTF-8' ) : $v;
		};
		for ( $n = 500; $n > 5; $n = (int) ( $n / 2 ) ) {
			$json = (string) wp_json_encode( $short( $x, $n ) );
			if ( strlen( $json ) < 60000 ) { return $json; }
		}
		return '[]';
	}

	/**
	 * Keep what was found in a document for the search. The old finding goes only once the new one is there; when the database
	 * refuses it, the old one stands. False: not saved.
	 */
	private static function keep_index( array $doc, array $found, string $synopsis, string $type, string $tags, string $search_text, int $size ): bool {
		global $wpdb;
		$ok = $wpdb->insert( $wpdb->prefix . 'zkv_index', array(
			'document_id'   => (int) $doc['id'],
			'version'       => (int) ( $doc['version'] ?? 1 ),
			'is_current'    => 0,
			'summary_json'  => wp_json_encode( $found ),
			'synopsis'      => $synopsis,
			'key_entities'  => $found['key_entities'] ? self::json_that_fits( $found['key_entities'] ) : '{}',
			'key_facts'     => self::json_that_fits( array_values( $found['key_facts'] ) ),
			'document_type' => $type,
			'tags'          => $tags,
			'search_text'   => mb_strcut( $search_text, 0, 65000, 'UTF-8' ),
			'tokens_used'   => $size,
			'model_used'    => 'default',
			'created_at'    => current_time( 'mysql' ),
		), array( '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' ) );
		$id = (int) $wpdb->insert_id;
		if ( ! $ok || $id < 1 ) { return false; }
		if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zkv_index SET is_current = CASE WHEN id = %d THEN 1 ELSE 0 END WHERE document_id = %d", $id, (int) $doc['id'] ) ) ) { return false; }
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}zkv_index WHERE document_id = %d AND is_current = 0", (int) $doc['id'] ) );
		return true;
	}

	/**
	 * A photo or a scan as one JPEG: upright, at most $max pixels a side, on white, and without what the camera wrote into it.
	 * '' for a kind that cannot be drawn here (an iPhone's HEIC, where the server has no Imagick that knows it).
	 */
	public static function picture( string $path, int $max = 1200 ): string {
		if ( ! function_exists( 'imagecreatefromstring' ) || ! is_readable( $path ) ) { return ''; }
		$gd = @imagecreatefromstring( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- not a picture: ''
		if ( ! $gd && class_exists( 'Imagick' ) ) {
			try {
				$im = new Imagick();
				$im->readImage( $path . '[0]' );
				$im->autoOrient();
				$im->thumbnailImage( $max, $max, true );
				$im->setImageFormat( 'png' );
				$im->stripImage();
				$gd   = @imagecreatefromstring( $im->getImageBlob() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- as above
				$path = '';
			} catch ( \Throwable $e ) { $gd = false; }
		}
		if ( ! $gd ) { return ''; }
		$exif = '' !== $path && function_exists( 'exif_read_data' ) ? @exif_read_data( $path ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a picture without any
		$turn = array( 3 => 180, 6 => 270, 8 => 90 )[ (int) ( is_array( $exif ) ? ( $exif['Orientation'] ?? 0 ) : 0 ) ] ?? 0;
		$gd   = $turn ? ( imagerotate( $gd, $turn, 0 ) ?: $gd ) : $gd;
		$k    = min( 1, $max / max( imagesx( $gd ), imagesy( $gd ) ) );
		$to   = imagecreatetruecolor( max( 1, (int) round( imagesx( $gd ) * $k ) ), max( 1, (int) round( imagesy( $gd ) * $k ) ) );
		imagefill( $to, 0, 0, imagecolorallocate( $to, 255, 255, 255 ) );   // what one can see through stands on white, not on black
		imagecopyresampled( $to, $gd, 0, 0, 0, 0, imagesx( $to ), imagesy( $to ), imagesx( $gd ), imagesy( $gd ) );
		ob_start();
		imagejpeg( $to, null, 80 );
		$jpeg = (string) ob_get_clean();
		return '' === $jpeg ? '' : base64_encode( $jpeg );
	}

	/**
	 * The document was not read: say why, in a sentence, and tell whoever emailed it in. Its own text is kept all the same, so
	 * the search looks through it, also on a site with no Ai at all. One that was read before keeps what is known of it and its
	 * place, with a word about this reading.
	 */
	private static function not_read( int $document_id, array $doc, string $text, string $why ): array {
		global $wpdb;
		if ( self::gone( $document_id ) ) { return self::nothing_kept( $document_id ); }
		$why    = trim( (string) preg_replace( '/^Error:\s*/', '', $why ) );
		$before = self::was_read( $document_id );
		$wpdb->update( $wpdb->prefix . 'zkv_documents',
			array( 'status' => $before ? 'indexed' : 'failed', 'processing_error' => $why, 'updated_at' => current_time( 'mysql' ), 'retry_count' => 0 ),
			array( 'id' => $document_id, 'is_private' => 0 ), array( '%s', '%s', '%s', '%d' ), array( '%d', '%d' ) // made Private meanwhile: that run says how it went
		);
		if ( strlen( trim( $text ) ) > 50 ) {
			self::store_content_chunks( $document_id, $text, $doc );
			self::given_up( $document_id ); // made Private or deleted meanwhile: its text goes again
		}
		if ( ! $before && 'detected' === (string) ( $doc['transcript_status'] ?? '' ) && class_exists( 'ZKV_Transcript' ) && class_exists( 'ZKV_ACL' ) ) {
			// A private transcript is shown to the people in it, whom only the reading puts down: without one it would be in nobody's
			// list, not even that of whoever filed it.
			try {
				ZKV_Transcript::stage_pending_confirmation( $document_id, (int) $doc['uploaded_by'] );
			} catch ( \Throwable $e ) {
				error_log( 'ZKV transcript [' . $document_id . ']: not staged (' . get_class( $e ) . ').' );
			}
		}
		if ( ! $before && class_exists( 'ZKV_Email_Ingest' ) ) { ZKV_Email_Ingest::after_failed( $document_id, $doc, $why ); }
		return array( 'success' => false, 'error' => $why );
	}

	/**
	 * Was the document made Private since this run read it? Then finish it as Private (its own words only) and tell the
	 * caller to stop: nothing the Ai wrote is kept.
	 */
	private static function went_private( $document_id ) {
		global $wpdb;
		if ( ! class_exists( 'ZKV_Private' ) || ! ZKV_Private::is_private( (int) $document_id ) ) { return false; }
		$fresh = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zkv_documents WHERE id = %d", (int) $document_id ), ARRAY_A );
		if ( $fresh ) { ZKV_Private::finish_private( $fresh ); }
		return true;
	}

	/** Is the document deleted? A database that does not answer (null) does not say so. */
	private static function gone( int $document_id ): bool {
		global $wpdb;
		return '0' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zkv_documents WHERE id = %d", $document_id ) );
	}

	/** Is there nothing more to read: was the document made Private since this run read it, or deleted? Then nothing more is asked, and nothing of it stays. */
	private static function given_up( int $document_id ): bool {
		if ( self::went_private( $document_id ) ) { return true; }
		if ( ! self::gone( $document_id ) ) { return false; }
		global $wpdb;
		self::forget_parts( $document_id );
		$wpdb->delete( $wpdb->prefix . 'zkv_index', array( 'document_id' => $document_id ), array( '%d' ) );
		$wpdb->delete( $wpdb->prefix . 'zkv_chunks', array( 'document_id' => $document_id ), array( '%d' ) );
		return true;
	}

	/** What a reading says that was given up. */
	private static function nothing_kept( int $document_id ): array {
		return self::gone( $document_id ) ? array( 'success' => false, 'error' => 'Document not found.' ) : array( 'success' => true, 'synopsis' => '' );
	}

	// ──────────────────────────────────────────────────────────────
	//  The whole text, in pieces the search can look through
	// ──────────────────────────────────────────────────────────────

	/**
	 * Keep a document's whole text in zkv_chunks, in overlapping pieces. The text is read from the file itself; the text
	 * passed in (cut to length for the Ai) is used only where the file gives none. The pieces kept before go once the new ones
	 * are in: a long text takes a while, and a server that stops meanwhile must not leave the document without its words.
	 *
	 * @param int    $document_id  Document ID.
	 * @param string $text         Extracted text (used when the file gives none).
	 * @param array  $doc          Document row from wp_zkv_documents.
	 * @return int   Number of chunks stored.
	 */
	public static function store_content_chunks( $document_id, $text, $doc ) {
		global $wpdb;
		$table = $wpdb->prefix . 'zkv_chunks';

		// A Private document keeps no text. Asked of the table again: the caller's row may be older than a "make Private".
		if ( ! empty( $doc['is_private'] ) || ( class_exists( 'ZKV_Private' ) && ZKV_Private::is_private( (int) $document_id ) ) ) {
			$wpdb->delete( $table, array( 'document_id' => (int) $document_id ), array( '%d' ) );
			return 0;
		}
		$old = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX( id ) FROM {$wpdb->prefix}zkv_chunks WHERE document_id = %d", (int) $document_id ) );

		// The whole text, from the file.
		$full_text = self::extract_full_text( $doc );
		if ( empty( trim( $full_text ) ) ) {
			// Or what the caller has.
			$full_text = $text;
		}

		$full_text = trim( $full_text );
		if ( empty( $full_text ) || strlen( $full_text ) < 50 ) {
			error_log( 'ZKV chunks [' . $document_id . ']: only ' . strlen( $full_text )
				. ' characters of text, too few to keep.' );
			$wpdb->delete( $table, array( 'document_id' => (int) $document_id ), array( '%d' ) );
			return 0;
		}

		// The first piece also carries what the person wrote about it.
		$context_prefix = '';
		if ( ! empty( $doc['user_context'] ) ) {
			$context_prefix .= $doc['user_context'] . ' ';
		}
		if ( ! empty( $doc['description'] ) ) {
			$context_prefix .= $doc['description'] . ' ';
		}

		// 2,000 characters with 200 of overlap: small enough that a match points at the right place.
		$chunks = self::split_into_chunks( $full_text, 2000, 200 );

		if ( empty( $chunks ) ) {
			return 0;
		}

		$now   = current_time( 'mysql' );
		$count = 0;

		foreach ( $chunks as $idx => $chunk_text ) {
			$chunk_text = trim( $chunk_text );
			if ( empty( $chunk_text ) ) { continue; }

			// Searched: the piece with the document's title before it.
			$search = $doc['title'] . ' ' . ( $idx === 0 ? $context_prefix : '' ) . $chunk_text;

			$ok = $wpdb->insert( $table, array(
				'document_id' => (int) $document_id,
				'chunk_index' => $idx,
				'chunk_text'  => $chunk_text,
				'search_text' => $search,
				'created_at'  => $now,
			), array( '%d', '%d', '%s', '%s', '%s' ) );
			if ( ! $ok ) {
				// Refused by the database: those that it had stay, and none of the new ones beside them.
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}zkv_chunks WHERE document_id = %d AND id > %d", (int) $document_id, $old ) );
				error_log( 'ZKV chunks [' . $document_id . ']: could not be saved at piece ' . $idx . '; the ones before stay.' );
				return 0;
			}

			$count++;
		}

		if ( $count > 0 ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}zkv_chunks WHERE document_id = %d AND id <= %d", (int) $document_id, $old ) );
			error_log( 'ZKV chunks [' . $document_id . ']: Stored ' . $count . ' content chunks (' . strlen( $full_text ) . ' chars total).' );
		}

		return $count;
	}

	/**
	 * A document's whole text from its file, uncut.
	 *
	 * @param array $doc Document row from wp_zkv_documents.
	 * @return string Full extracted text (may be very large for big PDFs).
	 */
	private static function extract_full_text( $doc ) {
		$path = self::resolve_file_path( $doc );
		if ( empty( $path ) || ! file_exists( $path ) ) { return ''; }

		$mime = $doc['mime_type'];
		$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );

		// Transcripts and captions.
		$transcript_exts = array( 'srt', 'vtt', 'itt', 'sbv', 'ass', 'ssa', 'sub', 'lrc' );
		if ( in_array( $ext, $transcript_exts, true )
		     || in_array( $mime, array( 'text/vtt', 'application/x-subrip' ), true ) ) {
			return self::parse_transcript( ZKV_File_Text::read( $path ), $ext );
		}

		// A transcript as JSON.
		if ( $ext === 'json' || $mime === 'application/json' ) {
			return self::parse_json_transcript( ZKV_File_Text::read( $path ) );
		}

		// Plain text, Markdown, CSV.
		if ( in_array( $mime, array( 'text/plain', 'text/markdown', 'text/csv' ), true ) ) {
			return ZKV_File_Text::read( $path );
		}

		// PDF.
		if ( $mime === 'application/pdf' ) {
			$ret = -1;
			$pdf = self::pdftotext( $path, $ret );
			if ( null !== $pdf ) {
				return $pdf;
			}
			if ( -1 !== $ret ) {
				error_log( 'ZKV indexer: pdftotext ' . ( 127 === $ret ? 'not installed' : ( 0 === $ret ? 'gave no text (image-only PDF?)' : 'failed (exit=' . $ret . ')' ) ) . ' for ' . basename( $path ) );
			} else {
				error_log( 'ZKV indexer: this host lets PHP start no program, so pdftotext cannot read ' . basename( $path )
					. ' (' . round( filesize( $path ) / 1048576, 1 ) . ' MB). The browser of an administrator reads it when they open the document here.' );
			}
			return '';
		}

		// Word documents and workbooks.
		if ( ZKV_File_Text::is_word( (string) $mime ) || ZKV_File_Text::is_workbook( (string) $mime ) ) {
			return ZKV_File_Text::office( $path, (string) $mime );
		}

		return '';
	}

	/** What ends a sentence, with the blank behind it where its script writes one. Thai and its like have no full stop, but a blank between two sentences. */
	const SENTENCE_END = '/(?:[.!?…؟۔।॥]["”’»)\]]*\s|[。！？｡។៕]["”’」』）)\]]*|(?<=[\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}\p{Tibetan}])[ \t])\s*/u';

	/**
	 * Cut a text into overlapping pieces: behind a paragraph, a sentence, a line, or a word, whichever is found. A piece begins far
	 * enough before the last sentence and the last line of the one before that both stand whole in one of the two, also when
	 * ZKV_Words leaves behind what the cut broke; one of more than a thousand characters does not.
	 *
	 * @param string $text       The full text to split.
	 * @param int    $chunk_size Max characters per chunk (default 2000).
	 * @param int    $overlap    Least overlap between chunks in characters (default 200).
	 * @return array Array of text chunks.
	 */
	public static function split_into_chunks( $text, $chunk_size = 2000, $overlap = 200 ) {
		$text = trim( (string) $text );
		$len  = strlen( $text );
		$out  = array();
		// The bytes that the last $n characters of a piece take. Places are bytes, counted on from the one before: a long text is never counted from its start again.
		$tail = static function ( string $s, int $n ): int { return $n > 0 ? strlen( mb_substr( $s, -$n, null, 'UTF-8' ) ) : 0; };
		$ends = static function ( string $what, string $s ): array {
			preg_match_all( $what, $s, $m, PREG_OFFSET_CAPTURE );
			return array_map( static function ( $e ) { return $e[1] + strlen( $e[0] ); }, $m[0] ?? array() );
		};
		$last = static function ( array $places, int $before ): int {
			for ( $i = count( $places ) - 1; $i >= 0; $i-- ) { if ( $places[ $i ] < $before ) { return $places[ $i ]; } }
			return 0;
		};
		for ( $at = 0; $at < $len; ) {
			$piece = mb_substr( substr( $text, $at, 4 * $chunk_size + 4 ), 0, $chunk_size, 'UTF-8' );
			if ( '' === $piece || $at + strlen( $piece ) >= $len ) {
				$out[] = '' === $piece ? substr( $text, $at ) : $piece;
				break;
			}
			// Where it ends: always in its second half.
			$long      = strlen( $piece ) + 1;
			$half      = strlen( $piece ) / 2;
			$lines     = $ends( '/\n\s*/u', $piece );
			$sentences = $ends( self::SENTENCE_END, $piece );
			$end       = $last( $ends( '/\n[^\S\n]*\n\s*/u', $piece ), $long );
			if ( $end <= $half ) { $end = $last( count( $lines ) > count( $sentences ) ? $lines : $sentences, $long ); }
			if ( $end <= $half ) { $end = max( $last( $sentences, $long ), $last( $lines, $long ) ); }
			if ( $end <= $half ) { $end = $last( $ends( '/\s+/u', $piece ), $long ); }
			$piece = $end > $half ? substr( $piece, 0, $end ) : $piece;
			$end   = strlen( $piece );
			$out[] = $piece;

			// Where the next one begins: before its last sentence and its last line, by twice what may stay behind at one end.
			$far  = $end - $tail( $piece, (int) min( 1000, $chunk_size / 2 ) );
			$unit = $end;
			foreach ( array( $sentences, $lines ) as $places ) {
				$from = $last( $places, $end );
				$unit = $from > $far ? min( $unit, $from ) : $unit;
			}
			$near = substr( $piece, 0, $unit );
			$next = $unit - $tail( $near, 180 );
			$line = $last( $lines, $next + 1 );   // the line that it begins in goes when it is a row: so not a long one that ends beside the sentence
			foreach ( $lines as $e ) {
				if ( $e > $next ) {
					$next = $e > $unit - $tail( $near, 90 ) && $line > $far ? $line - 1 : $next;
					break;
				}
			}
			$next = max( min( $next, $end - $tail( $piece, (int) $overlap ) ), (int) ( 0.4 * $end ), 1 );
			while ( $next < $end && 0x80 === ( ord( $piece[ $next ] ) & 0xC0 ) ) { $next++; }   // the middle of a letter
			$at += $next;
		}
		return $out;
	}

	// ──────────────────────────────────────────────────────────────
	//  Transcript / caption file parsers
	//  Strips timestamps, sequence numbers, and formatting tags.
	//  Returns clean spoken text.
	// ──────────────────────────────────────────────────────────────

	/**
	 * Parse a transcript/caption file and extract spoken text.
	 *
	 * @param string $raw Raw file content.
	 * @param string $ext File extension (srt, vtt, itt, sbv, ass, lrc, etc.).
	 * @return string Clean spoken text.
	 */
	public static function parse_transcript( $raw, $ext ) {
		$raw = str_replace( "\r\n", "\n", $raw );

		switch ( $ext ) {
			case 'srt':
				return self::parse_srt( $raw );
			case 'vtt':
				return self::parse_vtt( $raw );
			case 'itt':
				return self::parse_itt( $raw );
			case 'sbv':
				return self::parse_sbv( $raw );
			case 'ass':
			case 'ssa':
				return self::parse_ass( $raw );
			case 'lrc':
				return self::parse_lrc( $raw );
			case 'sub':
				// .sub can be MicroDVD or SubViewer : try both patterns.
				return self::parse_sub( $raw );
			default:
				// Not one of these: only take out what is plainly a time.
				$text = preg_replace( '/\d{1,2}:\d{2}:\d{2}[\.,]\d{3}\s*-->\s*\d{1,2}:\d{2}:\d{2}[\.,]\d{3}/', '', $raw );
				$text = preg_replace( '/^\d+\s*$/m', '', $text );
				return trim( $text );
		}
	}

	/** A caption's words: a tag for a new line ends a word, the others go, and "&#39;" is the letter it stands for. */
	private static function untagged( string $line ): string {
		return html_entity_decode( strip_tags( (string) preg_replace( '#<br\s*/?>#i', ' ', $line ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * SRT: "1\n00:00:01,000 --> 00:00:04,000\nHello world.\n\n2\n..."
	 */
	private static function parse_srt( $raw ) {
		$blocks = preg_split( '/\n\n+/', trim( $raw ) );
		$lines  = array();
		foreach ( $blocks as $block ) {
			$parts = explode( "\n", trim( $block ) );
			// Skip sequence number (first line) and timestamp (second line).
			$text_parts = array_slice( $parts, 2 );
			$text = implode( ' ', $text_parts );
			$text = self::untagged( $text ); // Remove <i>, <b>, <font> etc.
			$text = trim( $text );
			if ( ! empty( $text ) ) { $lines[] = $text; }
		}
		return implode( "\n", $lines );
	}

	/**
	 * VTT: "WEBVTT\n\n00:00:01.000 --> 00:00:04.000\nHello world.\n\n..."
	 */
	private static function parse_vtt( $raw ) {
		// Remove WEBVTT header and any metadata.
		$raw = preg_replace( '/^WEBVTT.*?\n\n/s', '', $raw );
		// Remove NOTE blocks.
		$raw = preg_replace( '/^NOTE\n.*?\n\n/sm', '', $raw );
		// Remove STYLE blocks.
		$raw = preg_replace( '/^STYLE\n.*?\n\n/sm', '', $raw );

		$blocks = preg_split( '/\n\n+/', trim( $raw ) );
		$lines  = array();
		foreach ( $blocks as $block ) {
			$parts = explode( "\n", trim( $block ) );
			$text_parts = array();
			foreach ( $parts as $line ) {
				// Skip timestamp lines and cue identifiers.
				if ( preg_match( '/\d{2}:\d{2}[\.:]\d{3}\s*-->/', $line ) ) { continue; }
				if ( preg_match( '/^\d+$/', trim( $line ) ) ) { continue; }
				$text_parts[] = self::untagged( $line );
			}
			$text = trim( implode( ' ', $text_parts ) );
			if ( ! empty( $text ) ) { $lines[] = $text; }
		}
		return implode( "\n", $lines );
	}

	/**
	 * ITT (iTunes Timed Text): XML with <p> elements.
	 */
	private static function parse_itt( $raw ) {
		$raw  = (string) preg_replace( array( '#<(?:\w+:)?head\b.*?</(?:\w+:)?head>#is', '/\s+/u' ), array( '', ' ' ), $raw );
		$text = self::untagged( (string) preg_replace( array( '#<(?:\w+:)?br\b[^>]*>#i', '#</(?:\w+:)?p>#i' ), array( ' ', "\n" ), $raw ) );   // a caption a line
		return trim( (string) preg_replace( array( '/[^\S\n]+/u', '/ ?\n[ \n]*/' ), array( ' ', "\n" ), $text ) );
	}

	/**
	 * SBV (YouTube): "0:00:01.000,0:00:04.000\nHello world.\n\n..."
	 */
	private static function parse_sbv( $raw ) {
		$blocks = preg_split( '/\n\n+/', trim( $raw ) );
		$lines  = array();
		foreach ( $blocks as $block ) {
			$parts = explode( "\n", trim( $block ) );
			$text_parts = array();
			foreach ( $parts as $line ) {
				if ( preg_match( '/^\d+:\d{2}:\d{2}\.\d{3},\d+:\d{2}:\d{2}\.\d{3}$/', trim( $line ) ) ) { continue; }
				$text_parts[] = trim( $line );
			}
			$text = trim( implode( ' ', $text_parts ) );
			if ( ! empty( $text ) ) { $lines[] = $text; }
		}
		return implode( "\n", $lines );
	}

	/**
	 * ASS/SSA: "Dialogue: 0,0:00:01.00,0:00:04.00,Default,,0,0,0,,Hello world."
	 */
	private static function parse_ass( $raw ) {
		$lines = array();
		foreach ( explode( "\n", $raw ) as $line ) {
			if ( strpos( $line, 'Dialogue:' ) === 0 ) {
				// Text is after the 9th comma.
				$parts = explode( ',', $line, 10 );
				if ( isset( $parts[9] ) ) {
					$text = $parts[9];
					// Remove ASS override tags like {\b1}, {\an8}, {\pos(x,y)}.
					$text = preg_replace( '/\{[^}]*\}/', '', $text );
					// Replace \N (ASS line break) with space.
					$text = str_replace( array( '\\N', '\\n' ), ' ', $text );
					$text = trim( $text );
					if ( ! empty( $text ) ) { $lines[] = $text; }
				}
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * LRC: "[00:01.00]Hello world."
	 */
	private static function parse_lrc( $raw ) {
		$lines = array();
		foreach ( explode( "\n", $raw ) as $line ) {
			// Remove timestamp tags like [00:01.00] or [mm:ss.xx].
			$text = preg_replace( '/\[\d{2}:\d{2}[\.:]\d{2,3}\]/', '', $line );
			// Remove metadata tags like [ar:Artist], [ti:Title].
			$text = preg_replace( '/^\[.+?\]/', '', $text );
			$text = trim( $text );
			if ( ! empty( $text ) ) { $lines[] = $text; }
		}
		return implode( "\n", $lines );
	}

	/**
	 * SUB: MicroDVD "{100}{200}Hello world." or SubViewer "00:00:01.00,00:00:04.00\nHello"
	 */
	private static function parse_sub( $raw ) {
		$lines = array();
		foreach ( explode( "\n", $raw ) as $line ) {
			// MicroDVD format: {start}{end}text
			$text = preg_replace( '/^\{\d+\}\{\d+\}/', '', $line );
			// SubViewer timestamps.
			if ( preg_match( '/^\d{2}:\d{2}:\d{2}\.\d{2},\d{2}:\d{2}:\d{2}\.\d{2}$/', trim( $text ) ) ) { continue; }
			// Remove formatting tags.
			$text = self::untagged( $text );
			$text = str_replace( '|', ' ', $text ); // MicroDVD uses | for line breaks.
			$text = trim( $text );
			if ( ! empty( $text ) && ! preg_match( '/^\[.*\]$/', $text ) ) {
				$lines[] = $text;
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * A transcript as JSON, in the shapes the common transcription services write.
	 */
	public static function parse_json_transcript( $raw ) {
		$data = json_decode( $raw, true );
		if ( ! $data || ! is_array( $data ) ) {
			return trim( $raw ); // Not JSON: plain text.
		}

		$text = '';

		// { "transcript": [...], "utterances": [...] }
		if ( isset( $data['utterances'] ) && is_array( $data['utterances'] ) ) {
			foreach ( $data['utterances'] as $u ) {
				$speaker = $u['speaker'] ?? '';
				$words   = $u['text'] ?? $u['transcript'] ?? '';
				if ( ! empty( $words ) ) {
					$text .= ( $speaker ? $speaker . ': ' : '' ) . $words . "\n";
				}
			}
			return trim( $text );
		}

		// { "monologues": [{ "speaker": ..., "elements": [{ "value": "word" }] }] }
		if ( isset( $data['monologues'] ) && is_array( $data['monologues'] ) ) {
			foreach ( $data['monologues'] as $mono ) {
				$speaker = $mono['speaker']['name'] ?? $mono['speaker'] ?? '';
				$words = '';
				foreach ( $mono['elements'] ?? array() as $el ) {
					$words .= $el['value'] ?? '';
				}
				if ( ! empty( trim( $words ) ) ) {
					$text .= ( $speaker ? $speaker . ': ' : '' ) . trim( $words ) . "\n";
				}
			}
			return trim( $text );
		}

		// { "segments": [{ "text": "...", "speaker": "..." }] }
		if ( isset( $data['segments'] ) && is_array( $data['segments'] ) ) {
			foreach ( $data['segments'] as $seg ) {
				$speaker = $seg['speaker'] ?? '';
				$words   = $seg['text'] ?? '';
				if ( ! empty( $words ) ) {
					$text .= ( $speaker ? $speaker . ': ' : '' ) . $words . "\n";
				}
			}
			return trim( $text );
		}

		// Flat text array: ["line 1", "line 2", ...]
		if ( isset( $data[0] ) && is_string( $data[0] ) ) {
			return implode( "\n", $data );
		}

		// Another shape: a line for each value, with the names it stands under ("lamp oak 36: 2.5").
		$lines = array();
		$walk  = static function ( array $of, string $under ) use ( &$walk, &$lines ) {
			$list = array_keys( $of ) === array_keys( array_keys( $of ) );
			foreach ( $of as $k => $v ) {
				$name = $list ? $under : trim( $under . ' ' . $k );
				if ( is_array( $v ) ) { $walk( $v, $name ); continue; }
				$v = is_bool( $v ) ? ( $v ? 'yes' : 'no' ) : trim( (string) $v );
				if ( '' !== $v ) { $lines[] = ( '' !== $name ? $name . ': ' : '' ) . $v; }
			}
		};
		$walk( $data, '' );
		return implode( "\n", $lines );
	}
}
