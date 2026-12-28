<?php
/**
 * ZEST_Crm_Keep - one lead for each piece of work, kept as the estimate stands. Three choices of the business, all off until
 * it makes them (Zorderz -> Settings, option zest_crm_keep):
 *
 *   current      an estimate that is changed sets the total and the number on its lead, and the lead's title while that is
 *                still the one this app wrote. In the background, some seconds after the save, with what the estimate is then
 *   reuse_hours  a new estimate goes on a lead that is still open and was made for the same customer this short a time ago,
 *                in place of a lead of its own: somebody corrects what they just made. 0: every estimate gets its own
 *   photos       the photos an estimate was read from stand as links on its lead, for the people who make and install it
 *                (ZEST_Estimate_Photos). Then everybody of the team who is signed in may open them
 *
 * What was changed, line by line, is ZEST_Change_Note's to tell, with its own switch. A lead that is closed is left alone,
 * and so is one that cannot be shown to be this estimate's (ZEST_Nutshell::estimate_lead_id()).
 *
 *   mappings.yml
 *     crm:
 *       keep_lead_current: true
 *       reuse_lead_hours: 2
 *       photo_links: true
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Crm_Keep {

	const OPTION    = 'zest_crm_keep';
	const CRON      = 'zest_crm_keep';
	const HOURS_MAX = 72;
	const SOON_S    = 20;                                    // changes made one after the other are told once
	const TRIES     = array( 900, 3600, 10800, 43200 );      // seconds until each next try
	const LOOKED    = 10;                                    // how many of a customer's newest leads are looked at

	/** @var callable|null tests: ( row id, seconds, try ) in place of WordPress' own cron */
	public static $scheduler = null;

	public static function init(): void {
		add_action( self::CRON, array( __CLASS__, 'run' ), 10, 2 );
		add_action( 'zest_billing_saved', array( __CLASS__, 'on_saved' ), 20, 3 );
		add_filter( 'zdz_identity_pack_consumers', array( __CLASS__, 'pack' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'rows' ), 12 );   // under where the leads are switched on
	}

	public static function unschedule(): void {
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( self::CRON );
		}
	}

	/* ------------------------------------------------------------------ what the business says */

	/** @return array{current:int, reuse_hours:int, photos:int} */
	public static function get(): array {
		return self::clean( get_option( self::OPTION, array() ) );
	}

	public static function clean( $v ): array {
		$v = is_array( $v ) ? $v : array();
		$h = $v['reuse_hours'] ?? 0;
		return array(
			'current'     => empty( $v['current'] ) ? 0 : 1,
			'reuse_hours' => is_numeric( $h ) ? max( 0, min( self::HOURS_MAX, (int) $h ) ) : 0,
			'photos'      => empty( $v['photos'] ) ? 0 : 1,
		);
	}

	/** Do an estimate's photos stand as links on its lead? */
	public static function photos(): bool {
		return 1 === self::get()['photos'];
	}

	/** Is nothing written outside from here: a copy of the site, an account in Privacy View, no CRM? */
	private static function held(): bool {
		return ! ZEST_Crm_Lead::ready() || ( class_exists( 'ZDZ_Staging_Guard' ) && ZDZ_Staging_Guard::is_active() ) || ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::writes_nothing_outside() );
	}

	/* ------------------------------------------------------------------ after a change */

	/** zest_billing_saved: this app changed a document in the billing system. */
	public static function on_saved( $kind, $id, $saved = null ): void {
		$row = 'estimate' === $kind && 1 === self::get()['current'] ? ZEST_Billing_View::local_row( array( 'id' => (string) $id ), 'estimate' ) : null;
		if ( $row ) {
			self::queue( $row );
		}
	}

	/** An estimate was changed. Asks the CRM nothing and never throws. */
	public static function queue( array $row ): void {
		try {
			if ( 1 === self::get()['current'] && '' !== ZEST_Crm_Lead::id( $row['crm_lead_id'] ?? '' ) && ! self::held() ) {
				self::schedule( (int) $row['id'], self::SOON_S, 0 );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates (CRM lead): keeping the lead of estimate row ' . (int) ( $row['id'] ?? 0 ) . ' current stopped on ' . get_class( $e ) . '.' );
		}
	}

	private static function schedule( int $row_id, int $in, int $try ): void {
		if ( is_callable( self::$scheduler ) ) {
			call_user_func( self::$scheduler, $row_id, $in, $try );
		} elseif ( function_exists( 'wp_schedule_single_event' ) && ! wp_next_scheduled( self::CRON, array( $row_id, $try ) ) ) {
			wp_schedule_single_event( time() + $in, self::CRON, array( $row_id, $try ) );
		}
	}

	/** Cron. What came of it, for the tests: done | same | again | off | no_lead | closed | gone. */
	public static function run( $row_id, $try = 0 ): string {
		$row = 1 === self::get()['current'] && ! self::held() ? ZEST_Access::row( (int) $row_id ) : null;
		if ( ! is_array( $row ) ) {
			return 'off';
		}
		$did = self::bring( $row );
		if ( 'again' === $did && isset( self::TRIES[ (int) $try ] ) ) {
			self::schedule( (int) $row['id'], self::TRIES[ (int) $try ], (int) $try + 1 );
		}
		return $did;
	}

	private static function bring( array $row ): string {
		$number = ltrim( trim( (string) ( $row['billing_doc_num'] ?? '' ) ), '#' );
		$id     = ZEST_Nutshell::estimate_lead_id( $row );
		if ( $id <= 0 ) {
			return 0 === $id ? 'no_lead' : 'again';
		}
		$paper = ZEST_Estimate_Lead::paper( (int) $row['id'], $number );
		if ( 'ok' !== $paper['state'] ) {
			return 'down' === $paper['state'] ? 'again' : 'gone';
		}
		$lead = ZEST_Crm_Lead::read( (string) $id );
		if ( ! is_array( $lead ) ) {
			return null === $lead ? 'again' : 'no_lead';
		}
		if ( ! ZEST_Crm_Lead::is_open( $lead ) ) {
			return 'closed';
		}
		$did = ZEST_Crm_Lead::set( $lead, self::fields( $lead, $paper, $number ) );
		return array( 'ok' => 'done', 'same' => 'same' )[ $did ] ?? 'again';
	}

	/** What a lead of this estimate holds now. An amount that is not known, or in another currency than the business's, is left as it is. */
	private static function fields( array $lead, array $paper, string $number ): array {
		$out = array();
		if ( self::is_our_title( ZEST_Crm_Lead::lead_words( $lead ), $paper['customer'] ) ) {
			$out['description'] = ZEST_Crm_Lead::title( $paper['customer'], $paper['items'] );
		}
		if ( (float) $paper['value'] > 0 ) {
			$out['value'] = ZEST_Crm_Lead::amount( (float) $paper['value'] );
		}
		$field = ZEST_Crm_Lead::number_field();
		if ( '' !== $field && '' !== $number ) {
			$out['customFields'] = array( $field => $number );
		}
		return $out;
	}

	/** Is this title one this app wrote for that customer? It ends with whom it is for, and where. Words of somebody's own stay. */
	private static function is_our_title( string $title, array $customer ): bool {
		$none = ZEST_Crm_Lead::title( $customer, array() );                      // "Estimate for Alex Example in Springfield"
		$end  = substr( $none, strlen( (string) __( 'Estimate', 'zorderz' ) ) );
		return strlen( trim( $end ) ) > 3 && str_ends_with( $title, $end );
	}

	/* ------------------------------------------------------------------ a new estimate on a lead that is there */

	/**
	 * For a new estimate: the customer's newest lead that is still open and was made within the hours the business gave. It gets
	 * this estimate's title, total, number and note. As ZEST_Crm_Lead::make() answers it; null when there is no such lead, or it
	 * plainly could not be changed: then a new one is made.
	 *
	 * @param array $lead as make() takes it
	 */
	public static function take_over( array $lead ): ?array {
		$hours = self::get()['reuse_hours'];
		if ( $hours <= 0 || '' === trim( (string) ( $lead['number'] ?? '' ) ) ) {
			return null;
		}
		$all = ZEST_Crm_Lead::leads_of( (string) ( $lead['contact'] ?? '' ), self::LOOKED );
		if ( null === $all ) {
			return array( 'state' => 'none', 'lead_id' => '' );   // it could not tell: asked again later, no second lead meanwhile
		}
		foreach ( array_keys( $all ) as $id ) {
			$there = ZEST_Crm_Lead::read( (string) $id );
			if ( null === $there ) {
				return array( 'state' => 'none', 'lead_id' => '' );
			}
			$at = is_array( $there ) ? ZEST_Crm_Lead::made_at( $there ) : 0;
			if ( $at <= 0 || $at < self::now() - $hours * 3600 || ! ZEST_Crm_Lead::is_open( $there ) ) {
				continue;
			}
			$number = trim( (string) $lead['number'] );
			$did    = ZEST_Crm_Lead::set( $there, array( 'description' => ZEST_Crm_Lead::title( (array) $lead['customer'], (array) $lead['items'] ) ) + self::fields( array(), array( 'value' => $lead['value'] ?? 0, 'customer' => array() ), $number ) );
			if ( 'refused' === $did ) {
				return null;
			}
			if ( 'unclear' === $did ) {
				return array( 'state' => 'unclear', 'lead_id' => '' );   // looked for by its number before anything else is asked
			}
			$line  = '(Estimate #' . $number . ' goes on this lead in place of an earlier one: it was made for the same customer within ' . $hours . ' hours. Written by Estimates.)';
			$noted = ZEST_Crm_Lead::note( (string) $id, ZEST_Crm_Lead::note_text( array( 'line' => $line ) + $lead ) );
			error_log( 'Zorderz Estimates (CRM lead): estimate ' . substr( (string) preg_replace( '/[^A-Za-z0-9\-]/', '', $number ), 0, 40 ) . ' goes on lead ' . $id . ', which was still open' . ( $noted ? '.' : '; its note did not go.' ) );
			return array( 'state' => 'made', 'lead_id' => (string) $id, 'noted' => $noted );
		}
		return null;
	}

	/** @var int|null tests: the time */
	public static $clock = null;

	private static function now(): int {
		return self::$clock ?? time();
	}

	/* ------------------------------------------------------------------ the Identity Pack */

	const PACK = array( 'crm.keep_lead_current' => 'current', 'crm.reuse_lead_hours' => 'reuse_hours', 'crm.photo_links' => 'photos' );

	public static function pack( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['estimate-crm-keep'] = ZDZ_Identity_Pack::option_consumer( __( 'Estimates: their leads kept current', 'zorderz' ), 'mappings', array_keys( self::PACK ), array( __CLASS__, 'plan' ) );
		}
		return $consumers;
	}

	public static function plan( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		foreach ( self::PACK as $path => $key ) {
			if ( ! array_key_exists( $path, $data ) ) {
				continue;
			}
			$v  = $data[ $path ];
			$ok = 'reuse_hours' === $key ? is_int( $v ) && $v >= 0 && $v <= self::HOURS_MAX : is_bool( $v );
			if ( ! $ok ) {
				$plan['refused'][] = array( 'path' => $path, 'why' => 'reuse_hours' === $key
					/* translators: %d: a number of hours */
					? sprintf( __( 'A whole number of hours from 0 to %d.', 'zorderz' ), self::HOURS_MAX ) : __( 'true or false.', 'zorderz' ) );
				continue;
			}
			ZDZ_Identity_Pack::plan_key( $plan, $path, self::OPTION, $key, (int) $v );
		}
		return $plan;
	}

	/* ------------------------------------------------------------------ the settings screen */

	public static function register(): void {
		register_setting( 'zdz_core_settings_group', self::OPTION, array( 'type' => 'array', 'default' => array(), 'sanitize_callback' => array( __CLASS__, 'clean' ) ) );
	}

	public static function rows(): void {
		$v = self::get();
		$n = self::OPTION;
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'One lead, kept current', 'zorderz' ); ?></th>
			<td>
				<fieldset>
					<input type="hidden" name="<?php echo esc_attr( $n ); ?>[current]" value="0" />
					<label style="display:block;"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[current]" value="1" <?php checked( 1, $v['current'] ); ?> /> <?php esc_html_e( 'Set the total and the number on the lead again when its estimate is changed here', 'zorderz' ); ?></label>
					<p class="description" style="max-width:700px;"><?php esc_html_e( 'The lead\'s title follows too, unless somebody gave it words of their own in the CRM. A closed lead is left as it is.', 'zorderz' ); ?></p>
					<p><label><?php esc_html_e( 'Use a lead that is still open again for a new estimate of the same customer within', 'zorderz' ); ?> <input type="number" min="0" max="<?php echo (int) self::HOURS_MAX; ?>" step="1" class="small-text" name="<?php echo esc_attr( $n ); ?>[reuse_hours]" value="<?php echo (int) $v['reuse_hours']; ?>" /> <?php esc_html_e( 'hours', 'zorderz' ); ?></label></p>
					<p class="description" style="max-width:700px;"><?php esc_html_e( 'For the estimate that is made again a few minutes later, corrected. The lead then holds the newer estimate only. 0: every estimate gets a lead of its own.', 'zorderz' ); ?></p>
					<input type="hidden" name="<?php echo esc_attr( $n ); ?>[photos]" value="0" />
					<label style="display:block;margin-top:14px;"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[photos]" value="1" <?php checked( 1, $v['photos'] ); ?> /> <?php esc_html_e( 'Put links to the photos an estimate or its measurements were read from on the lead', 'zorderz' ); ?></label>
					<p class="description" style="max-width:700px;"><?php esc_html_e( 'For whoever cuts and installs. A link opens only for somebody who is signed in to this site, and everybody of the team may then see those photos. Without this, a photo stays with the person who took it, and with administrators.', 'zorderz' ); ?></p>
				</fieldset>
			</td>
		</tr>
		<?php
	}
}
