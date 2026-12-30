<?php
/**
 * ZDZ_Turned_Off — Zorderz → Turned off as it ships: every feature that waits for a switch or a value, with whether it is
 * on here and a link to where it is set. For somebody who sets a business up, and for "the other site has a button that is
 * missing here".
 *
 * WHERE THE LIST COMES FROM. Each app says it for itself, in apps/<app>/turned-off.php; the theme's own are in own() below.
 * They meet on the filter zdz_turned_off: app id => { label, rows }. Another plugin may add its own the same way. A row:
 *
 *   label  what the settings page calls it, in the same words
 *   what   which choice there turns it on, in the page's own words too ('' where the label says it all)
 *   page   the settings page (the slug it is registered with); tab: one of its tabs
 *   in     instead of page: where it is, for a switch that is inside an app
 *   needs  switch (the default), or value: it works once something is filled in
 *   on     a function that says whether it is on here: the reader the feature itself asks, never a second opinion
 *
 * test-turned-off.php holds every row against the settings page's own words, so the two cannot drift apart.
 *
 * WHAT IT DOES NOT DO. It turns nothing on: that belongs to the page that explains it. An app that did not start shows no rows.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Turned_Off {

	const PARENT = 'zdz-core-settings';
	const PAGE   = 'zdz-turned-off';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );   // after the pages it leads to
	}

	public static function menu(): void {
		$title = __( 'Turned off as it ships', 'zorderz' );
		add_submenu_page( self::PARENT, $title, $title, 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	/** Its address, for the pages that name it. */
	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	/* ------------------------------------------------------------------ the list */

	/** The theme's own. */
	public static function own(): array {
		$page = 'zdz-core-settings';
		return array(
			array(
				'label' => __( 'Addresses on the map', 'zorderz' ),
				'page'  => $page,
				'on'    => static function () { return 'off' !== ZDZ_Geocoder_Settings::choice()['service']; },
			),
			array(
				'label' => __( 'Place names', 'zorderz' ),
				'page'  => $page,
				'needs' => 'value',
				'on'    => static function () { return null !== ZDZ_Place_Names::kept(); },
			),
			array(
				'label' => __( 'One price for a whole job', 'zorderz' ),
				'page'  => 'zdz-price-book',
				'needs' => 'value',
				'on'    => static function () { return array() !== ZDZ_Price_Book_Packages::all(); },
			),
			array(
				'label' => __( 'Show the usage-records card', 'zorderz' ),
				'what'  => __( 'Ask each person once whether usage records may be kept about them.', 'zorderz' ),
				'page'  => $page,
				'on'    => static function () { return ZDZ_Consent::enabled(); },
			),
			array(
				'label' => __( 'Show my day at the top', 'zorderz' ),
				'what'  => __( 'The next visit, what you are owed, and what waits for a yes, at the top of the home screen.', 'zorderz' ),
				'in'    => __( 'The home screen: Settings, then Choose the apps on home', 'zorderz' ),
				'on'    => static function () { return ZDZ_Home_Start::day_on(); },
			),
			array(
				'label' => __( 'Sign in with a password', 'zorderz' ),
				'what'  => __( 'Let people sign in with a strong password when the emailed code does not come', 'zorderz' ),
				'page'  => $page,
				'on'    => static function () { return ZDZ_Password_Signin::on(); },
			),
			array(
				'label' => __( 'Review Bridge URL', 'zorderz' ),
				'what'  => __( 'Ask your own website whether a customer left a review there, and how many it shows. It needs an address on that website that answers, and its key.', 'zorderz' ),
				'page'  => $page,
				'needs' => 'value',
				'on'    => static function () { return '' !== trim( (string) get_option( 'zdz_core_review_bridge_url', '' ) ); },
			),
			array(
				'label' => __( 'Who opens a stored file', 'zorderz' ),
				'what'  => __( 'One rule on your server closes that. It sends the address to Zorderz, which gives the file only to the people who may see it.', 'zorderz' ),
				'page'  => $page,
				'on'    => static function () { return ZDZ_File_Rule::is_on(); },
			),
			array(
				'label' => __( 'A second reader', 'zorderz' ),
				'page'  => ZDZ_Privacy_View::PAGE,
				'on'    => static function () { return ZDZ_Privacy_View_Net::on(); },
			),
		);
	}

	/**
	 * Everything there is, asked now: app id => { label, rows: [ { label, what, needs, on: bool, in, url } ] }. A feature
	 * whose own code is not here, or cannot say, is left out.
	 */
	public static function all(): array {
		$out = array();
		foreach ( (array) apply_filters( 'zdz_turned_off', array( 'zorderz' => array( 'label' => __( 'The whole site', 'zorderz' ), 'rows' => self::own() ) ) ) as $app => $group ) {
			$rows = array();
			foreach ( is_array( $group ) ? (array) ( $group['rows'] ?? array() ) : array() as $r ) {
				$r = self::ask( $r );
				if ( $r ) {
					$rows[] = $r;
				}
			}
			if ( $rows ) {
				$out[ (string) $app ] = array( 'label' => (string) ( $group['label'] ?? $app ), 'rows' => $rows );
			}
		}
		return $out;
	}

	/** One row with its answer, or null. */
	private static function ask( $r ): ?array {
		if ( ! is_array( $r ) || ! is_string( $r['label'] ?? null ) || '' === $r['label'] || ! is_callable( $r['on'] ?? null ) ) {
			return null;
		}
		try {
			$on = (bool) call_user_func( $r['on'] );
		} catch ( \Throwable $e ) {
			return null;
		}
		$in  = is_string( $r['in'] ?? null ) ? $r['in'] : '';
		$url = '' === $in ? self::link( (string) ( $r['page'] ?? '' ), (string) ( $r['tab'] ?? '' ), $r['label'] ) : '';
		if ( '' === $in && '' === $url ) {
			return null;   // its page is not on this site
		}
		return array(
			'label' => $r['label'],
			'what'  => is_string( $r['what'] ?? null ) ? $r['what'] : '',
			'needs' => 'value' === ( $r['needs'] ?? '' ) ? 'value' : 'switch',
			'on'    => $on,
			'in'    => $in,
			'url'   => $url,
		);
	}

	/**
	 * The page, opened at the feature: the label stands there in the same words, and browsers find words given this way and
	 * mark them. One that does not know it opens the page at its top. '' when the page is not registered.
	 */
	private static function link( string $page, string $tab, string $label ): string {
		$url = '' !== $page ? str_replace( '&#038;', '&', (string) menu_page_url( $page, false ) ) : '';
		if ( '' === $url ) {
			return '';
		}
		return ( '' !== $tab ? add_query_arg( 'tab', $tab, $url ) : $url ) . '#:~:text=' . str_replace( '-', '%2D', rawurlencode( $label ) );
	}

	/* ------------------------------------------------------------------ the page */

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$all  = self::all();
		$rows = $all ? array_merge( ...array_values( array_column( $all, 'rows' ) ) ) : array();
		$on   = count( array_filter( array_column( $rows, 'on' ) ) );
		echo '<div class="wrap zdz-toff"><h1>' . esc_html__( 'Turned off as it ships', 'zorderz' ) . '</h1>';
		echo '<style>.zdz-toff table{max-width:900px}.zdz-toff td{vertical-align:top;overflow-wrap:anywhere}.zdz-toff .is{width:96px;white-space:nowrap}.zdz-toff .is-on{font-weight:600}.zdz-toff td p{margin:2px 0 0;color:#50575e}</style>';
		echo '<p style="max-width:740px">' . esc_html__( 'These features do nothing until you turn them on or fill something in. Not every business needs every one: use this list to find the ones you want. What needs an account somewhere else is on Zorderz → Credentials.', 'zorderz' ) . '</p>';
		/* translators: 1: how many features are on, 2: how many there are */
		echo '<p><strong>' . esc_html( sprintf( __( 'On here: %1$d of %2$d.', 'zorderz' ), $on, count( $rows ) ) ) . '</strong></p>';
		foreach ( $all as $app => $group ) {
			echo '<h2 id="zdz-toff-' . esc_attr( $app ) . '">' . esc_html( $group['label'] ) . '</h2><table class="widefat striped"><tbody>';
			foreach ( $group['rows'] as $r ) {
				echo '<tr><td class="is' . ( $r['on'] ? ' is-on' : '' ) . '">' . esc_html( self::says( $r ) ) . '</td><td>';
				echo '' !== $r['url'] ? '<a href="' . esc_url( $r['url'] ) . '">' . esc_html( $r['label'] ) . '</a>' : esc_html( $r['label'] );
				foreach ( array( $r['what'], $r['in'] ) as $line ) {
					echo '' !== $line ? '<p>' . esc_html( $line ) . '</p>' : '';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}

	private static function says( array $r ): string {
		if ( 'value' === $r['needs'] ) {
			return $r['on'] ? __( 'Filled in', 'zorderz' ) : __( 'Empty', 'zorderz' );
		}
		return $r['on'] ? __( 'On', 'zorderz' ) : __( 'Off', 'zorderz' );
	}
}
