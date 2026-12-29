<?php
/**
 * ZANA_Facts_File — the business's facts as one file, on Zorderz → Chat under the list of them.
 *
 * Export writes every fact as a CSV; Import reads one back (ZANA_Company_Facts::import_csv()), adding a fact or replacing
 * the one with the same id. What an import did is said on the page once, to the administrator who ran it: how many facts
 * were saved, and every row that was not, by number and id, with why. Administrators only, with a nonce for each.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Facts_File {

	const IMPORT    = 'zana_facts_import';
	const EXPORT    = 'zana_facts_export';
	const FIELD     = 'zana_facts_csv';
	const NOTE      = 'zana_facts_import_note_';   // a transient a person, read once
	const BYTES_MAX = 1048576;
	const SAID_MAX  = 50;                          // rows named on the page; more are a number

	/** Tests say whether a file came with the request: callable( string $path ) => bool. */
	public static $uploaded = null;

	public static function boot(): void {
		add_action( 'admin_post_' . self::IMPORT, array( __CLASS__, 'post_import' ) );
		add_action( 'admin_post_' . self::EXPORT, array( __CLASS__, 'post_export' ) );
	}

	/** The outcome of this person's last import (once), then the two actions. */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$key  = self::NOTE . (int) get_current_user_id();
		$note = get_transient( $key );
		echo '<h3 id="zana-facts-file">' . esc_html__( 'The facts as a file', 'zorderz' ) . '</h3>';
		if ( is_array( $note ) ) {
			delete_transient( $key );
			echo self::outcome_html( $note );   // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- outcome_html() escapes every word it writes
		}
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::IMPORT ) . '" />';
		wp_nonce_field( self::IMPORT );
		echo '<p><label>' . esc_html__( 'CSV file', 'zorderz' ) . ' <input type="file" name="' . esc_attr( self::FIELD ) . '" accept=".csv,text/csv" required /></label> ';
		submit_button( __( 'Import', 'zorderz' ), 'secondary', 'submit', false );
		echo ' <a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::EXPORT ), self::EXPORT ) ) . '">' . esc_html__( 'Export', 'zorderz' ) . '</a></p>';
		echo '<p class="description">' . esc_html__( 'The first line names the columns: id, category, label, value, tier_limit, sort_order. A row with the id of a fact you have replaces it.', 'zorderz' ) . '</p></form>';
	}

	/** What an import did, in words. $r: { saved, errors[] }. */
	public static function outcome_html( array $r ): string {
		$saved = (int) ( $r['saved'] ?? 0 );
		$errs  = array_values( array_filter( array_map( 'strval', (array) ( $r['errors'] ?? array() ) ), 'strlen' ) );
		/* translators: %d: how many facts */
		$out = '<div class="notice inline ' . ( $errs ? 'notice-warning' : 'notice-success' ) . '"><p>' . esc_html( sprintf( _n( '%d fact saved.', '%d facts saved.', $saved, 'zorderz' ), $saved ) ) . '</p>';
		if ( $errs ) {
			$out .= '<p>' . esc_html__( 'Not imported:', 'zorderz' ) . '</p><ul class="ul-disc">';
			foreach ( array_slice( $errs, 0, self::SAID_MAX ) as $e ) {
				$out .= '<li>' . esc_html( $e ) . '</li>';
			}
			if ( count( $errs ) > self::SAID_MAX ) {
				/* translators: %d: how many more rows */
				$out .= '<li>' . esc_html( sprintf( __( 'and %d more', 'zorderz' ), count( $errs ) - self::SAID_MAX ) ) . '</li>';
			}
			$out .= '</ul>';
		}
		return $out . '</div>';
	}

	/** The file that came with the request, imported; { saved, errors[] } either way. $file: its row of $_FILES. */
	public static function take( $file ): array {
		$no   = function ( string $why ): array { return array( 'saved' => 0, 'errors' => array( $why ) ); };
		$path = is_array( $file ) && is_string( $file['tmp_name'] ?? null ) ? $file['tmp_name'] : '';
		$here = is_callable( self::$uploaded ) ? (bool) call_user_func( self::$uploaded, $path ) : is_uploaded_file( $path );
		if ( '' === $path || ! $here || UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
			return $no( __( 'No file arrived. Choose a CSV file and try again.', 'zorderz' ) );
		}
		if ( (int) @filesize( $path ) > self::BYTES_MAX ) {
			return $no( __( 'The file is larger than 1 MB.', 'zorderz' ) );
		}
		$csv = file_get_contents( $path );   // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the upload just checked with is_uploaded_file(), on this server
		if ( ! is_string( $csv ) || 1 !== preg_match( '//u', $csv ) ) {
			return $no( __( 'The file is not UTF-8 text. Save it as "CSV UTF-8" and try again.', 'zorderz' ) );
		}
		return ZANA_Company_Facts::import_csv( $csv );
	}

	public static function post_import(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), 403 );
		}
		check_admin_referer( self::IMPORT );
		$r           = self::take( $_FILES[ self::FIELD ] ?? null );   // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only its path, size and error are read, and take() checks the path with is_uploaded_file()
		$r['errors'] = array_slice( $r['errors'], 0, 200 );
		set_transient( self::NOTE . (int) get_current_user_id(), $r, 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=' . ZANA_Settings::PAGE . '#zana-facts-file' ) );
		exit;
	}

	public static function post_export(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), 403 );
		}
		check_admin_referer( self::EXPORT );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="facts.csv"' );
		echo ZANA_Company_Facts::export_csv();   // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a CSV download, not a page; export_csv() quotes every cell and defuses formulas
		exit;
	}
}
