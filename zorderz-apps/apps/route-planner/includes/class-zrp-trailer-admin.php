<?php
/**
 * ZRP_Trailer_Admin -- Zorderz -> Route Planner: how a place to park the trailer is chosen, and each place's rules.
 *
 *   The sign trailer   the gust limit, the hour it is back by where it may not stay the night, how far apart the spots of
 *                      one search stand; whether the Ai may read places' rules, how much a reading may cost, how often it
 *                      is made again, and whether every place is read ahead of time.
 *   Trailer rules      one row per place on the list: what its rules were read to say about a parked sign trailer, what that
 *                      rests on (each answer's section, link and a short quote), who said so and when. Read again; Confirm
 *                      (the reading as it stands); Correct (a person's word, which stands until a later reading disagrees).
 *
 * The same settings from an Identity Pack:
 *   rules.yml        marketing.trailer               { gust_mph: 25 (or gust_kmh: 40), back_by: "20:00", apart_m: 500,
 *                                                      weight_lb: 1200 (or weight_kg: 540) }
 *   territories.yml  canvassing.school_layer         the region's map of schools (ZRP_Schools)
 *                    canvassing.rules_region_words   what the state's or the country's own law calls a sign on a trailer
 *                    canvassing.rules_default_place  the place whose rules hold where the road map names none, by its code
 * A pack never lets the Ai read: that costs money, so an administrator turns it on here.
 *
 * It stands on the settings page's own hooks. Speeds and distances are typed in the units the Business Profile uses, and a page
 * drawn before a part was there leaves that part as it was. Everything here needs manage_options and a nonce; a place's rules
 * also ask for the admin tier.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Trailer_Admin {

	const KMH = 1.609344;
	const MI  = 1609.344;
	const FT  = 0.3048;

	public static function boot() {
		add_filter( 'zrp_admin_posted', array( __CLASS__, 'posted' ) );
		add_action( 'zrp_admin_post', array( __CLASS__, 'press' ), 10, 0 );
		add_action( 'zrp_admin_form', array( __CLASS__, 'form' ), 20 );
		add_action( 'zrp_admin_after', array( __CLASS__, 'table' ), 20, 0 );
		add_filter( 'zrp_pack_entries', array( __CLASS__, 'pack_entries' ) );
	}

	/* ------------------------------------------------------------------ units */

	/** A stored figure as the form shows it. $per: how many of the shown units one stored unit is. */
	public static function shown( $stored, $per, $places = 0 ) { return round( (float) $stored * $per, $places ) + 0; }

	/** What was typed, in the unit it is stored in. A figure left as it was shown stays exactly what was stored; no number, too. Pure. */
	public static function typed( $typed, $stored, $per, $places = 0 ) {
		if ( ! is_numeric( $typed ) || abs( (float) $typed - self::shown( $stored, $per, $places ) ) < 1e-6 ) {
			return $stored;
		}
		return (float) $typed / $per;
	}

	private static function speed_per( $metric ) { return $metric ? self::KMH : 1; }
	private static function far_per( $metric ) { return $metric ? 1 : 1 / self::MI; }
	private static function corner_per( $metric ) { return $metric ? self::FT : 1; }
	private static function weight_per( $metric ) { return $metric ? ZRP_Rules::LB_KG : 1; }

	/* ------------------------------------------------------------------ Save */

	/** The settings as posted, with this part's in them. */
	public static function posted( $s ) {
		$s = is_array( $s ) ? $s : array();
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'zrp_save' ) || ! isset( $_POST['zrp_trailer_units'] ) ) {
			return $s;
		}
		$metric = 'metric' === sanitize_key( wp_unslash( $_POST['zrp_trailer_units'] ) );   // the units the page was drawn in
		$get    = function ( $k ) { return isset( $_POST[ $k ] ) && is_scalar( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; }; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked at the top of posted()
		$s['trailer_gust_mph'] = round( (float) self::typed( $get( 'trailer_gust' ), $s['trailer_gust_mph'] ?? 20, self::speed_per( $metric ), $metric ? 0 : 1 ), 1 );
		$s['trailer_spread_m'] = (int) round( (float) self::typed( $get( 'trailer_spread' ), $s['trailer_spread_m'] ?? 500, self::far_per( $metric ), $metric ? 0 : 1 ) );
		$s['trailer_weight_lb'] = (int) round( (float) self::typed( $get( 'trailer_weight' ), $s['trailer_weight_lb'] ?? 0, self::weight_per( $metric ) ) );
		foreach ( array( 'trailer_evening', 'trailer_rules_cap_usd', 'trailer_reread_days' ) as $k ) {
			if ( is_numeric( $get( $k ) ) ) {
				$s[ $k ] = (float) $get( $k );
			}
		}
		$s['trailer_read_rules']  = '' === $get( 'trailer_read_rules' ) ? 0 : 1;
		$s['trailer_read_ahead']  = '' === $get( 'trailer_read_ahead' ) ? 0 : 1;
		$s['rules_region_words']  = $get( 'rules_region_words' );
		$s['rules_default_place'] = $get( 'rules_default_place' );
		return $s;
	}

	/** Read again, Confirm or Save the correction, pressed under Trailer rules. */
	public static function press() {
		if ( ! isset( $_POST['zrp_rules'] ) || ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'zrp_rules' ) ) {
			return;
		}
		$get = function ( $k ) { return isset( $_POST[ $k ] ) && is_scalar( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; }; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked at the top of press()
		$jur = strtoupper( $get( 'jur' ) );
		$uid = get_current_user_id();
		switch ( sanitize_key( $get( 'zrp_rules' ) ) ) {
			case 'read':
				$r = ZRP_Rules::read_again( $jur, $uid );
				break;
			case 'confirm':
				$r = ZRP_Rules::set_person( $jur, $uid, null );
				break;
			case 'correct':
				$r = ZRP_Rules::set_person( $jur, $uid, self::correction( $get, ZRP_Rules::effective( $jur ) ) );
				break;
			default:
				return;
		}
		if ( is_wp_error( $r ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $r->get_error_message() ) . '</p></div>';
			return;
		}
		/* translators: %s: a place */
		echo '<div class="notice notice-success"><p>' . esc_html( sprintf( __( '%s: done.', 'zorderz' ), ZRP_Rules::name_of( $jur ) ) ) . '</p></div>';
	}

	/** A correction as typed, the corner's distance turned into the feet it is kept in, never a shorter one than was typed. */
	public static function correction( callable $get, array $e ) {
		$use = $e['person'] ?: ( $e['ai'] ?: array() );
		$per = self::corner_per( 'm' === $get( 'corner_unit' ) );
		return array(
			'street'    => sanitize_key( $get( 'street' ) ),
			'max_hours' => (int) $get( 'max_hours' ),
			'overnight' => sanitize_key( $get( 'overnight' ) ),
			'from'      => $get( 'from' ),
			'to'        => $get( 'to' ),
			'corner_ft' => (int) ceil( (float) self::typed( $get( 'corner' ), (int) ( $use['corner_ft']['value'] ?? 0 ), $per, 1 ) - 1e-6 ),
			'section'   => $get( 'section' ),
			'url'       => esc_url_raw( $get( 'url' ) ),
			'note'      => $get( 'note' ),
		);
	}

	/* ------------------------------------------------------------------ the form */

	/** One number field with its unit after it. Escaped. */
	private static function number( $name, $value, array $more, $unit ) {
		$h = '<input type="number" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"';
		foreach ( $more + array( 'style' => 'width:6em' ) as $k => $v ) {
			$h .= ' ' . $k . '="' . esc_attr( (string) $v ) . '"';
		}
		return $h . '> ' . esc_html( $unit );
	}

	public static function form( $s ) {
		$s      = ZRP_Trailer::clean_settings( (array) $s );
		$metric = ZRP_Weather::metric();
		$places = zrp_trailer_jurisdictions();
		$why    = ZRP_Rules::why_not();
		$school = ZRP_Schools::source_label();
		$gust   = self::number( 'trailer_gust', self::shown( $s['trailer_gust_mph'], self::speed_per( $metric ), $metric ? 0 : 1 ), array( 'min' => 1, 'max' => $metric ? 160 : 100, 'step' => 'any' ), $metric ? 'km/h' : 'mph' );
		$spread = self::number( 'trailer_spread', self::shown( $s['trailer_spread_m'], self::far_per( $metric ), $metric ? 0 : 1 ), array( 'min' => $metric ? 200 : 0.1, 'max' => $metric ? 5000 : 3, 'step' => 'any' ), $metric ? 'm' : 'mi' );
		?>
		<h2 id="park-the-trailer"><?php esc_html_e( 'The sign trailer', 'zorderz' ); ?></h2>
		<input type="hidden" name="zrp_trailer_units" value="<?php echo $metric ? 'metric' : 'us'; ?>">
		<p><?php esc_html_e( 'Park the trailer finds places to leave the trailer: near the entrances of neighborhoods, by how many homes pass, clear of the corners, on the first day that fits the forecast and the place\'s own rules. Starting values; set your own:', 'zorderz' ); ?></p>
		<p><label><?php esc_html_e( 'Not a day for the sign when gusts are over', 'zorderz' ); ?> <?php echo $gust; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in number() ?></label> <?php esc_html_e( 'at any hour of the stay.', 'zorderz' ); ?></p>
		<p><label><?php esc_html_e( 'Where a trailer may not stay the night, it is back the same day by', 'zorderz' ); ?> <?php echo self::number( 'trailer_evening', $s['trailer_evening'], array( 'min' => 12, 'max' => 23, 'style' => 'width:5em' ), ':00' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in number() ?></label></p>
		<p><label><?php esc_html_e( 'The spots of one search stand at least this far apart:', 'zorderz' ); ?> <?php echo $spread; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in number() ?></label> <?php esc_html_e( '(each at a different entrance)', 'zorderz' ); ?></p>
		<p><?php
			/* translators: %s: who publishes the map of schools */
			echo esc_html( '' !== $school ? sprintf( __( 'Schools come from: %s.', 'zorderz' ), $school ) : __( 'No map of schools is set for this site, so a search cannot look near schools. An Identity Pack can name the region\'s own (territories.yml, canvassing.school_layer); without one, the open street map is used wherever Doorhangers uses it.', 'zorderz' ) );
		?> <?php esc_html_e( 'School days, days without school and school hours are set in Doorhangers\' settings, one list for both apps.', 'zorderz' ); ?></p>
		<h3><?php esc_html_e( 'What each place\'s rules say', 'zorderz' ); ?></h3>
		<p><?php esc_html_e( 'A spot is only offered where the place\'s own rules were read and found to let a trailer stand there. A person can write them in below. Or the Ai reads them: once per place, from the official pages it finds on the web, with the section, the page and the day kept so anyone can check. What it cannot tell is "not clear", and that is never offered. It is what the rules were read to say, not legal advice.', 'zorderz' ); ?></p>
		<p><label><input type="checkbox" name="trailer_read_rules" value="1" <?php checked( $s['trailer_read_rules'], 1 ); ?>> <?php esc_html_e( 'The Ai may read places\' rules (off until you turn it on: each reading costs money, inside your monthly Ai budget).', 'zorderz' ); ?></label>
		<?php if ( $s['trailer_read_rules'] && '' !== $why ) : ?><br><strong><?php echo esc_html( $why ); ?></strong><?php endif; ?></p>
		<p><label><?php esc_html_e( 'One reading may cost at most US$', 'zorderz' ); ?> <?php echo self::number( 'trailer_rules_cap_usd', $s['trailer_rules_cap_usd'], array( 'min' => 0.1, 'max' => 5, 'step' => '0.05', 'style' => 'width:5em' ), '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in number() ?></label> <label><?php esc_html_e( 'and is made again after', 'zorderz' ); ?> <?php echo self::number( 'trailer_reread_days', $s['trailer_reread_days'], array( 'min' => 7, 'max' => 3650, 'style' => 'width:5em' ), __( 'days', 'zorderz' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in number() ?></label></p>
		<p><label><input type="checkbox" name="trailer_read_ahead" value="1" <?php checked( $s['trailer_read_ahead'], 1 ); ?>> <?php
			$n = count( $places );
			/* translators: 1: how many places, 2: an amount of money */
			echo esc_html( sprintf( _n( 'Read every place ahead of time, one at a time, so a search never waits: at most %1$d reading in any 30 days, tries that failed counted (US$%2$s at the most above).', 'Read every place ahead of time, one at a time, so a search never waits: at most %1$d readings in any 30 days, tries that failed counted (US$%2$s at the most above).', $n, 'zorderz' ), $n, number_format( $n * $s['trailer_rules_cap_usd'], 2 ) ) );
		?></label></p>
		<p><label for="zrp-region-words"><?php esc_html_e( 'What the state\'s or the country\'s own law calls a sign on a parked trailer, if you know it (added to the question, so the right rule is looked for):', 'zorderz' ); ?></label><br>
		<input type="text" id="zrp-region-words" name="rules_region_words" maxlength="400" class="large-text" style="max-width:900px" value="<?php echo esc_attr( $s['rules_region_words'] ); ?>"></p>
		<p><label><?php esc_html_e( 'What the trailer weighs with its sign, for rules that go by weight (0: not said):', 'zorderz' ); ?> <?php echo self::number( 'trailer_weight', self::shown( $s['trailer_weight_lb'], self::weight_per( $metric ) ), array( 'min' => 0, 'max' => $metric ? 9000 : 20000, 'step' => 'any' ), $metric ? 'kg' : 'lb' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in number() ?></label></p>
		<p><label for="zrp-default-place"><?php esc_html_e( 'Where the road map does not say whose street it is, the rules of this place hold:', 'zorderz' ); ?></label>
		<select id="zrp-default-place" name="rules_default_place">
			<option value=""><?php esc_html_e( '(not known: such a street is shown, never offered)', 'zorderz' ); ?></option>
			<?php foreach ( $places as $code => $j ) : ?>
				<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $s['rules_default_place'], (string) $code ); ?>><?php echo esc_html( $j['name'] ); ?></option>
			<?php endforeach; ?>
		</select> <?php esc_html_e( 'For a business that works in one town. The card says that the map did not say it.', 'zorderz' ); ?></p>
		<?php
	}

	/* ------------------------------------------------------------------ the table of rules */

	private static function words() {
		return array( 'allowed' => __( 'Allowed', 'zorderz' ), 'not_allowed' => __( 'Not allowed', 'zorderz' ), 'no_ban_found' => __( 'No ban found', 'zorderz' ), 'none_found' => __( 'No rule found', 'zorderz' ), 'unclear' => __( 'Not clear', 'zorderz' ), 'not_read' => __( 'Not read yet', 'zorderz' ) );
	}

	public static function table() {
		$places = zrp_trailer_jurisdictions();
		$ready  = ZRP_Rules::may_read();
		?>
		<h2 id="trailer-rules"><?php esc_html_e( 'Trailer rules', 'zorderz' ); ?></h2>
		<p><?php esc_html_e( 'What each place\'s own rules were read to say about a sign trailer parked on a street. Every answer names its section and links to the official page it is on; one with no such source is Not clear, never Allowed. This is not legal advice: the section is there so anyone can check it, and rules change.', 'zorderz' ); ?></p>
		<?php if ( ! $places ) : ?>
			<p><em><?php esc_html_e( 'No place is named yet. Fill in Names of places above, and each one gets a row here.', 'zorderz' ); ?></em></p>
			<?php
			return;
		endif;
		?>
		<table class="widefat striped" style="max-width:1200px"><thead><tr><th><?php esc_html_e( 'Place', 'zorderz' ); ?></th><th><?php esc_html_e( 'On a street', 'zorderz' ); ?></th><th><?php esc_html_e( 'Longest stay', 'zorderz' ); ?></th><th><?php esc_html_e( 'Overnight', 'zorderz' ); ?></th><th><?php esc_html_e( 'From a corner', 'zorderz' ); ?></th><th><?php esc_html_e( 'What it rests on', 'zorderz' ); ?></th><th><?php esc_html_e( 'Said by', 'zorderz' ); ?></th><th></th></tr></thead><tbody>
		<?php foreach ( $places as $jur => $j ) : $e = ZRP_Rules::effective( (string) $jur ); ?>
			<tr>
				<td><strong><?php echo esc_html( $j['name'] ); ?></strong><br><code><?php echo esc_html( $jur ); ?></code></td>
				<td><?php echo esc_html( self::words()[ $e['street'] ] ?? $e['street'] ); ?><?php echo $e['conflict'] ? '<br><strong>' . esc_html__( 'A person and a later reading disagree.', 'zorderz' ) . '</strong>' : ''; ?><?php echo $e['wait'] ? '<br><em>' . esc_html__( 'Being read…', 'zorderz' ) . '</em>' : ''; ?></td>
				<td><?php echo $e['stay_stated'] ? esc_html( ZRP_Rules::stay_words( $e['max_hours'] ) ) : esc_html__( 'none found', 'zorderz' ); ?></td>
				<td><?php
					/* translators: %s: "overnight", "1 am to 5 am" */
					echo esc_html( 'not_allowed' === $e['overnight'] ? sprintf( __( 'Not %s', 'zorderz' ), ZRP_Rules::ban_words( $e ) ) : ( self::words()[ $e['overnight'] ] ?? $e['overnight'] ) );
				?></td>
				<td><?php echo esc_html( self::corner_words( $e['corner_ft'] ) ); ?><?php echo $e['corner_stated'] ? '' : '<br><small>' . esc_html__( 'none found: the usual distance is kept', 'zorderz' ) . '</small>'; ?></td>
				<td style="max-width:420px"><?php self::rests_on( $e ); ?></td>
				<td><?php echo esc_html( implode( ', ', array_filter( array( $e['by'], $e['on'] ), 'strlen' ) ) ); ?></td>
				<td><?php self::presses( (string) $jur, $e, $ready ); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody></table>
		<?php
	}

	private static function corner_words( $ft ) { return ZRP_Weather::metric() ? self::shown( $ft, self::FT, 1 ) . ' m' : (int) $ft . ' ft'; }

	/** What a place's answers rest on: the section as a link, a short quote, why one is not clear, and where was looked. */
	private static function rests_on( array $e ) {
		$use   = $e['person'] ?: $e['ai'];
		$parts = array( 'street' => __( 'Street', 'zorderz' ), 'max_hours' => __( 'Stay', 'zorderz' ), 'overnight' => __( 'Overnight', 'zorderz' ), 'corner_ft' => __( 'Corner', 'zorderz' ), 'private_lot' => __( 'Private land', 'zorderz' ) );
		if ( ! $use ) {
			echo esc_html( $e['error'] );
			return;
		}
		foreach ( $parts as $k => $t ) {
			$x = is_array( $use[ $k ] ?? null ) ? $use[ $k ] : array();
			if ( empty( $x['section'] ) && empty( $x['why'] ) ) {
				continue;
			}
			$sec = (string) ( $x['section'] ?? '' );
			echo '<div><em>' . esc_html( $t ) . ':</em> ';
			if ( ! empty( $x['url'] ) ) {
				echo '<a href="' . esc_url( $x['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( '' !== $sec ? $sec : __( 'the page', 'zorderz' ) ) . '</a>';
			} else {
				echo esc_html( $sec );
			}
			echo ! empty( $x['quote'] ) ? ' “' . esc_html( $x['quote'] ) . '”' : '';
			echo ! empty( $x['why'] ) ? ' <small>(' . esc_html( $x['why'] ) . ')</small>' : '';
			echo '</div>';
		}
		if ( ! empty( $use['street']['says'] ) ) {
			echo '<div><small>' . esc_html( $use['street']['says'] ) . '</small></div>';
		}
		if ( ! empty( $use['searched'] ) ) {
			/* translators: %s: chapters of a place's rules */
			echo '<div><small>' . esc_html( sprintf( __( 'Looked in: %s', 'zorderz' ), implode( '; ', (array) $use['searched'] ) ) ) . '</small></div>';
		}
		if ( $e['conflict'] && $e['ai'] && $e['person'] ) {
			$say = function ( $x ) { return self::words()[ $x['street']['verdict'] ?? '' ] ?? ''; };
			/* translators: 1: a person's answer, 2: a later reading's answer */
			echo '<div><small>' . esc_html( sprintf( __( 'The person: %1$s. The later reading: %2$s.', 'zorderz' ), $say( $e['person'] ), $say( $e['ai'] ) ) ) . '</small></div>';
		}
	}

	/** One choice list of the correction. Escaped. */
	private static function pick( $name, array $from, $now ) {
		$h = '<select name="' . esc_attr( $name ) . '">';
		foreach ( $from as $v ) {
			$h .= '<option value="' . esc_attr( $v ) . '"' . ( $now === $v ? ' selected' : '' ) . '>' . esc_html( self::words()[ $v ] ) . '</option>';
		}
		return $h . '</select>';
	}

	/** Read again, Confirm and Correct for one place. The correction starts from the answers as they are stored; not clear unless one is. */
	private static function presses( $jur, array $e, $ready ) {
		$use    = $e['person'] ?: ( $e['ai'] ?: array() );
		$metric = ZRP_Weather::metric();
		$street = in_array( $e['street'], array( 'allowed', 'not_allowed', 'no_ban_found' ), true ) ? $e['street'] : 'unclear';
		?>
		<form method="post" action="#trailer-rules" style="display:inline"><?php wp_nonce_field( 'zrp_rules' ); ?><input type="hidden" name="jur" value="<?php echo esc_attr( $jur ); ?>"><button class="button" name="zrp_rules" value="read"<?php echo ! $ready || $e['wait'] ? ' disabled' : ''; ?>><?php echo $e['ai'] ? esc_html__( 'Read again', 'zorderz' ) : esc_html__( 'Read', 'zorderz' ); ?></button>
		<?php if ( $e['ai'] ) : ?><button class="button" name="zrp_rules" value="confirm"><?php esc_html_e( 'Confirm', 'zorderz' ); ?></button><?php endif; ?></form>
		<details><summary><?php $use ? esc_html_e( 'Correct', 'zorderz' ) : esc_html_e( 'Write them in', 'zorderz' ); ?></summary><form method="post" action="#trailer-rules"><?php wp_nonce_field( 'zrp_rules' ); ?><input type="hidden" name="jur" value="<?php echo esc_attr( $jur ); ?>"><input type="hidden" name="corner_unit" value="<?php echo $metric ? 'm' : 'ft'; ?>">
			<p><label><?php esc_html_e( 'On a street', 'zorderz' ); ?> <?php echo self::pick( 'street', array( 'unclear', 'allowed', 'not_allowed', 'no_ban_found' ), $street ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in pick() ?></label></p>
			<p><label><?php esc_html_e( 'Longest stay', 'zorderz' ); ?> <?php echo self::number( 'max_hours', (int) ( $use['max_hours']['value'] ?? 0 ), array( 'min' => 0, 'max' => 720, 'style' => 'width:5em' ), __( 'hours (0: none stated)', 'zorderz' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in number() ?></label></p>
			<p><label><?php esc_html_e( 'Overnight', 'zorderz' ); ?> <?php echo self::pick( 'overnight', array( 'unclear', 'allowed', 'not_allowed', 'none_found' ), $e['overnight'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in pick() ?></label>
			<label><?php esc_html_e( 'not from', 'zorderz' ); ?> <input type="text" name="from" maxlength="5" pattern="\d{1,2}(:[0-5]\d)?" value="<?php echo esc_attr( $e['night'][0] ); ?>" placeholder="22:00" style="width:4.5em"></label> <label><?php esc_html_e( 'to', 'zorderz' ); ?> <input type="text" name="to" maxlength="5" pattern="\d{1,2}(:[0-5]\d)?" value="<?php echo esc_attr( $e['night'][1] ); ?>" placeholder="6:00" style="width:4.5em"></label> <small><?php esc_html_e( '24-hour clock', 'zorderz' ); ?></small></p>
			<p><label><?php esc_html_e( 'From a corner', 'zorderz' ); ?> <?php echo self::number( 'corner', self::shown( (int) ( $use['corner_ft']['value'] ?? 0 ), self::corner_per( $metric ), 1 ), array( 'min' => 0, 'max' => $metric ? 300 : 1000, 'step' => 'any', 'style' => 'width:5em' ), $metric ? __( 'm (0: none stated)', 'zorderz' ) : __( 'ft (0: none stated)', 'zorderz' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in number() ?></label></p>
			<p><label><?php esc_html_e( 'Section', 'zorderz' ); ?> <input type="text" name="section" maxlength="40" value=""></label> <label><?php esc_html_e( 'Link', 'zorderz' ); ?> <input type="url" name="url" value="" placeholder="https://"></label><br><small><?php esc_html_e( 'for the answers you change; the others keep their own', 'zorderz' ); ?></small></p>
			<p><label><?php esc_html_e( 'Note', 'zorderz' ); ?> <input type="text" name="note" maxlength="300" style="width:24em"></label></p>
			<p><button class="button" name="zrp_rules" value="correct"><?php esc_html_e( 'Save the correction', 'zorderz' ); ?></button></p>
		</form></details>
		<?php
	}

	/* ------------------------------------------------------------------ the same settings from an Identity Pack */

	public static function pack_entries( $rows ) {
		$row  = function ( $file, $path, $label, $plan ) { return array( 'file' => $file, 'path' => $path, 'label' => $label, 'plan' => array( __CLASS__, $plan ) ); };
		$rows = is_array( $rows ) ? $rows : array();
		$rows[] = $row( 'rules', 'marketing.trailer', __( 'The sign trailer', 'zorderz' ), 'plan_trailer' );
		$rows[] = $row( 'territories', 'canvassing.school_layer', __( 'Map of schools', 'zorderz' ), 'plan_schools' );
		$rows[] = $row( 'territories', 'canvassing.rules_region_words', __( 'Words of the region\'s law', 'zorderz' ), 'plan_words' );
		$rows[] = $row( 'territories', 'canvassing.rules_default_place', __( 'Whose rules hold where the road map does not say', 'zorderz' ), 'plan_place' );
		return $rows;
	}

	private static function refuse( array &$plan, $path, $why ) {
		$plan['refused'][] = array( 'path' => $path, 'why' => $why );
	}

	/** rules.yml marketing.trailer. */
	public static function plan_trailer( $value ) {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'marketing.trailer';
		if ( ! is_array( $value ) ) {
			self::refuse( $plan, $path, __( 'Write gust_mph (or gust_kmh), back_by, apart_m and weight_lb (or weight_kg) under it.', 'zorderz' ) );
			return $plan;
		}
		ZDZ_Identity_Pack::refuse_extra( $plan, $path, $value, array( 'gust_mph', 'gust_kmh', 'back_by', 'apart_m', 'weight_lb', 'weight_kg' ) );
		$gust = isset( $value['gust_mph'] ) ? 'gust_mph' : ( isset( $value['gust_kmh'] ) ? 'gust_kmh' : '' );
		if ( '' !== $gust ) {
			$v = is_numeric( $value[ $gust ] ) ? round( (float) $value[ $gust ] / ( 'gust_kmh' === $gust ? self::KMH : 1 ), 1 ) + 0 : 0;
			if ( $v < 1 || $v > 100 ) {
				self::refuse( $plan, "$path.$gust", __( 'A wind speed: 1 to 100 mph (gust_mph) or 2 to 160 km/h (gust_kmh).', 'zorderz' ) );
			} else {
				ZDZ_Identity_Pack::plan_key( $plan, "$path.$gust", 'zrp_settings', 'trailer_gust_mph', self::whole( $v ) );
			}
		}
		if ( isset( $value['back_by'] ) ) {
			$h = is_scalar( $value['back_by'] ) && preg_match( '/\A(\d{1,2})(?::00)?\z/', trim( (string) $value['back_by'] ), $m ) ? (int) $m[1] : -1;
			if ( $h < 12 || $h > 23 ) {
				self::refuse( $plan, "$path.back_by", __( 'A whole hour from "12:00" to "23:00".', 'zorderz' ) );
			} else {
				ZDZ_Identity_Pack::plan_key( $plan, "$path.back_by", 'zrp_settings', 'trailer_evening', $h );
			}
		}
		if ( isset( $value['apart_m'] ) ) {
			$m = is_numeric( $value['apart_m'] ) ? (int) round( (float) $value['apart_m'] ) : 0;
			if ( $m < 200 || $m > 5000 ) {
				self::refuse( $plan, "$path.apart_m", __( 'A number of meters, from 200 to 5000.', 'zorderz' ) );
			} else {
				ZDZ_Identity_Pack::plan_key( $plan, "$path.apart_m", 'zrp_settings', 'trailer_spread_m', $m );
			}
		}
		$weight = isset( $value['weight_lb'] ) ? 'weight_lb' : ( isset( $value['weight_kg'] ) ? 'weight_kg' : '' );
		if ( '' !== $weight ) {
			$lb = is_numeric( $value[ $weight ] ) ? (int) round( (float) $value[ $weight ] / ( 'weight_kg' === $weight ? ZRP_Rules::LB_KG : 1 ) ) : 0;
			if ( $lb < 1 || $lb > 20000 ) {
				self::refuse( $plan, "$path.$weight", __( 'A weight: 1 to 20,000 pounds (weight_lb) or 1 to 9,000 kilograms (weight_kg).', 'zorderz' ) );
			} else {
				ZDZ_Identity_Pack::plan_key( $plan, "$path.$weight", 'zrp_settings', 'trailer_weight_lb', $lb );
			}
		}
		return $plan;
	}

	/** 20.0 -> 20; 18.6 stays 18.6. */
	private static function whole( $v ) { return (float) (int) $v === (float) $v ? (int) $v : (float) $v; }

	/** territories.yml canvassing.school_layer. */
	public static function plan_schools( $value ) {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'canvassing.school_layer';
		$l    = ZRP_Schools::clean_layer( $value );
		if ( '' === $l['url'] ) {
			self::refuse( $plan, "$path.url", __( 'The layer needs its query address: https, with nothing after a question mark.', 'zorderz' ) );
			return $plan;
		}
		ZDZ_Identity_Pack::refuse_extra( $plan, $path, $value, array( 'label', 'url', 'fields', 'kinds' ) );
		foreach ( array_diff( array_map( 'strval', array_keys( is_array( $value['fields'] ?? null ) ? $value['fields'] : array() ) ), ZRP_Schools::FIELDS ) as $k ) {
			self::refuse( $plan, "$path.fields.$k", __( 'Not a field this app reads: name, short_name and kind are.', 'zorderz' ) );
		}
		foreach ( is_array( $value['kinds'] ?? null ) ? $value['kinds'] : array() as $code => $kind ) {
			if ( ! isset( $l['kinds'][ mb_substr( trim( (string) $code ), 0, 80 ) ] ) ) {
				/* translators: %s: a list of words */
				self::refuse( $plan, "$path.kinds.$code", sprintf( __( 'A kind is one of: %s.', 'zorderz' ), implode( ', ', ZRP_Schools::KINDS ) ) );
			}
		}
		ZDZ_Identity_Pack::plan_option( $plan, $path, ZRP_Schools::OPTION, $l );
		return $plan;
	}

	/** territories.yml canvassing.rules_region_words: a line of words, or a list of them. */
	public static function plan_words( $value ) {
		$plan  = ZDZ_Identity_Pack::plan();
		$path  = 'canvassing.rules_region_words';
		$parts = array_filter( array_map( function ( $v ) { return is_scalar( $v ) ? trim( sanitize_text_field( (string) $v ) ) : ''; }, is_array( $value ) ? $value : array( $value ) ), 'strlen' );
		$words = implode( '; ', $parts );
		if ( '' === $words || mb_strlen( $words ) > 400 ) {
			self::refuse( $plan, $path, __( 'A few words, at most 400 characters: what the law there calls a sign on a parked trailer.', 'zorderz' ) );
		} else {
			ZDZ_Identity_Pack::plan_key( $plan, $path, 'zrp_settings', 'rules_region_words', $words );
		}
		return $plan;
	}

	/** territories.yml canvassing.rules_default_place: a place's code. */
	public static function plan_place( $value ) {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'canvassing.rules_default_place';
		$code = is_scalar( $value ) ? strtoupper( trim( (string) $value ) ) : '';
		if ( ! preg_match( '/\A[A-Z0-9_-]{1,16}\z/', $code ) ) {
			self::refuse( $plan, $path, __( 'The code of a place in canvassing.jurisdictions.', 'zorderz' ) );
			return $plan;
		}
		if ( ! isset( zrp_trailer_jurisdictions()[ $code ] ) ) {
			/* translators: %s: a place's code */
			$plan['notes'][] = sprintf( __( 'No place is named %s here yet: it holds once canvassing.jurisdictions names it.', 'zorderz' ), $code );
		}
		ZDZ_Identity_Pack::plan_key( $plan, $path, 'zrp_settings', 'rules_default_place', $code );
		return $plan;
	}
}
