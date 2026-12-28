<?php
/**
 * The letterhead: the head of every receipt page. ZRCPT_Writer::page() puts the receipt's words under it.
 *
 * Its name, logo, address, phone, licence line, and colours are the Business Profile's; what is not set there is left
 * out (the site's name and Zorderz' own colours stand in). The filter `zrcpt_letterhead_template` can replace it whole.
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'zrcpt_letterhead_identity' ) ) {
    /**
     * What the letterhead says about the business.
     *
     * @return array{name:string,logo_html:string,address:string,phone:string,license:string,primary:string,accent:string,ink:string}
     */
    function zrcpt_letterhead_identity(): array {
        $name = get_bloginfo( 'name' );
        $logo = '';
        $addr = '';
        $phone = '';
        $license = '';
        $primary = '#433FBD';
        $accent  = '#5150D6';
        if ( class_exists( 'ZDZ_Business_Profile' ) ) {
            $name    = ZDZ_Business_Profile::name();
            $logo    = ZDZ_Business_Profile::logo_html( 'wide', 'dark', 40 );
            $addr    = (string) ZDZ_Business_Profile::address_line();
            $phone   = (string) ZDZ_Business_Profile::get( 'contact.phone', '' );
            $license = (string) ZDZ_Business_Profile::get( 'identity.license', '' ); // the business's own licence line, as it wrote it
            $primary = (string) ZDZ_Business_Profile::get( 'brand.ramp.600', $primary );
            $accent  = (string) ZDZ_Business_Profile::get( 'brand.ramp.500', $accent );
        }
        return [
            'name'      => $name,
            'logo_html' => $logo,
            'address'   => $addr,
            'phone'     => $phone,
            'license'   => $license,
            'primary'   => $primary,
            'accent'    => $accent,
            'ink'       => '#ffffff',
        ];
    }
}

if ( ! function_exists( 'zrcpt_render_letterhead' ) ) {
    /**
     * The letterhead of one receipt.
     *
     * @param array $ctx { heading?: string, subheading?: string }
     * @return string HTML, escaped
     */
    function zrcpt_render_letterhead( array $ctx = [] ): string {
        $id       = zrcpt_letterhead_identity();
        $heading  = (string) ( $ctx['heading'] ?? __( 'Completed Work', 'zorderz' ) );
        $sub      = (string) ( $ctx['subheading'] ?? '' );
        $brand    = $id['logo_html'] !== '' ? $id['logo_html'] : '<span class="zrcpt-lh-name">' . esc_html( $id['name'] ) . '</span>';

        $meta = [];
        if ( $id['address'] !== '' ) { $meta[] = esc_html( $id['address'] ); }
        if ( $id['phone'] !== '' )   { $meta[] = esc_html( $id['phone'] ); }
        if ( $id['license'] !== '' ) { $meta[] = esc_html( $id['license'] ); }
        $meta_html = $meta ? '<div class="zrcpt-lh-meta">' . implode( ' &middot; ', $meta ) . '</div>' : '';

        $html  = '<header class="zrcpt-letterhead" style="background:' . esc_attr( $id['primary'] ) . ';color:' . esc_attr( $id['ink'] ) . ';padding:24px 28px;border-radius:8px 8px 0 0;">';
        $html .= '<div class="zrcpt-lh-brand">' . $brand . '</div>';
        $html .= '<h1 class="zrcpt-lh-heading" style="margin:12px 0 0;font-size:22px;">' . esc_html( $heading ) . '</h1>';
        if ( $sub !== '' ) {
            $html .= '<p class="zrcpt-lh-sub" style="margin:4px 0 0;opacity:.85;">' . esc_html( $sub ) . '</p>';
        }
        $html .= $meta_html;
        $html .= '</header>';

        /**
         * The letterhead, for a business that prints its own.
         */
        return (string) apply_filters( 'zrcpt_letterhead_template', $html, $ctx, $id );
    }
}
