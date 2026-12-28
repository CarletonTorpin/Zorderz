<?php
/**
 * What the Commission form needs of WordPress and of the theme, for tests of its page.
 *
 * @package Zorderz
 */

namespace Zorderz {
	if ( ! interface_exists( '\Zorderz\Widget_App_Interface' ) ) {
		interface Widget_App_Interface {} // phpcs:ignore Generic.Files.OneObjectStructurePerFile -- the theme's interface, without the theme
	}
}

namespace {
	if ( ! function_exists( 'esc_html' ) ) {
		function esc_html( $s ) {
			return htmlspecialchars( (string) $s, ENT_QUOTES );
		}
	}
	if ( ! function_exists( 'esc_attr' ) ) {
		function esc_attr( $s ) {
			return htmlspecialchars( (string) $s, ENT_QUOTES );
		}
	}
	if ( ! function_exists( 'esc_html__' ) ) {
		function esc_html__( $s, $d = null ) {
			return htmlspecialchars( (string) $s, ENT_QUOTES );
		}
	}
	if ( ! function_exists( 'esc_html_e' ) ) {
		function esc_html_e( $s, $d = null ) {
			echo htmlspecialchars( (string) $s, ENT_QUOTES );
		}
	}
	if ( ! function_exists( 'esc_attr_e' ) ) {
		function esc_attr_e( $s, $d = null ) {
			echo htmlspecialchars( (string) $s, ENT_QUOTES );
		}
	}
}
