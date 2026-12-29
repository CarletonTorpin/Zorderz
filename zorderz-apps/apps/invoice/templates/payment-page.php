<?php
/**
 * Hosted pay page for /pay/<token>, outside the app shell: a customer reads it.
 *
 * From ZIC_REST::maybe_render_payment_page(): $inv, the invoice or null; $no, why there is nothing to pay on it (WP_Error)
 * or null; $failed, whether a try to pay it failed just now. A paid invoice leads to the thank-you page: the address the
 * business set (zic_thanks_url()), which may be on another host, or the one of this site.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Stripe's own list of what a page has to let in: its scripts, and hooks.stripe.com, where a card's bank shows its check.
header( "Content-Security-Policy: default-src 'self' https://js.stripe.com; script-src 'self' https://js.stripe.com https://*.js.stripe.com 'unsafe-inline'; style-src 'self' 'unsafe-inline'; frame-src 'self' https://js.stripe.com https://*.js.stripe.com https://hooks.stripe.com; connect-src 'self' https://api.stripe.com;" );

if ( empty( $inv ) ) {
	status_header( 404 );
	echo class_exists( 'ZDZ_Share_Link' ) ? ZDZ_Share_Link::not_found_page() : esc_html__( 'There is nothing to show at this address', 'zorderz' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made
	return;
}

$zic_thanks = zic_thanks_url();
if ( $no && 'settled' === $no->get_error_code() ) {
	if ( '' !== $zic_thanks ) {
		wp_redirect( $zic_thanks ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the address an administrator set; wp_safe_redirect() refuses another host and sends the customer to the sign-in page
		exit;
	}
	include ZIC_PLUGIN_DIR . 'templates/thank-you.php';
	exit;
}

$zic_biz  = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::name() : get_bloginfo( 'name' );
$zic_page = home_url( '/pay/' . rawurlencode( (string) $inv['token'] ) );
$zic_file = static function ( $rel ) {   // with the time of the file, so that no browser keeps an older one beside a new page
	$f = ZIC_PLUGIN_DIR . 'assets/' . $rel;
	return ZIC_PLUGIN_URL . 'assets/' . $rel . '?ver=' . rawurlencode( (string) ( file_exists( $f ) ? filemtime( $f ) : ZIC_VERSION ) );
};
?><!doctype html><html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>"><head><meta charset="utf-8"><title><?php
/* translators: %s: the business's name */
echo esc_html( sprintf( __( 'Pay Invoice · %s', 'zorderz' ), $zic_biz ) );
?></title>
<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">
<link rel="stylesheet" href="<?php echo esc_url( $zic_file( 'css/checkout.css' ) ); ?>">
<?php if ( ! $no ) : ?><script src="https://js.stripe.com/v3/"></script><?php endif; ?></head><body>
<div class="zic-pay">
<p class="zic-biz"><?php echo esc_html( $zic_biz ); ?></p>
<h1><?php
/* translators: %d: an invoice's number */
echo esc_html( sprintf( __( 'Invoice #%d', 'zorderz' ), (int) $inv['id'] ) );
?></h1>
<p><?php echo esc_html( $inv['description'] ); ?></p>
<?php if ( $no ) : ?>
<p class="zic-said"><?php echo esc_html( $no->get_error_message() ); ?></p>
</div>
</body></html>
<?php return; endif; ?>
<p><strong><?php echo esc_html( ZIC_Money::text( $inv['amount_cents'], $inv['currency'] ?? '' ) ); ?></strong></p>
<div id="payment-element"></div>
<button id="submit" type="button" hidden><?php esc_html_e( 'Pay', 'zorderz' ); ?></button>
<div id="error-message" role="alert"></div>
</div>
<script>
window.ZIC_TOKEN     = <?php echo wp_json_encode( $inv['token'] ); ?>;
window.ZIC_STRIPE_PK = <?php echo wp_json_encode( get_option( 'zic_stripe_publishable', '' ) ); ?>;
window.ZIC_PI_URL    = <?php echo wp_json_encode( ZIC_REST::payment_intent_url() ); ?>;
window.ZIC_RETURN    = <?php echo wp_json_encode( $zic_page ); ?>;
window.ZIC_THANKS    = <?php echo wp_json_encode( '' !== $zic_thanks ? $zic_thanks : $zic_page . '?zic_paid=1' ); ?>;
window.ZIC_FAILED    = <?php echo $failed ? 'true' : 'false'; ?>;
window.ZIC_SAY       = <?php echo wp_json_encode( array(
	'off'   => __( 'Card payments are not set up here yet. Please contact us.', 'zorderz' ),
	'down'  => ZIC_Payment_Engine::down_words(),
	'look'  => __( 'We could not tell if the payment went through. Please open this page again before you try once more, or contact us.', 'zorderz' ),
	'again' => __( 'The payment did not go through. You can try again, or contact us.', 'zorderz' ),
	'bank'  => __( 'Your bank still has to confirm this payment. Please look for a message about it, or contact us.', 'zorderz' ),
) ); ?>;
</script>
<script src="<?php echo esc_url( $zic_file( 'js/checkout.js' ) ); ?>"></script>
</body></html>
