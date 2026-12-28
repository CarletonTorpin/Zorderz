<?php
/**
 * What the page that gives a sale to somebody needs of WordPress; what is called is noted.
 *
 * @package Zorderz\Tests
 */
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $u = '' ) {
		return (string) $u;
	}
}
if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $u = '' ) {
		return (string) $u;
	}
}
if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( ...$a ) {
		$GLOBALS['zcc_test_called']['wp_create_nonce'] = $a;
		return '';
	}
}
if ( ! function_exists( 'wp_script_is' ) ) {
	function wp_script_is( ...$a ) {
		$GLOBALS['zcc_test_called']['wp_script_is'] = $a;
		return '';
	}
}
if ( ! function_exists( 'wp_register_script' ) ) {
	function wp_register_script( ...$a ) {
		$GLOBALS['zcc_test_called']['wp_register_script'] = $a;
		return '';
	}
}
if ( ! function_exists( 'wp_add_inline_script' ) ) {
	function wp_add_inline_script( ...$a ) {
		$GLOBALS['zcc_test_called']['wp_add_inline_script'] = $a;
		return '';
	}
}
if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( ...$a ) {
		$GLOBALS['zcc_test_called']['wp_enqueue_script'] = $a;
		return '';
	}
}
if ( ! function_exists( 'wp_localize_script' ) ) {
	function wp_localize_script( ...$a ) {
		$GLOBALS['zcc_test_called']['wp_localize_script'] = $a;
		return '';
	}
}
if ( ! function_exists( 'get_template_directory' ) ) {
	function get_template_directory( ...$a ) {
		$GLOBALS['zcc_test_called']['get_template_directory'] = $a;
		return '';
	}
}
if ( ! function_exists( 'get_template_directory_uri' ) ) {
	function get_template_directory_uri( ...$a ) {
		$GLOBALS['zcc_test_called']['get_template_directory_uri'] = $a;
		return '';
	}
}
if ( ! function_exists( 'zcc_asset_ver' ) ) {
	function zcc_asset_ver( ...$a ) {
		$GLOBALS['zcc_test_called']['zcc_asset_ver'] = $a;
		return '';
	}
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $p = '' ) {
		return 'https://example.test/wp-admin/' . $p;
	}
}
if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field() {}
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $s ) {
		return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) {
		return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $s ) {
		return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $s, $d = null ) {
		echo htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_attr_e' ) ) {
	function esc_attr_e( $s, $d = null ) {
		echo htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s ) {
		return trim( strip_tags( (string) $s ) );
	}
}
