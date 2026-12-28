<?php
/**
 * How an app stores a file the team made: a photo, a clip, a sketch, a page of a paper.
 *
 * WordPress shows every media item to everybody: its list, its page and the feeds name the file, its title and the
 * account that stored it. A team's file is not a page of the website, so every upload road of the apps stores it
 *
 *   - as a private media item (zdz_team_file_post()): WordPress lists it to nobody but its maker and those who may
 *     read private items. What a person sees in the apps does not depend on it: the apps ask their own rules, and the
 *     file itself goes out through the app that owns it (ZDZ_User_Media, a receipt's own link, and so on);
 *   - under a name nobody can guess (zdz_team_file_name()), because the web server hands a file to whoever asks for
 *     its address. The name the file came with stays where people read it: the media row's own `filename` column.
 *
 * media_handle_upload( $field, 0, zdz_team_file_post(), zdz_team_file_overrides() )
 * media_handle_sideload( array( 'name' => zdz_team_file_name( $name ), 'tmp_name' => $tmp ), 0, $title, zdz_team_file_post() )
 *
 * Files stored before this are made private in small steps by the theme (ZDZ_Team_Files), which also gives a visitor who
 * is not signed in nothing of the media list. An app that keeps files without a media row names them there, on the filter
 * zdz_team_file_ids.
 *
 * @package Zorderz\Apps
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'zdz_team_file_post' ) ) {

	/** The media item's own fields: private, whatever else the app sets. */
	function zdz_team_file_post( array $fields = array() ): array {
		$fields['post_status'] = 'private';
		return $fields;
	}

	/** media_handle_upload()'s and wp_handle_upload()'s overrides: no form check (the app made its own), and a random name. */
	function zdz_team_file_overrides( array $more = array() ): array {
		return array( 'unique_filename_callback' => 'zdz_team_file_name_cb' ) + $more + array( 'test_form' => false );
	}

	/** 'zdz-' and 32 random hexadecimal characters, with the file's own ending (lower case, letters and digits only). */
	function zdz_team_file_name( string $name ): string {
		$ext = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		return 'zdz-' . bin2hex( random_bytes( 16 ) ) . ( preg_match( '/^[a-z0-9]{1,8}$/', $ext ) ? '.' . $ext : '' );
	}

	/** wp_unique_filename()'s callback( $dir, $name, $ext ): $name holds the ending too. */
	function zdz_team_file_name_cb( $dir, $name, $ext = '' ): string {
		return zdz_team_file_name( '' !== (string) $ext && ! str_ends_with( (string) $name, (string) $ext ) ? $name . $ext : (string) $name );
	}
}
