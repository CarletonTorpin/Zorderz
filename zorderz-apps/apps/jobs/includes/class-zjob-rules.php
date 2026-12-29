<?php
/**
 * ZJOB_Rules — how this business works its jobs, as settings: the numbers a job is held to, whether a job may be made
 * without an estimate, and the names Jobs uses in the business's CRM account.
 *
 *   option zjob_rules      close_days     days a finished job waits for its sign-off before it closes by itself
 *                          extend_days    days one extension adds, unless the person says otherwise
 *                          soon_days      days before the end at which a job says it closes soon
 *                          finish_photos  photos a finish needs (0: none, and a job finished without one says so for good)
 *                          gps_m          how exact the phone's position must be, in metres, for "on site"
 *                          board_days     sold work without a day stays on the board of work to book this many days
 *                          upcoming_days  sold work without a day is named to the shop as coming up this many days
 *                          manual_form    true: people who may hand jobs off also get the "New job" form
 *                          job_amounts    true: whoever may open a job sees what the lines of its estimate cost; else only who
 *                                         may see that Project's money
 *                          hide_tests     true: tests stay out of the Projects list and My next (ZJOB_Part_Tests)
 *   option zjob_crm_names  tag            put on a child lead when its job is done, so reports can leave it out ('' = none)
 *                          outcome        the not-won outcome it is closed with ('' = one that says internal work is done, else a cancelled one, else the first)
 *                          stages         kind of job => the pipeline stage its child lead starts in (none = not moved)
 *                          follow         true: a job says which stage its lead is in, read once an hour (ZJOB_Job_Stage)
 *                          moves          [ { stage, who, says } ]: whose move it is while the lead is in that stage (who:
 *                                         seller | worker | shop | nobody), and what the job says then. A stage that is not
 *                                         named here decides nothing
 *                          sources        where customers come from, for a business whose CRM has no such list, or that has none
 *
 * Set under Settings → Zorderz Jobs, or by an Identity Pack: rules.yml `jobs.rules`, mappings.yml `jobs.crm` (ZJOB_Pack).
 * A part nobody set has its default. The filters named in ZJOB_Jobs and ZJOB_Nutshell come after either.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Rules {

	const OPTION     = 'zjob_rules';
	const CRM_OPTION = 'zjob_crm_names';

	/** name => [ default, fewest, most ] */
	const NUMBERS = array(
		'close_days'    => array( 60, 1, 3650 ),
		'extend_days'   => array( 60, 1, 365 ),
		'soon_days'     => array( 7, 1, 60 ),
		'finish_photos' => array( 1, 0, 20 ),
		'gps_m'         => array( 100, 5, 2000 ),
		'board_days'    => array( 180, 1, 3650 ),
		'upcoming_days' => array( 60, 1, 3650 ),
	);

	const CRM_DEFAULTS = array( 'tag' => 'Internal Job', 'outcome' => '', 'stages' => array() );
	const NAME_MAX     = 100;

	/** The rules that are on or off. */
	const SWITCHES = array( 'manual_form', 'job_amounts', 'hide_tests' );

	/** Whose move it can be while the customer's lead is in a stage. */
	const MOVERS    = array( 'seller', 'worker', 'shop', 'nobody' );
	const MAX_NAMES = 60;

	/** A whole number inside its range, or null. PURE. */
	public static function number( string $name, $v ): ?int {
		$spec = self::NUMBERS[ $name ] ?? null;
		if ( null === $spec || ! is_scalar( $v ) || 1 !== preg_match( '/\A\d{1,5}\z/', trim( (string) $v ) ) ) {
			return null;
		}
		$n = (int) $v;
		return $n >= $spec[1] && $n <= $spec[2] ? $n : null;
	}

	/** The parts of $raw that can be used; $refused names the others (part => why). PURE apart from translation. */
	public static function clean( $raw, array &$refused = array() ): array {
		$refused = array();
		$out     = array();
		foreach ( is_array( $raw ) ? $raw : array() as $k => $v ) {
			if ( in_array( $k, self::SWITCHES, true ) ) {
				if ( is_bool( $v ) || in_array( $v, array( 0, 1, '0', '1' ), true ) ) {
					$out[ $k ] = (bool) $v;
				} else {
					$refused[ $k ] = __( 'true or false', 'zorderz' );
				}
				continue;
			}
			$n = self::number( (string) $k, $v );
			if ( null !== $n ) {
				$out[ $k ] = $n;
			} elseif ( isset( self::NUMBERS[ $k ] ) ) {
				/* translators: 1: the smallest number, 2: the largest */
				$refused[ $k ] = sprintf( __( 'a whole number from %1$d to %2$d', 'zorderz' ), self::NUMBERS[ $k ][1], self::NUMBERS[ $k ][2] );
			} else {
				$refused[ $k ] = __( 'not a rule Jobs knows', 'zorderz' );
			}
		}
		return $out;
	}

	private static function stored( string $option ): array {
		$v = function_exists( 'get_option' ) ? get_option( $option, array() ) : array();
		return is_array( $v ) ? $v : array();
	}

	/** One of the numbers: the business's, else the default. */
	public static function get( string $name ): int {
		$n = self::number( $name, self::stored( self::OPTION )[ $name ] ?? null );
		if ( null === $n && 'close_days' === $name && function_exists( 'get_option' ) ) {
			$n = self::number( $name, get_option( 'zjob_close_max_days', null ) ); // where a site that had 1.x or 2.x may have it
		}
		return $n ?? self::NUMBERS[ $name ][0];
	}

	/** May a job be made here without an estimate? No, unless the business says so. */
	public static function manual_form(): bool {
		return (bool) apply_filters( 'zdz_job_show_manual_form', self::manual_form_set() );
	}

	/** Does whoever may open a job see what the lines of its estimate cost? No, unless the business says so. */
	public static function job_amounts(): bool {
		return ! empty( self::stored( self::OPTION )['job_amounts'] );
	}

	/** Are tests kept out of the Projects list and My next? No, unless the business says so. */
	public static function hide_tests(): bool {
		return ! empty( self::stored( self::OPTION )['hide_tests'] );
	}

	private static function manual_form_set(): bool {
		return ! empty( self::stored( self::OPTION )['manual_form'] );
	}

	/** A name as it stands in the CRM: one line of plain text, or null. PURE. */
	private static function name( $v ): ?string {
		if ( ! is_scalar( $v ) || is_bool( $v ) ) {
			return null;
		}
		$v = trim( (string) $v );
		$n = function_exists( 'mb_strlen' ) ? mb_strlen( $v, 'UTF-8' ) : strlen( $v );
		return $n > self::NAME_MAX || preg_match( '/[<>\x00-\x1F\x7F]/', $v ) ? null : $v;
	}

	/** The names of $raw that can be used; $refused names the others (part => why). PURE apart from translation. */
	public static function clean_crm( $raw, array &$refused = array() ): array {
		$refused = array();
		$out     = array();
		/* translators: %d: a number of characters */
		$why = sprintf( __( 'one line of plain text, at most %d characters', 'zorderz' ), self::NAME_MAX );
		foreach ( is_array( $raw ) ? $raw : array() as $k => $v ) {
			if ( 'stages' === $k ) {
				foreach ( is_array( $v ) ? $v : array() as $kind => $stage ) {
					$key  = strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $kind ) );
					$name = self::name( $stage );
					if ( '' === $key || null === $name ) {
						$refused[ 'stages.' . $kind ] = $why;
					} elseif ( '' !== $name ) {
						$out['stages'][ $key ] = $name;
					}
				}
				continue;
			}
			if ( 'follow' === $k ) {
				if ( is_bool( $v ) || in_array( $v, array( 0, 1, '0', '1' ), true ) ) {
					$out[ $k ] = (bool) $v;
				} else {
					$refused[ $k ] = __( 'true or false', 'zorderz' );
				}
				continue;
			}
			if ( 'moves' === $k ) {
				$out[ $k ] = self::clean_moves( $v, $refused );
				continue;
			}
			if ( 'sources' === $k ) {
				$out[ $k ] = array();
				foreach ( is_array( $v ) ? $v : array() as $i => $one ) {
					$name = self::name( $one );
					if ( null === $name ) {
						$refused[ 'sources.' . $i ] = $why;
					} elseif ( '' !== $name && ! in_array( $name, $out[ $k ], true ) && count( $out[ $k ] ) < self::MAX_NAMES ) {
						$out[ $k ][] = $name;
					}
				}
				continue;
			}
			$name = in_array( $k, array( 'tag', 'outcome' ), true ) ? self::name( $v ) : null;
			if ( null !== $name ) {
				$out[ $k ] = $name;
			} else {
				$refused[ $k ] = in_array( $k, array( 'tag', 'outcome' ), true ) ? $why : __( 'it holds tag, outcome, stages, follow, moves and sources', 'zorderz' );
			}
		}
		return $out;
	}

	/** @return array{tag:string,outcome:string,stages:array<string,string>} the names Jobs uses in the CRM. */
	public static function crm(): array {
		return array_merge( self::CRM_DEFAULTS, self::clean_crm( self::stored( self::CRM_OPTION ) ) );
	}

	/**
	 * Whose move it is, stage by stage, as [ { stage, who, says } ]; one without a stage or with nobody it knows is
	 * refused, for a wrong name would send a job to the wrong person.
	 */
	public static function clean_moves( $raw, array &$refused = array() ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $i => $m ) {
			$stage = is_array( $m ) ? self::name( $m['stage'] ?? null ) : null;
			$who   = is_array( $m ) && is_scalar( $m['who'] ?? null ) ? strtolower( trim( (string) $m['who'] ) ) : '';
			$says  = is_array( $m ) ? self::name( $m['says'] ?? '' ) : null;
			if ( null === $stage || '' === $stage || null === $says || ! in_array( $who, self::MOVERS, true ) ) {
				/* translators: %s: a list of words */
				$refused[ 'moves.' . $i ] = sprintf( __( 'it needs the name of a stage, and who has the next move: %s', 'zorderz' ), implode( ', ', self::MOVERS ) );
				continue;
			}
			if ( count( $out ) < self::MAX_NAMES ) {
				$out[] = array( 'stage' => $stage, 'who' => $who, 'says' => $says );
			}
		}
		return $out;
	}

	/** Does a job say which stage its lead is in? Only once the business asks for it. */
	public static function follows_crm(): bool {
		return ! empty( self::crm()['follow'] );
	}

	/** Whose move it is, by the stage's name in small letters: [ 'cut' => { stage, who, says } ]. */
	public static function moves(): array {
		$out = array();
		foreach ( (array) ( self::crm()['moves'] ?? array() ) as $m ) {
			$out[ self::stage_key( $m['stage'] ) ] = $m;
		}
		return $out;
	}

	/** A stage's name as it is compared: small letters, single spaces. PURE. */
	public static function stage_key( string $stage ): string {
		$s = trim( (string) preg_replace( '/\s+/u', ' ', $stage ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/** The business's own list of where customers come from. @return string[] */
	public static function sources(): array {
		return (array) ( self::crm()['sources'] ?? array() );
	}

	/* ------------------------------------------------------------------ the settings form */

	/** "Stage = who = what the job says", one a line; and back. PURE. */
	public static function moves_from_lines( string $text ): array {
		$out = array();
		foreach ( preg_split( '/\R/', $text ) as $line ) {
			$parts = array_map( 'trim', explode( '=', $line, 3 ) );
			if ( '' !== $parts[0] ) {
				$out[] = array( 'stage' => $parts[0], 'who' => $parts[1] ?? '', 'says' => $parts[2] ?? '' );
			}
		}
		return $out;
	}

	public static function lines_of_moves( array $moves ): string {
		return implode( "\n", array_map( static function ( $m ) {
			return $m['stage'] . ' = ' . $m['who'] . ( '' !== $m['says'] ? ' = ' . $m['says'] : '' );
		}, $moves ) );
	}

	const FIELD = 'zjob_rules_form';

	/** "kind = Label" lines (or a label alone, its key made from it) as a list of kinds, and back. PURE. */
	public static function kinds_from_lines( string $text ): array {
		$out = array();
		foreach ( preg_split( '/\R/', $text ) as $line ) {
			$parts = array_map( 'trim', explode( '=', $line, 2 ) );
			$label = $parts[1] ?? $parts[0];
			$key   = strtolower( trim( (string) preg_replace( '/[^a-z0-9]+/i', '_', $parts[0] ), '_' ) );
			if ( '' !== $key && '' !== $label && count( $out ) < ZJOB_Project_Types::MAX_TYPES ) {
				$out[ $key ] = $label;
			}
		}
		return $out;
	}

	public static function lines_of( array $kinds ): string {
		$out = array();
		foreach ( $kinds as $k => $label ) {
			$out[] = $k . ' = ' . $label;
		}
		return implode( "\n", $out );
	}

	/** Save the form's part of the settings page. The caller has checked the capability and the nonce. */
	public static function save( array $in ): void {
		$rules = array( 'manual_form' => ! empty( $in['manual_form'] ) );
		foreach ( array( 'job_amounts', 'hide_tests' ) as $k ) {
			if ( ! empty( $in[ $k ] ) ) {
				$rules[ $k ] = true;
			}
		}
		foreach ( self::NUMBERS as $k => $spec ) {
			$n = self::number( $k, $in[ $k ] ?? null );
			if ( null !== $n && $n !== $spec[0] ) {
				$rules[ $k ] = $n;
			}
		}
		update_option( self::OPTION, $rules, false );
		if ( false !== get_option( 'zjob_close_max_days', false ) ) {
			delete_option( 'zjob_close_max_days' ); // what it said is in zjob_rules from here on
		}

		$crm = array( 'tag' => $in['crm_tag'] ?? self::CRM_DEFAULTS['tag'], 'outcome' => $in['crm_outcome'] ?? '', 'stages' => $in['crm_stages'] ?? array() );
		foreach ( array( 'follow' => ! empty( $in['crm_follow'] ), 'moves' => self::moves_from_lines( (string) ( $in['crm_moves'] ?? '' ) ), 'sources' => preg_split( '/\R/', trim( (string) ( $in['crm_sources'] ?? '' ) ) ) ) as $k => $v ) {
			if ( $v && array( '' ) !== $v ) { // off and empty are not stored: they are what a business starts with
				$crm[ $k ] = $v;
			}
		}
		$bad = array();
		update_option( self::CRM_OPTION, self::clean_crm( $crm, $bad ), false );
		$bad = array_filter( array_keys( $bad ), static function ( $k ) {
			return 0 === strpos( (string) $k, 'moves.' );
		} );
		if ( $bad && function_exists( 'add_settings_error' ) ) {
			$lines = array_map( static function ( $k ) use ( $crm ) {
				return (string) ( $crm['moves'][ (int) substr( $k, 6 ) ]['stage'] ?? '' );
			}, $bad );
			/* translators: 1: names of stages, 2: a list of words */
			add_settings_error( 'zjob', 'moves', sprintf( __( 'Whose move it is was not kept for: %1$s. After the sign stands one of: %2$s.', 'zorderz' ), implode( ', ', $lines ), implode( ', ', self::MOVERS ) ), 'error' );
		}

		$kinds = self::kinds_from_lines( (string) ( $in['kinds'] ?? '' ) );
		update_option( ZJOB_Project_Types::OPTION, $kinds, false );
		$repair = sanitize_key( (string) ( $in['repair_kind'] ?? '' ) );
		update_option( ZJOB_Project_Types::REPAIR_OPTION, isset( $kinds[ $repair ] ) ? $repair : '', false );
		update_option( ZJOB_Project_Types::WORDS_OPTION, ZJOB_Project_Types::clean_words( preg_split( '/[\r\n,]+/', (string) ( $in['repair_words'] ?? '' ) ) ), false );
		update_option( Zjob_Project_Resolver::COUNT_WORDS, ZJOB_Project_Types::clean_words( preg_split( '/[\r\n,]+/', (string) ( $in['count_words'] ?? '' ) ) ), false );
		ZJOB_Project_Types::flush_memo();
	}

	/** A row for each of these numbers: name => [ its words, a sentence about it ]. */
	private static function number_rows( array $words ): void {
		foreach ( $words as $k => $w ) :
			?>
		<tr>
			<th scope="row"><label for="zjob-rule-<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $w[0] ); ?></label></th>
			<td><input id="zjob-rule-<?php echo esc_attr( $k ); ?>" name="<?php echo esc_attr( self::FIELD ); ?>[<?php echo esc_attr( $k ); ?>]" type="number" class="small-text" min="<?php echo (int) self::NUMBERS[ $k ][1]; ?>" max="<?php echo (int) self::NUMBERS[ $k ][2]; ?>" value="<?php echo (int) self::get( $k ); ?>">
				<?php if ( '' !== $w[1] ) : ?><p class="description"><?php echo esc_html( $w[1] ); ?></p><?php endif; ?></td>
		</tr>
			<?php
		endforeach;
	}

	/** The form's rows (inside the settings page's own form and table). */
	public static function rows(): void {
		$n      = self::FIELD;
		$words  = array(
			'close_days'    => array( __( 'A finished job waits this many days for its sign-off', 'zorderz' ), __( 'Then it closes by itself, recorded as closed by the system.', 'zorderz' ) ),
			'extend_days'   => array( __( 'An extension adds this many days', 'zorderz' ), __( 'Unless the person extending it says another number.', 'zorderz' ) ),
			'soon_days'     => array( __( 'A job says it closes soon this many days before', 'zorderz' ), '' ),
			'finish_photos' => array( __( 'Photos a finish needs', 'zorderz' ), __( '0 lets a job be finished without one, for work where nobody may take a photo. It is then marked as finished without a photo, before and after it is signed off.', 'zorderz' ) ),
			'gps_m'         => array( __( 'How exact the phone\'s position must be (meters)', 'zorderz' ), __( 'A finish whose position is less exact is marked "location not verified". It is never refused for it.', 'zorderz' ) ),
			'board_days'    => array( __( 'Sold work without a day waits on the board this many days', 'zorderz' ), __( 'Counted from the day it was sold. Work sold in spring and done in autumn needs more.', 'zorderz' ) ),
			'upcoming_days' => array( __( 'Sold work without a day is shown to the shop this many days', 'zorderz' ), __( 'In what is coming up, for Prep.', 'zorderz' ) ),
		);
		$crm    = self::crm();
		$kinds  = ZJOB_Project_Types::types();
		$repair = ZJOB_Project_Types::repair_type();
		?>
		<?php
		self::number_rows( array_slice( $words, 0, 5 ) );
		ZJOB_Admin::heading( 'zjob-work' );
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'A job without an estimate', 'zorderz' ); ?></th>
			<td><label><input name="<?php echo esc_attr( $n ); ?>[manual_form]" type="checkbox" value="1" <?php checked( self::manual_form_set() ); ?>>
				<?php esc_html_e( 'Show the "New job" form to people who may hand jobs off', 'zorderz' ); ?></label>
				<p class="description"><?php esc_html_e( 'Off by default: jobs are made from an estimate\'s lines. Turn it on when work also starts without one.', 'zorderz' ); ?></p></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Amounts on an opened job', 'zorderz' ); ?></th>
			<td><label><input name="<?php echo esc_attr( $n ); ?>[job_amounts]" type="checkbox" value="1" <?php checked( self::job_amounts() ); ?>>
				<?php esc_html_e( 'Show what the lines of its estimate cost to everybody who may open the job', 'zorderz' ); ?></label>
				<p class="description"><?php esc_html_e( 'Off by default: then only the people who may see the money of that Project see amounts, and everybody else the lines and sizes.', 'zorderz' ); ?></p></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Test work', 'zorderz' ); ?></th>
			<td><label><input name="<?php echo esc_attr( $n ); ?>[hide_tests]" type="checkbox" value="1" <?php checked( self::hide_tests() ); ?>>
				<?php esc_html_e( 'Keep tests out of the Projects list and out of My next', 'zorderz' ); ?></label>
				<p class="description"><?php esc_html_e( 'Off by default. A test is a project whose customer or business has the word "test" in its name. Administrators find them under "Tests" at the end of the list, where they can also say that one is not a test, or that another one is.', 'zorderz' ); ?></p></td>
		</tr>
		<?php self::number_rows( array_slice( $words, 5 ) ); ?>
		<tr>
			<th scope="row"><label for="zjob-kinds"><?php esc_html_e( 'Kinds of project', 'zorderz' ); ?></label></th>
			<td><textarea id="zjob-kinds" name="<?php echo esc_attr( $n ); ?>[kinds]" rows="5" class="large-text code" style="max-width:480px"><?php echo esc_textarea( self::lines_of( $kinds ) ); ?></textarea>
				<p class="description"><?php esc_html_e( 'One per line, such as "fences = Fences". The part before the sign is the key a catalog item carries as its project_type; keep it when you only change the words. Team Roles and Territories read this list.', 'zorderz' ); ?></p>
				<p><label><?php esc_html_e( 'The kind that means service and repairs:', 'zorderz' ); ?>
					<select name="<?php echo esc_attr( $n ); ?>[repair_kind]"><option value=""><?php esc_html_e( '(none)', 'zorderz' ); ?></option>
					<?php foreach ( $kinds as $k => $label ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $repair, $k ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
					</select></label></p>
				<p><label for="zjob-repair-words"><?php esc_html_e( 'Words that make a line a repair:', 'zorderz' ); ?></label><br>
					<input id="zjob-repair-words" name="<?php echo esc_attr( $n ); ?>[repair_words]" type="text" class="large-text" style="max-width:480px" value="<?php echo esc_attr( implode( ', ', ZJOB_Project_Types::repair_words() ) ); ?>" placeholder="<?php echo esc_attr( implode( ', ', ZJOB_Project_Types::CORE_REPAIR_WORDS ) ); ?>"></p>
				<p class="description"><?php esc_html_e( 'Separated by commas. Your list replaces the one shown in grey; empty keeps it.', 'zorderz' ); ?></p></td>
		</tr>
		<tr>
			<th scope="row"><label for="zjob-count-words"><?php esc_html_e( 'What you count', 'zorderz' ); ?></label></th>
			<td><input id="zjob-count-words" name="<?php echo esc_attr( $n ); ?>[count_words]" type="text" class="large-text" style="max-width:480px" value="<?php echo esc_attr( implode( ', ', ZJOB_Project_Types::clean_words( get_option( Zjob_Project_Resolver::COUNT_WORDS, array() ) ) ) ); ?>">
				<p class="description"><?php esc_html_e( 'Separated by commas, one of each, such as: tile, pallet. People who may not see prices read an estimate\'s notes with the amounts taken out. "Total 250" is an amount there, and "Total 250 tiles" is not once "tile" is in this list. Known already: piece, unit, item, set, pair, and measures.', 'zorderz' ); ?></p></td>
		</tr>
		<?php ZJOB_Admin::heading( 'zjob-crm' ); ?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Names in your CRM', 'zorderz' ); ?></th>
			<td><p><label for="zjob-crm-tag"><?php esc_html_e( 'Tag put on the lead of a finished internal job:', 'zorderz' ); ?></label><br>
					<input id="zjob-crm-tag" name="<?php echo esc_attr( $n ); ?>[crm_tag]" type="text" class="regular-text" value="<?php echo esc_attr( $crm['tag'] ); ?>"></p>
				<p><label for="zjob-crm-outcome"><?php esc_html_e( 'The outcome it is closed with (never a won one):', 'zorderz' ); ?></label><br>
					<input id="zjob-crm-outcome" name="<?php echo esc_attr( $n ); ?>[crm_outcome]" type="text" class="regular-text" value="<?php echo esc_attr( $crm['outcome'] ); ?>" placeholder="<?php esc_attr_e( 'any cancelled outcome', 'zorderz' ); ?>"></p>
				<?php foreach ( function_exists( 'zjob_components' ) ? zjob_components() : array() as $k => $label ) : ?>
				<p><label><?php
					/* translators: %s: a kind of job */
					echo esc_html( sprintf( __( 'Stage a new "%s" job starts in:', 'zorderz' ), $label ) ); ?><br>
					<input name="<?php echo esc_attr( $n ); ?>[crm_stages][<?php echo esc_attr( $k ); ?>]" type="text" class="regular-text" value="<?php echo esc_attr( $crm['stages'][ $k ] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'not moved', 'zorderz' ); ?>"></label></p>
				<?php endforeach; ?>
				<p class="description"><?php esc_html_e( 'Written as they stand in your CRM account. They keep work handed to somebody inside the business out of your sales reports.', 'zorderz' ); ?></p></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'The stage in your CRM', 'zorderz' ); ?></th>
			<td><label><input name="<?php echo esc_attr( $n ); ?>[crm_follow]" type="checkbox" value="1" <?php checked( ! empty( $crm['follow'] ) ); ?>>
				<?php esc_html_e( 'A job says which stage its lead is in', 'zorderz' ); ?></label>
				<p class="description"><?php esc_html_e( 'Off by default. Open jobs with a lead are read once an hour, a few at a time.', 'zorderz' ); ?></p>
				<p><label for="zjob-crm-moves"><?php esc_html_e( 'Whose move it is in each stage:', 'zorderz' ); ?></label><br>
					<textarea id="zjob-crm-moves" name="<?php echo esc_attr( $n ); ?>[crm_moves]" rows="5" class="large-text code" style="max-width:480px" placeholder="<?php esc_attr_e( 'Name of the stage = shop = In the shop', 'zorderz' ); ?>"><?php echo esc_textarea( self::lines_of_moves( (array) ( $crm['moves'] ?? array() ) ) ); ?></textarea></p>
				<p class="description"><?php
					/* translators: %s: a list of words */
					echo esc_html( sprintf( __( 'One stage a line: its name in the CRM, who has the next move (%s), and, if you like, what the job says then. The job then stands in the Present of whoever has the move. A stage that is not listed changes nothing.', 'zorderz' ), implode( ', ', self::MOVERS ) ) ); ?></p></td>
		</tr>
		<tr>
			<th scope="row"><label for="zjob-crm-sources"><?php esc_html_e( 'Where customers come from', 'zorderz' ); ?></label></th>
			<td><textarea id="zjob-crm-sources" name="<?php echo esc_attr( $n ); ?>[crm_sources]" rows="4" class="large-text" style="max-width:480px"><?php echo esc_textarea( implode( "\n", (array) ( $crm['sources'] ?? array() ) ) ); ?></textarea>
				<p class="description"><?php esc_html_e( 'One per line. An opened job can say which of them brought the customer. With a CRM connected its own list is offered, and the answer is written on the customer\'s lead there; this list is for a business without one.', 'zorderz' ); ?></p></td>
		</tr>
		<?php
	}
}
