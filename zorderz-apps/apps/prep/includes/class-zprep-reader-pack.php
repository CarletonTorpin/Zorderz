<?php
/**
 * ZPREP_Reader_Pack — what Prep's reader takes from an Identity Pack.
 *
 *   catalog.yml      prep.reader_words   the business's words for its notes: { pieces, colors, brands, short_forms,
 *                                        ordinary }, each a list (ZPREP_Reader_Words). The names of the catalog and the
 *                                        roll colours are read already; a word that is held private can never be added.
 *   rules.yml        prep.reader         { road: both|router|gateway, lines: strict|coded, seconds: 20 to 170,
 *                                        tell_team: true|false } (ZPREP_AI)
 *   connections.yml  prep.backup_model   the gateway model that reads when the first gives nothing (Model Registry slot
 *                                        prep_backup)
 *
 * Registered on the Identity Pack's consumer registry. Each value is checked the way its reader checks it; revert puts
 * each option back exactly as it was, including "not set at all".
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Reader_Pack {

	public static function register( $consumers ) {
		$consumers                = is_array( $consumers ) ? $consumers : array();
		$consumers['prep-reader'] = array(
			'label'    => __( 'Prep, the Ai that reads notes', 'zorderz' ),
			'files'    => array( 'catalog', 'rules', 'connections' ),
			'paths'    => array( 'catalog' => array( 'prep.reader_words' ), 'rules' => array( 'prep.reader' ), 'connections' => array( 'prep.backup_model' ) ),
			'preview'  => array( __CLASS__, 'preview' ),
			'apply'    => array( __CLASS__, 'apply' ),
			'snapshot' => array( __CLASS__, 'snapshot' ),
			'restore'  => array( __CLASS__, 'restore' ),
		);
		return $consumers;
	}

	/** The option of the backup model's slot. */
	public static function backup_opt(): string {
		return ( class_exists( 'ZDZ_Model_Registry' ) ? ZDZ_Model_Registry::OPT_PREFIX : 'zdz_model_slot_' ) . ZPREP_AI::BACKUP_SLOT;
	}

	/** A model's name as it may be stored: letters, digits, spaces and . _ : / - , at most 100 characters; anything else is ''. PURE. */
	public static function clean_model( $raw ): string {
		$m = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		return preg_match( '/^[A-Za-z0-9][A-Za-z0-9 ._:\/\-]{0,99}$/', $m ) ? $m : '';
	}

	/** Where each option comes from: option => [ file, path ]. */
	private static function sources(): array {
		return array(
			ZPREP_Reader_Words::OPT => array( 'catalog', 'prep.reader_words' ),
			ZPREP_AI::OPT           => array( 'rules', 'prep.reader' ),
			self::backup_opt()      => array( 'connections', 'prep.backup_model' ),
		);
	}

	/** option => value the pack would write. PURE. */
	public static function plan( array $files ): array {
		$out   = array();
		$words = $files['catalog']['prep']['reader_words'] ?? null;
		if ( is_array( $words ) ) {
			$out[ ZPREP_Reader_Words::OPT ] = ZPREP_Reader_Words::clean( $words );
		}
		$reader = $files['rules']['prep']['reader'] ?? null;
		if ( is_array( $reader ) ) {
			$out[ ZPREP_AI::OPT ] = ZPREP_AI::clean_options( $reader );
		}
		$model = self::clean_model( $files['connections']['prep']['backup_model'] ?? '' );
		if ( '' !== $model ) {
			$out[ self::backup_opt() ] = $model;
		}
		return $out;
	}

	public static function preview( array $files ) {
		$rows = array();
		foreach ( self::plan( $files ) as $opt => $val ) {
			$was = get_option( $opt, null );
			if ( $was !== $val ) {
				list( $file, $path ) = self::sources()[ $opt ];
				$rows[]              = array(
					'file' => $file,
					'path' => $path,
					'from' => null === $was ? __( '(none)', 'zorderz' ) : wp_json_encode( $was ),
					'to'   => wp_json_encode( $val ),
				);
			}
		}
		return $rows;
	}

	public static function snapshot( array $files = array(), $slug = '' ) {
		$keep = array();
		foreach ( array_keys( self::plan( $files ) ) as $opt ) {
			$keep[ $opt ] = get_option( $opt, null );
		}
		return $keep;
	}

	public static function apply( array $files, $slug = '' ) {
		$msgs = array();
		foreach ( self::plan( $files ) as $opt => $val ) {
			update_option( $opt, $val, false );
			/* translators: %s: a pack path. */
			$msgs[] = sprintf( __( 'Prep: %s applied.', 'zorderz' ), self::sources()[ $opt ][1] );
		}
		ZPREP_Reader_Words::flush();
		return $msgs;
	}

	public static function restore( $kept ) {
		foreach ( is_array( $kept ) ? $kept : array() as $opt => $val ) {
			if ( isset( self::sources()[ $opt ] ) ) {
				null === $val ? delete_option( $opt ) : update_option( $opt, $val, false );
			}
		}
		ZPREP_Reader_Words::flush();
		return array( __( 'Prep: the words the Ai may read, who reads and the backup model put back.', 'zorderz' ) );
	}
}
