<?php
/**
 * ZRP_Sign_Find_Admin -- Zorderz -> Route Planner: placing yard signs, what each place's rules say of one, and the zones.
 *
 *   Placing yard signs   how far apart the signs of a search stand; whether the Ai may read places' sign rules, and whether it
 *                        reads every place ahead of time.
 *   Sign rules           one row per place on the list: what its rules were read to say of a small yard sign, at a public corner
 *                        and at a home with its owner's OK; what that rests on (section, link, a short quote); who said so and
 *                        when. Read again; Confirm (the reading as it stands); Correct (a person's word, which stands until a
 *                        later reading disagrees).
 *   Zones                every area circled on the map, the team's and each person's own, with Remove and, for fifteen minutes,
 *                        Undo.
 *
 * From an Identity Pack: rules.yml marketing.yard_signs { apart_m: 300 }. A pack never lets the Ai read: that costs money, so an
 * administrator turns it on here.
 *
 * It stands on the settings page's own hooks. Distances and areas are typed in the units the Business Profile uses, the form says
 * which it was drawn in, and a page drawn before a part was there leaves that part as it was. Everything here needs
 * manage_options and a nonce; a place's rules and the zones also ask for the admin tier.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Sign_Find_Admin {

	const FT    = 0.3048;       // a foot, in metres
	const SQ_FT = 0.09290304;   // a square foot, in square metres

	public static function boot() {
		add_filter( 'zrp_admin_posted', array( __CLASS__, 'posted' ) );
		add_action( 'zrp_admin_post', array( __CLASS__, 'press' ), 10, 0 );
		add_action( 'zrp_admin_form', array( __CLASS__, 'form' ), 30 );
		add_action( 'zrp_admin_after', array( __CLASS__, 'rules' ), 30, 0 );
		add_action( 'zrp_admin_after', array( __CLASS__, 'zones' ), 40, 0 );
		add_filter( 'zrp_pack_entries', array( __CLASS__, 'pack_entries' ) );
	}

	/** The finder and the sign rules are on this site: they need Park the trailer's search beside them. */
	private static function there() { return ZRP_Sign_Find::ready(); }

	/* ------------------------------------------------------------------ units */

	/** Metres as the form shows them: metres, or whole feet. Pure. */
	public static function shown_far( $m, $metric ) { return (int) round( $metric ? (float) $m : (float) $m / self::FT ); }

	/** A distance typed, as metres; one left as it was shown stays exactly what was stored, and so does no number. Pure. */
	public static function typed_far( $typed, $stored, $metric ) {
		if ( ! is_numeric( $typed ) || (float) $typed === (float) self::shown_far( $stored, $metric ) ) {
			return $stored;
		}
		return (int) round( (float) $typed * ( $metric ? 1 : self::FT ) );
	}

	/** Square feet as the form shows them: square feet, or square metres. Pure. */
	public static function shown_area( $sq_ft, $metric ) { return $metric ? round( (float) $sq_ft * self::SQ_FT, 2 ) + 0 : round( (float) $sq_ft, 1 ) + 0; }

	/** An area typed, as the square feet it is kept in: never a bigger limit than was typed. Left as shown: what was stored. Pure. */
	public static function typed_area( $typed, $stored, $metric ) {
		if ( ! is_numeric( $typed ) || abs( (float) $typed - self::shown_area( $stored, $metric ) ) < 1e-6 ) {
			return $stored;
		}
		return floor( (float) $typed / ( $metric ? self::SQ_FT : 1 ) * 10 + 1e-6 ) / 10;
	}

	/** One number field with its unit after it. Escaped. */
	private static function number( $name, $value, array $more, $unit ) {
		$h = '<input type="number" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"';
		foreach ( $more + array( 'style' => 'width:5em' ) as $k => $v ) {
			$h .= ' ' . $k . '="' . esc_attr( (string) $v ) . '"';
		}
		return $h . '> ' . esc_html( $unit );
	}

	private static function notice( $kind, $words ) { echo '<div class="notice notice-' . esc_attr( $kind ) . '"><p>' . esc_html( $words ) . '</p></div>'; }

	/** The answer of a press: its words, or why not. */
	private static function answered( $r, $words ) {
		if ( is_wp_error( $r ) ) {
			self::notice( 'error', $r->get_error_message() );
		} else {
			self::notice( 'success', $words );
		}
	}

	/* ------------------------------------------------------------------ Save, and the presses */

	/** The settings as posted, with this part's in them. */
	public static function posted( $s ) {
		$s = is_array( $s ) ? $s : array();
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'zrp_save' ) || ! isset( $_POST['zrp_sign_units'] ) || ! self::there() ) {
			return $s;
		}
		$metric             = 'metric' === sanitize_key( wp_unslash( $_POST['zrp_sign_units'] ) );   // the units the page was drawn in
		$typed              = isset( $_POST['sign_spread'] ) && is_scalar( $_POST['sign_spread'] ) ? sanitize_text_field( wp_unslash( $_POST['sign_spread'] ) ) : '';
		$s['sign_spread_m'] = self::typed_far( $typed, (int) ( $s['sign_spread_m'] ?? ZRP_Sign_Find::SPREAD_M ), $metric );
		foreach ( array( ZRP_Sign_Rules::READ_SETTING, ZRP_Sign_Rules::AHEAD_SETTING ) as $k ) {
			$s[ $k ] = empty( $_POST[ $k ] ) ? 0 : 1;
		}
		return $s;
	}

	/** Read again, Confirm or a correction under Sign rules; Remove and Undo under Zones. */
	public static function press() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$get = function ( $k ) { return isset( $_POST[ $k ] ) && is_scalar( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; }; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- each press checks its own nonce below before anything is done
		$uid = get_current_user_id();
		if ( isset( $_POST['zrp_sign_rules'] ) && check_admin_referer( 'zrp_sign_rules' ) && self::there() ) {
			$jur = strtoupper( $get( 'jur' ) );
			switch ( sanitize_key( $get( 'zrp_sign_rules' ) ) ) {
				case 'read':
					$r = ZRP_Sign_Rules::read_again( $jur, $uid );
					break;
				case 'confirm':
					$r = ZRP_Sign_Rules::set_person( $jur, $uid, null );
					break;
				case 'correct':
					$r = ZRP_Sign_Rules::set_person( $jur, $uid, self::correction( $get, ZRP_Sign_Rules::effective( $jur ) ) );
					break;
				default:
					return;
			}
			/* translators: %s: a place */
			self::answered( $r, sprintf( __( '%s, sign rules: done.', 'zorderz' ), ZRP_Sign_Rules::name_of( $jur ) ) );
		}
		if ( isset( $_POST['zrp_zone_remove'] ) && check_admin_referer( 'zrp_zone_remove' ) ) {
			$z = ZRP_Zones::remove( (int) $get( 'zrp_zone_remove' ), $uid );
			if ( is_wp_error( $z ) ) {
				self::notice( 'error', $z->get_error_message() );
			} else {
				self::removed( $z );
			}
		}
		if ( isset( $_POST['zrp_zone_undo'] ) && check_admin_referer( 'zrp_zone_undo' ) ) {
			$z = ZRP_Zones::undo( (int) $get( 'zrp_zone_undo' ), $uid );
			if ( is_wp_error( $z ) && 'back' === $z->get_error_code() ) {
				self::notice( 'info', $z->get_error_message() );
			} else {
				/* translators: %s: a zone's name */
				self::answered( $z, is_wp_error( $z ) ? '' : sprintf( __( 'Back: %s.', 'zorderz' ), $z['name'] ) );
			}
		}
	}

	/** A zone removed, with its Undo beside it. */
	private static function removed( array $z ) {
		?>
		<div class="notice notice-success"><form method="post" style="margin:.5em 0"><?php wp_nonce_field( 'zrp_zone_undo' ); ?>
			<?php
			/* translators: %s: a zone's name */
			echo esc_html( sprintf( __( 'Removed: %s.', 'zorderz' ), $z['name'] ) );
			?>
			<button class="button button-small" name="zrp_zone_undo" value="<?php echo (int) $z['id']; ?>"><?php esc_html_e( 'Undo', 'zorderz' ); ?></button>
			<small><?php
				/* translators: %d: how many minutes */
				echo esc_html( sprintf( __( '(for %d minutes)', 'zorderz' ), intdiv( ZRP_Zones::UNDO_S, 60 ) ) );
			?></small></form></div>
		<?php
	}

	/** A correction as typed, its areas in the square feet they are kept in. */
	public static function correction( callable $get, array $e ) {
		$use    = $e['person'] ?: ( $e['ai'] ?: array() );
		$metric = 'm2' === $get( 'area_unit' );
		$area   = function ( $k ) use ( $get, $use, $metric ) { return self::typed_area( $get( $k . '_area' ), (float) ( $use[ $k ]['sq_ft'] ?? 0 ), $metric ); };
		return array(
			'corner'       => sanitize_key( $get( 'corner' ) ),
			'permit'       => '' === $get( 'permit' ) ? 0 : 1,
			'corner_days'  => $get( 'corner_days' ),
			'corner_sq_ft' => $area( 'corner' ),
			'home'         => sanitize_key( $get( 'home' ) ),
			'home_days'    => $get( 'home_days' ),
			'home_sq_ft'   => $area( 'home' ),
			'section'      => $get( 'section' ),
			'url'          => esc_url_raw( $get( 'url' ) ),
			'note'         => $get( 'note' ),
		);
	}

	/* ------------------------------------------------------------------ the form */

	public static function form( $s ) {
		if ( ! self::there() ) {
			return;
		}
		$s      = ZRP_Sign_Rules::clean_settings( ZRP_Sign_Find::clean_settings( (array) $s ) );
		$metric = ZRP_Signs::metric();
		$read   = ! empty( $s[ ZRP_Sign_Rules::READ_SETTING ] );
		$why    = $read ? ZRP_Sign_Rules::why_not() : '';
		$n      = count( ZRP_Sign_Rules::jurisdictions() );
		$cap    = (float) ( $s['trailer_rules_cap_usd'] ?? 1 );
		$most   = array( self::shown_far( 100, $metric ), self::shown_far( 2000, $metric ) );
		?>
		<h2 id="place-yard-signs"><?php esc_html_e( 'Placing yard signs', 'zorderz' ); ?></h2>
		<input type="hidden" name="zrp_sign_units" value="<?php echo $metric ? 'metric' : 'us'; ?>">
		<p><?php esc_html_e( 'Place yard signs finds corners where a neighborhood street meets a busier road, by how many homes pass and what each place\'s rules let, and books a drop of signs to place pin to pin. It is there once a yard sign is on the list above.', 'zorderz' ); ?></p>
		<p><label><?php esc_html_e( 'The signs of one search stand at least this far apart, and from every sign of ours:', 'zorderz' ); ?> <?php echo self::number( 'sign_spread', self::shown_far( $s['sign_spread_m'], $metric ), array( 'min' => $most[0], 'max' => $most[1], 'step' => 1, 'style' => 'width:6em' ), $metric ? 'm' : 'ft' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in number() ?></label></p>
		<p><label><input type="checkbox" name="<?php echo esc_attr( ZRP_Sign_Rules::READ_SETTING ); ?>" value="1" <?php checked( $read ); ?>> <?php esc_html_e( 'The Ai may read places\' rules on yard signs (off until you turn it on: each reading costs money, inside your monthly Ai budget and the most for one reading above). Off, a person writes them in below.', 'zorderz' ); ?></label>
		<?php if ( '' !== $why ) : ?><br><strong><?php echo esc_html( $why ); ?></strong><?php endif; ?></p>
		<p><label><input type="checkbox" name="<?php echo esc_attr( ZRP_Sign_Rules::AHEAD_SETTING ); ?>" value="1" <?php checked( ! empty( $s[ ZRP_Sign_Rules::AHEAD_SETTING ] ) ); ?>> <?php
			/* translators: 1: how many readings, 2: an amount of money */
			echo esc_html( sprintf( _n( 'Read every place ahead of time, one at a time, so a search never waits: at most %1$d reading for signs in any 30 days (US$%2$s at the most above), beside the trailer\'s.', 'Read every place ahead of time, one at a time, so a search never waits: at most %1$d readings for signs in any 30 days (US$%2$s at the most above), beside the trailer\'s.', $n, 'zorderz' ), $n, number_format( $n * $cap, 2 ) ) );
		?></label></p>
		<?php
	}

	/* ------------------------------------------------------------------ Sign rules */

	private static function words() {
		return array( 'allowed' => __( 'Allowed', 'zorderz' ), 'not_allowed' => __( 'Not allowed', 'zorderz' ), 'no_ban_found' => __( 'No rule found', 'zorderz' ), 'unclear' => __( 'Not clear', 'zorderz' ), 'not_read' => __( 'Not read yet', 'zorderz' ) );
	}

	/** "28 days, 4 sq ft": an answer's limits as they are applied. */
	private static function limits( array $e, $k ) {
		$d = (int) $e[ $k . '_days' ];
		/* translators: %d: how many days */
		return sprintf( _n( '%d day', '%d days', $d, 'zorderz' ), $d ) . ( $e[ $k . '_sq_ft' ] > 0 ? ', ' . ZRP_Sign_Rules::area_words( $e[ $k . '_sq_ft' ] ) : '' );
	}

	public static function rules() {
		if ( ! self::there() ) {
			return;
		}
		$places = ZRP_Sign_Rules::jurisdictions();
		$ready  = ZRP_Sign_Rules::may_read();
		$here   = ZRP_Mkt::sign_days( false );
		$home   = ZRP_Mkt::sign_days( true );
		?>
		<h2 id="sign-rules"><?php esc_html_e( 'Sign rules', 'zorderz' ); ?></h2>
		<p><?php esc_html_e( 'What each place\'s own rules were read to say about a small yard sign for a business: on a public corner, and on private ground with the owner\'s OK. Every answer that lets one stand names its section and the official page it is on; one with no such source is Not clear, never Allowed. This is not legal advice: the section is there so anyone can check it, and rules change.', 'zorderz' ); ?>
		<?php
			/* translators: 1: how many days at a corner, 2: how many days at a home */
			echo esc_html( sprintf( __( 'A sign stays as long as you set above (%1$d days, %2$d at a home), or as the place allows when that is less.', 'zorderz' ), $here, $home ) );
		?></p>
		<?php if ( ! $places ) : ?>
			<p><em><?php esc_html_e( 'No place is named yet. Fill in Names of places above, and each one gets a row here.', 'zorderz' ); ?></em></p>
			<?php
			return;
		endif;
		?>
		<table class="widefat striped" style="max-width:1200px"><thead><tr><th><?php esc_html_e( 'Place', 'zorderz' ); ?></th><th><?php esc_html_e( 'At a corner', 'zorderz' ); ?></th><th><?php esc_html_e( 'At a home', 'zorderz' ); ?></th><th><?php esc_html_e( 'What it rests on', 'zorderz' ); ?></th><th><?php esc_html_e( 'Said by', 'zorderz' ); ?></th><th></th></tr></thead><tbody>
		<?php foreach ( $places as $jur => $j ) : $e = ZRP_Sign_Rules::effective( (string) $jur ); ?>
			<tr>
				<td><strong><?php echo esc_html( $j['name'] ); ?></strong><br><code><?php echo esc_html( $jur ); ?></code></td>
				<td><?php echo esc_html( self::words()[ $e['corner'] ] ?? $e['corner'] ); ?><?php echo $e['permit'] ? '<br>' . esc_html__( 'needs a permit', 'zorderz' ) : ''; ?><br><small><?php echo esc_html( self::limits( $e, 'corner' ) ); ?></small><?php echo $e['conflict'] ? '<br><strong>' . esc_html__( 'A person and a later reading disagree.', 'zorderz' ) . '</strong>' : ''; ?><?php echo $e['wait'] ? '<br><em>' . esc_html__( 'Being read…', 'zorderz' ) . '</em>' : ''; ?></td>
				<td><?php echo esc_html( self::words()[ $e['home'] ] ?? $e['home'] ); ?><br><small><?php echo esc_html( self::limits( $e, 'home' ) ); ?></small></td>
				<td style="max-width:420px"><?php self::rests_on( $e ); ?></td>
				<td><?php echo esc_html( implode( ', ', array_filter( array( $e['by'], $e['on'] ), 'strlen' ) ) ); ?></td>
				<td><?php self::presses( (string) $jur, $e, $ready ); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody></table>
		<?php
	}

	/** What a place's answers rest on: the section as a link, a short quote, why one is not clear, and where was looked. */
	private static function rests_on( array $e ) {
		$use = $e['person'] ?: $e['ai'];
		if ( ! $use ) {
			echo esc_html( $e['error'] );
			return;
		}
		foreach ( array( 'corner' => __( 'Corner', 'zorderz' ), 'home' => __( 'Home', 'zorderz' ) ) as $k => $t ) {
			$x   = is_array( $use[ $k ] ?? null ) ? $use[ $k ] : array();
			$sec = (string) ( $x['section'] ?? '' );
			if ( '' === $sec && empty( $x['why'] ) ) {
				continue;
			}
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
		if ( ! empty( $use['corner']['says'] ) ) {
			echo '<div><small>' . esc_html( $use['corner']['says'] ) . '</small></div>';
		}
		if ( ! empty( $use['searched'] ) ) {
			/* translators: %s: chapters of a place's rules */
			echo '<div><small>' . esc_html( sprintf( __( 'Looked in: %s', 'zorderz' ), implode( '; ', array_map( 'strval', (array) $use['searched'] ) ) ) ) . '</small></div>';
		}
		if ( $e['conflict'] && $e['ai'] && $e['person'] ) {
			$say = function ( $x, $k ) { return self::words()[ $x[ $k ]['verdict'] ?? '' ] ?? ''; };
			/* translators: 1: a person's answer for a corner, 2: for a home, 3: a later reading's answer for a corner, 4: for a home */
			echo '<div><small>' . esc_html( sprintf( __( 'The person: %1$s at a corner, %2$s at a home. The later reading: %3$s, %4$s.', 'zorderz' ), $say( $e['person'], 'corner' ), $say( $e['person'], 'home' ), $say( $e['ai'], 'corner' ), $say( $e['ai'], 'home' ) ) ) . '</small></div>';
		}
	}

	/** One choice list of the correction: not clear unless an answer is stored. Escaped. */
	private static function pick( $name, $now ) {
		$h = '<select name="' . esc_attr( $name ) . '">';
		foreach ( array( 'unclear', 'allowed', 'not_allowed', 'no_ban_found' ) as $v ) {
			$h .= '<option value="' . esc_attr( $v ) . '"' . ( $now === $v ? ' selected' : '' ) . '>' . esc_html( self::words()[ $v ] ) . '</option>';
		}
		return $h . '</select>';
	}

	/** Read again, Confirm and Correct for one place. */
	private static function presses( $jur, array $e, $ready ) {
		$use    = $e['person'] ?: ( $e['ai'] ?: array() );
		$metric = ZRP_Signs::metric();
		$unit   = $metric ? 'm²' : 'sq ft';
		$fields = function ( $k ) use ( $use, $metric, $unit ) {
			return self::number( $k . '_days', (int) ( $use[ $k ]['days'] ?? 0 ), array( 'min' => 0, 'max' => ZRP_Sign_Rules::MAX_DAYS ), __( 'days', 'zorderz' ) ) . ' '
				. self::number( $k . '_area', self::shown_area( (float) ( $use[ $k ]['sq_ft'] ?? 0 ), $metric ), array( 'min' => 0, 'max' => $metric ? 18 : ZRP_Sign_Rules::MAX_SQ_FT, 'step' => 'any' ), $unit );
		};
		?>
		<form method="post" action="#sign-rules" style="display:inline"><?php wp_nonce_field( 'zrp_sign_rules' ); ?><input type="hidden" name="jur" value="<?php echo esc_attr( $jur ); ?>"><button class="button" name="zrp_sign_rules" value="read"<?php echo ! $ready || $e['wait'] ? ' disabled' : ''; ?>><?php echo $e['ai'] ? esc_html__( 'Read again', 'zorderz' ) : esc_html__( 'Read', 'zorderz' ); ?></button>
		<?php if ( $e['ai'] ) : ?><button class="button" name="zrp_sign_rules" value="confirm"><?php esc_html_e( 'Confirm', 'zorderz' ); ?></button><?php endif; ?></form>
		<details><summary><?php $use ? esc_html_e( 'Correct', 'zorderz' ) : esc_html_e( 'Write them in', 'zorderz' ); ?></summary><form method="post" action="#sign-rules"><?php wp_nonce_field( 'zrp_sign_rules' ); ?><input type="hidden" name="jur" value="<?php echo esc_attr( $jur ); ?>"><input type="hidden" name="area_unit" value="<?php echo $metric ? 'm2' : 'sqft'; ?>">
			<p><label><?php esc_html_e( 'At a corner', 'zorderz' ); ?> <?php echo self::pick( 'corner', $e['corner'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in pick() ?></label> <label><input type="checkbox" name="permit" value="1" <?php checked( ! empty( $use['corner']['permit'] ) ); ?>> <?php esc_html_e( 'needs a permit', 'zorderz' ); ?></label><br><?php esc_html_e( 'up to', 'zorderz' ); ?> <?php echo $fields( 'corner' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in number() ?></p>
			<p><label><?php esc_html_e( 'At a home', 'zorderz' ); ?> <?php echo self::pick( 'home', $e['home'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in pick() ?></label><br><?php esc_html_e( 'up to', 'zorderz' ); ?> <?php echo $fields( 'home' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in number() ?> <small><?php esc_html_e( '0: none stated', 'zorderz' ); ?></small></p>
			<p><label><?php esc_html_e( 'Section', 'zorderz' ); ?> <input type="text" name="section" maxlength="40" value=""></label> <label><?php esc_html_e( 'Link', 'zorderz' ); ?> <input type="url" name="url" value="" placeholder="https://"></label><br><small><?php esc_html_e( 'for the answers you change; the others keep their own', 'zorderz' ); ?></small></p>
			<p><label><?php esc_html_e( 'Note', 'zorderz' ); ?> <input type="text" name="note" maxlength="300" style="width:24em"></label></p>
			<p><button class="button" name="zrp_sign_rules" value="correct"><?php esc_html_e( 'Save the correction', 'zorderz' ); ?></button></p>
		</form></details>
		<?php
	}

	/* ------------------------------------------------------------------ Zones */

	public static function zones() {
		?>
		<h2 id="zones"><?php esc_html_e( 'Zones', 'zorderz' ); ?></h2>
		<p><?php esc_html_e( 'Areas people circled on the Route Planner\'s map. Focus here: searches look inside first, a spot inside ranks above the rest and says so, and a sign goal shows on My next while fewer signs stand there. Keep out: no spot inside is ever offered; a log inside says so on its card and is never refused. The team\'s zones, drawn by owners and administrators, are used in everyone\'s searches; a person\'s own only in theirs. They are drawn and changed on the map; anyone\'s can be removed here.', 'zorderz' ); ?></p>
		<?php
		$zs = ZRP_Zones::all();
		if ( ! ZRP_Zones::ready() || ! $zs ) {
			echo '<p><em>' . esc_html( ZRP_Zones::ready() ? __( 'No zones yet.', 'zorderz' ) : __( 'The zones\' table is made the next time the app is opened.', 'zorderz' ) ) . '</em></p>';
			return;
		}
		?>
		<table class="widefat striped" style="max-width:1100px"><thead><tr><th><?php esc_html_e( 'Zone', 'zorderz' ); ?></th><th><?php esc_html_e( 'Says', 'zorderz' ); ?></th><th><?php esc_html_e( 'Whose', 'zorderz' ); ?></th><th><?php esc_html_e( 'Promotes', 'zorderz' ); ?></th><th><?php esc_html_e( 'Sign goal', 'zorderz' ); ?></th><th><?php esc_html_e( 'Size', 'zorderz' ); ?></th><th><?php esc_html_e( 'Changed', 'zorderz' ); ?></th><th></th></tr></thead><tbody>
		<?php foreach ( $zs as $z ) : ?>
			<tr>
				<td><strong><?php echo esc_html( $z['name'] ); ?></strong><?php echo '' !== $z['city'] ? '<br><small>' . esc_html( $z['city'] ) . '</small>' : ''; ?></td>
				<td><?php echo esc_html( ZRP_Zones::kind_words( $z['kind'] ) ); ?><?php echo '' !== $z['note'] ? '<br><small>' . esc_html( $z['note'] ) . '</small>' : ''; ?></td>
				<td><?php
					/* translators: %s: a person's initials */
					echo esc_html( $z['team'] ? __( 'The team', 'zorderz' ) : sprintf( __( '%s, own', 'zorderz' ), ZRP_Mkt::initials( $z['user_id'] ) ) );
				?></td>
				<td><?php echo esc_html( $z['promote'] ); ?><?php echo 'focus' === $z['kind'] && '' !== $z['promote'] && '' === ZRP_Zones::promotes( $z ) ? ' <small>' . esc_html__( '(no longer on the list)', 'zorderz' ) . '</small>' : ''; ?></td>
				<td><?php
					/* translators: 1: signs standing now, 2: the zone's sign goal */
					echo $z['goal'] > 0 ? esc_html( sprintf( __( '%1$d of %2$d out', 'zorderz' ), ZRP_Zones::signs_out( $z ), $z['goal'] ) ) : '';
				?></td>
				<td><?php echo esc_html( ZRP_Zones::size_words( $z['area_m2'] ) ); ?></td>
				<td><?php echo esc_html( ZRP_Mkt::day_words( ZRP_Mkt::ts( $z['updated_at'] ) ) ); ?></td>
				<td><form method="post" action="#zones"><?php wp_nonce_field( 'zrp_zone_remove' ); ?><button class="button" name="zrp_zone_remove" value="<?php echo (int) $z['id']; ?>"><?php esc_html_e( 'Remove', 'zorderz' ); ?></button></form></td>
			</tr>
		<?php endforeach; ?>
		</tbody></table>
		<?php
	}

	/* ------------------------------------------------------------------ the spacing from an Identity Pack */

	public static function pack_entries( $rows ) {
		$rows   = is_array( $rows ) ? $rows : array();
		$rows[] = array( 'file' => 'rules', 'path' => 'marketing.yard_signs', 'label' => __( 'Placing yard signs', 'zorderz' ), 'plan' => array( __CLASS__, 'plan_yard_signs' ) );
		return $rows;
	}

	/** rules.yml marketing.yard_signs: { apart_m: 300 }. */
	public static function plan_yard_signs( $value ) {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'marketing.yard_signs';
		if ( ! is_array( $value ) ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => __( 'Write apart_m under it: how many meters apart yard signs stand.', 'zorderz' ) );
			return $plan;
		}
		ZDZ_Identity_Pack::refuse_extra( $plan, $path, $value, array( 'apart_m' ) );
		if ( array_key_exists( 'apart_m', $value ) ) {
			$m = is_numeric( $value['apart_m'] ) ? (int) round( (float) $value['apart_m'] ) : 0;
			if ( $m < 100 || $m > 2000 ) {
				$plan['refused'][] = array( 'path' => "$path.apart_m", 'why' => __( 'A number of meters, from 100 to 2000.', 'zorderz' ) );
			} else {
				ZDZ_Identity_Pack::plan_key( $plan, "$path.apart_m", 'zrp_settings', 'sign_spread_m', $m );
			}
		}
		return $plan;
	}
}
