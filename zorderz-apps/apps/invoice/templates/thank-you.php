<?php
/**
 * Built-in on-site thank-you page, shown after payment when no return URL is
 * configured. Its heading and its text are the business's own where it wrote them
 * (ZIC_Words); its name comes from the Business Profile.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$biz      = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::name() : get_bloginfo( 'name' );
$zic_head = ZIC_Words::text( 'thanks_heading' );
$zic_text = ZIC_Words::text( 'thanks_text' );
?>
<!doctype html><html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>"><head><meta charset="utf-8"><title><?php echo esc_html__( 'Thank You', 'zorderz' ); ?></title>
<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">
<link rel="stylesheet" href="<?php echo esc_url( ZIC_PLUGIN_URL . 'assets/css/checkout.css?ver=' . filemtime( ZIC_PLUGIN_DIR . 'assets/css/checkout.css' ) ); ?>"></head>
<body>
<div class="zic-pay zic-thanks">
<h1><?php echo esc_html( '' !== $zic_head ? $zic_head : __( 'Thank you for your payment', 'zorderz' ) ); ?></h1>
<p><?php
// Only an invoice with an email address gets a receipt (ZIC_Mailer::send_client_receipt).
echo nl2br( esc_html( '' !== $zic_text ? $zic_text : sprintf(
	/* translators: %s: business name. */
	empty( $inv['client_email'] ) ? __( '%s has received it.', 'zorderz' ) : __( '%s has received it, and a receipt is on its way by email.', 'zorderz' ),
	$biz
) ) );
?></p>
</div>
</body></html>
