<?php
/**
 * Zorderz Surveys — the settings that say whom a batch takes, what the CRM lead looks like, when a task is made, and what
 * the link to the business's own rating page fills in.
 *
 * One list (all()) describes each of them once: its option, what kind of value it takes, its limits, its words on the
 * settings page, and the place an Identity Pack gives it (rules.yml, under `surveys`). The page draws and checks from it
 * (ZSV_Admin), and so does the pack (ZSV_Pack), so a value that one of them refuses the other refuses too. What each
 * means, and its default, is ZSV_Settings'.
 *
 * Kinds of value: lines (a list, one to a line), text (one line), number, on and off (a switch, by what it is until
 * somebody changes it), choice, map (a name and a value to a line), user (somebody with an account; never from a pack).
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_Options {

	/**
	 * @return array<string,array> option => { in: section, kind, path (in rules.yml under surveys; '' none), label, help, and
	 *   by kind: max (characters), min and most (a number), choices, keys (the only names a map takes), like (what its values look like), hint (what is used
	 *   while it is empty) }
	 */
	public static function all(): array {
		return array(
			'zsv_work_categories'       => array(
				'in'    => 'who', 'kind' => 'lines', 'path' => 'work_categories', 'max' => 400,
				'label' => __( 'Kinds of work', 'zorderz' ),
				'help'  => __( 'One per line, the most special first. A job is the first kind its invoice names; the last one is for everything else. A kind can have words of its own after a colon: "Lamp repair: lamp + repair, new cord" is known by both words together, or by the last. Empty: Repair, Installation, Service, Other.', 'zorderz' ),
			),
			'zsv_spread'                => array(
				'in'    => 'who', 'kind' => 'on', 'path' => 'choice.spread',
				'label' => __( 'Spread a batch', 'zorderz' ),
				'help'  => __( 'When there are more paid jobs than fit, take customers of different salespeople, towns, and kinds of work. Off: the newest jobs go first.', 'zorderz' ),
			),
			'zsv_large_job'             => array(
				'in'    => 'who', 'kind' => 'number', 'path' => 'choice.large_job', 'min' => 0, 'most' => 1000000,
				'label' => __( 'A larger job starts at', 'zorderz' ),
				'help'  => __( 'An invoice of at least this much goes before a smaller one that is otherwise as good. 0: the amount does not count.', 'zorderz' ),
			),
			'zsv_prefer_word'           => array(
				'in'    => 'who', 'kind' => 'text', 'path' => 'choice.first', 'max' => 100,
				'label' => __( 'Whose customers go first', 'zorderz' ),
				'help'  => __( 'A town, a kind of work, a name, or a salesperson\'s initials. It can be changed for one batch in the widget. Empty: nobody goes first.', 'zorderz' ),
			),
			'zsv_company_screen'        => array(
				'in'      => 'who', 'kind' => 'choice', 'path' => 'choice.companies',
				'choices' => array( 'off' => __( 'Survey companies like everybody', 'zorderz' ), 'rules' => __( 'Leave out a customer whose name is a company\'s', 'zorderz' ), 'ai' => __( 'The same, and ask the Ai about the ones that are not clear', 'zorderz' ) ),
				'label'   => __( 'Companies', 'zorderz' ),
				'help'    => __( 'The Ai is shown no name and no address. It is told what kind of name and email address a customer has ("a person", or a word such as "realty" in it), the town if you work there, and the work. When it cannot be asked, the customer stays in the batch and is marked "not screened".', 'zorderz' ),
			),
			'zsv_company_words'         => array(
				'in'    => 'who', 'kind' => 'lines', 'path' => 'choice.company_words',
				'label' => __( 'Words that make a name a company\'s', 'zorderz' ),
				'help'  => __( 'One per line, whole words. Your list takes the place of the one shown in grey.', 'zorderz' ),
				'hint'  => ZSV_Settings::COMPANY_WORDS,
			),
			'zsv_household_domains'     => array(
				'in'    => 'who', 'kind' => 'lines', 'path' => 'choice.household_domains',
				'label' => __( 'Mail providers private people use', 'zorderz' ),
				'help'  => __( 'One per line. A customer with an address there is taken for a person, unless the name says otherwise.', 'zorderz' ),
				'hint'  => ZSV_Settings::HOUSEHOLD_DOMAINS,
			),
			'zsv_company_about'         => array(
				'in'    => 'who', 'kind' => 'text', 'path' => 'choice.about', 'max' => 300,
				'label' => __( 'What the Ai is told of your business', 'zorderz' ),
				'help'  => __( 'A few words, for example "repairs in private homes". Empty: nothing.', 'zorderz' ),
			),
			'zsv_lead_title'            => array(
				'in'    => 'lead', 'kind' => 'text', 'path' => 'lead.title', 'max' => 150,
				'label' => __( 'Title of the lead', 'zorderz' ),
				'help'  => __( '{kind}, {customer}, {town}, and {date} are filled in. A part in [square brackets] is left out when what it names is not known.', 'zorderz' ),
				'hint'  => ZSV_Settings::default_lead_title(),
			),
			'zsv_lead_tag'              => array(
				'in'    => 'lead', 'kind' => 'text', 'path' => 'lead.tag', 'max' => 60,
				'label' => __( 'Tag on the lead', 'zorderz' ),
				'help'  => __( 'Also put on a contact that is made for it. {date} is the day. Empty: no tag.', 'zorderz' ),
			),
			'zsv_pipelines'             => array(
				'in'    => 'lead', 'kind' => 'map', 'path' => 'lead.pipelines',
				'label' => __( 'Pipelines', 'zorderz' ),
				'help'  => __( 'One per line: a kind of work, a colon, and the pipeline\'s name or number in the CRM. A line without a colon is for every other kind. Empty: the CRM\'s own default.', 'zorderz' ),
			),
			'zsv_earlier_survey_words'  => array(
				'in'    => 'lead', 'kind' => 'lines', 'path' => 'lead.earlier_survey_words',
				'label' => __( 'How older survey leads are known', 'zorderz' ),
				'help'  => __( 'Words in the title, tag, or pipeline of a survey lead that something else made. A customer who has one from the resurvey time is not asked again.', 'zorderz' ),
			),
			'zsv_exclusion_markers'     => array(
				'in'    => 'lead', 'kind' => 'lines', 'path' => 'lead.exclusion_markers',
				'label' => __( 'How older "left out" notes begin', 'zorderz' ),
				'help'  => __( 'The first words of a note on a CRM contact that says somebody was left out of surveys. This app\'s own notes are always known.', 'zorderz' ),
			),
			'zsv_sync_window_days'      => array(
				'in'    => 'calls', 'kind' => 'number', 'path' => 'sync_days', 'min' => 0, 'most' => 3650,
				'label' => __( 'Follow-ups a sync asks about (days back)', 'zorderz' ),
				'help'  => __( 'Default 60. 0: all of them.', 'zorderz' ),
			),
			'zsv_auto_tasks'            => array(
				'in'    => 'calls', 'kind' => 'on', 'path' => 'tasks.from_call_notes',
				'label' => __( 'A task when a call note tells of a problem', 'zorderz' ),
				'help'  => __( 'The salesperson of the job gets it, once, with a notice and a direct message.', 'zorderz' ),
			),
			'zsv_task_fallback_user_id' => array(
				'in'    => 'calls', 'kind' => 'user', 'path' => '',
				'label' => __( 'Who gets the task when the job names no salesperson', 'zorderz' ),
				'help'  => __( 'Nobody chosen: the first administrator.', 'zorderz' ),
			),
			'zsv_waiting_notice'        => array(
				'in'    => 'calls', 'kind' => 'on', 'path' => 'tell_waiting',
				'label' => __( 'A notice about follow-ups that wait too long', 'zorderz' ),
				'help'  => __( 'Once for each, to the survey operator. The widget lists them all the same.', 'zorderz' ),
			),
			'zsv_rating_stars'          => array(
				'in'    => 'rating', 'kind' => 'off', 'path' => 'rating_page.stars',
				'label' => __( 'Five star buttons', 'zorderz' ),
				'help'  => __( 'In place of the one button, in an email that leads to your own rating page. Each one opens the page with its number of stars.', 'zorderz' ),
			),
			'zsv_rating_fields'         => array(
				'in'    => 'rating', 'kind' => 'map', 'path' => 'rating_page.fields', 'keys' => ZSV_Settings::RATING_FIELDS, 'like' => ZSV_Settings::FIELD_NAME,
				'label' => __( 'What the link fills in on that page', 'zorderz' ),
				'help'  => __( 'One per line: stars, name, email, or kind (the kind of work), a colon, and what the page calls that field in its address. What is not named is not sent.', 'zorderz' ),
			),
			'zsv_rating_stars_as'       => array(
				'in'      => 'rating', 'kind' => 'choice', 'path' => 'rating_page.stars_as',
				'choices' => array( 'number' => __( 'A number (5)', 'zorderz' ), 'symbols' => __( 'Star signs (★★★★★)', 'zorderz' ) ),
				'label'   => __( 'How the stars are written there', 'zorderz' ),
				'help'    => '',
			),
		);
	}

	/** The sections of the settings page, in order: id => { its title, what it is about }. */
	public static function sections(): array {
		return array(
			'who'    => array( __( 'Whom a batch takes', 'zorderz' ), __( 'Every batch is shown before anything is made, with a tick for each customer.', 'zorderz' ) ),
			'lead'   => array( __( 'The lead in the CRM', 'zorderz' ), '' ),
			'calls'  => array( __( 'Call notes and tasks', 'zorderz' ), '' ),
			'rating' => array( __( 'Your own rating page', 'zorderz' ), __( 'For customers whose email leads there and not to the primary review page.', 'zorderz' ) ),
		);
	}

	/**
	 * A value for one of them, as it is stored, or null when it is not one. The page hands over what a form gives (text,
	 * a box that is ticked or not there), a pack what its file says.
	 *
	 * @param mixed $v
	 */
	public static function clean( string $option, $v ) {
		$o = self::all()[ $option ] ?? null;
		if ( ! $o ) {
			return null;
		}
		$line = static function ( $s, int $max ): ?string {
			$s = is_scalar( $s ) && ! is_bool( $s ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $s ) ) : null;
			$n = null === $s ? 0 : ( function_exists( 'mb_strlen' ) ? mb_strlen( $s, 'UTF-8' ) : strlen( $s ) );
			return null === $s || $n > $max || 1 === preg_match( '/[<>\x00-\x1F\x7F]/', $s ) ? null : $s;
		};
		switch ( $o['kind'] ) {
			case 'on':
			case 'off':
				return empty( $v ) ? '0' : '1';
			case 'choice':
				return is_string( $v ) && isset( $o['choices'][ $v ] ) ? $v : null;
			case 'user':
				return is_numeric( $v ) ? max( 0, (int) $v ) : 0;
			case 'text':
				return $line( $v, $o['max'] );
			case 'number':
				$n = is_scalar( $v ) && ! is_bool( $v ) ? trim( (string) $v ) : '';
				return is_numeric( $n ) && (float) $n >= $o['min'] && (float) $n <= $o['most'] ? ( (float) (int) $n === (float) $n ? (int) $n : (float) $n ) : null;
			case 'lines':
				$out = array();
				foreach ( is_array( $v ) ? $v : (array) preg_split( '/[\r\n]+/', is_string( $v ) ? $v : '' ) as $s ) {
					$s = $line( $s, $o['max'] ?? ZSV_Settings::LINE_CHARS );
					if ( null === $s ) {
						return null;
					}
					if ( '' !== $s ) {
						$out[ strtolower( $s ) ] = $s;
					}
				}
				return count( $out ) <= ZSV_Settings::LINES_MAX ? array_values( $out ) : null;
			case 'map':
				$out = array();
				$in  = $v;
				if ( ! is_array( $in ) ) {
					$in = array();
					foreach ( (array) preg_split( '/[\r\n]+/', is_string( $v ) ? $v : '' ) as $s ) {
						if ( '' !== trim( (string) $s ) ) {
							$at = strpos( (string) $s, ':' );
							$in[ false === $at ? '' : trim( substr( (string) $s, 0, $at ) ) ] = false === $at ? $s : substr( (string) $s, $at + 1 );
						}
					}
				}
				foreach ( $in as $k => $s ) {
					$k = $line( $k, ZSV_Settings::LINE_CHARS );
					$s = $line( $s, ZSV_Settings::LINE_CHARS );
					if ( null === $k || null === $s || ( isset( $o['keys'] ) && ! in_array( $k, $o['keys'], true ) ) || ( isset( $o['like'] ) && '' !== $s && 1 !== preg_match( $o['like'], $s ) ) ) {
						return null;
					}
					if ( '' !== $s ) {
						$out[ $k ] = $s;
					}
				}
				return count( $out ) <= ZSV_Settings::LINES_MAX ? $out : null;
		}
		return null;
	}

	/** What a value has to be, in a sentence, for somebody whose value was not taken. */
	public static function wanted( string $option ): string {
		$o = self::all()[ $option ];
		switch ( $o['kind'] ) {
			case 'on':
			case 'off':
				return __( 'true or false.', 'zorderz' );
			case 'choice':
				/* translators: %s: the words that may be used */
				return sprintf( __( 'One of: %s.', 'zorderz' ), implode( ', ', array_keys( $o['choices'] ) ) );
			case 'number':
				/* translators: 1: the least, 2: the most */
				return sprintf( __( 'A number, %1$d to %2$d.', 'zorderz' ), $o['min'], $o['most'] );
			case 'map':
				/* translators: %s: the names that may be used, or empty */
				return isset( $o['keys'] ) ? sprintf( __( 'A name and a value for each; the names are %s, the values are the page\'s own field names: letters, digits, and _ - . [ ].', 'zorderz' ), implode( ', ', $o['keys'] ) ) : __( 'A name and a value for each, plain text.', 'zorderz' );
			case 'lines':
				/* translators: 1: a number of entries, 2: a number of characters */
				return sprintf( __( 'A list of at most %1$d entries of plain text, each at most %2$d characters.', 'zorderz' ), ZSV_Settings::LINES_MAX, $o['max'] ?? ZSV_Settings::LINE_CHARS );
		}
		/* translators: %d: a number */
		return sprintf( __( 'One line of plain text, at most %d characters.', 'zorderz' ), $o['max'] ?? 100 );
	}

	/* ── the settings page ──────────────────────────────────────── */

	/** What WordPress calls before one is saved: a value that cannot be used leaves the one that is there, and the page says so. */
	public static function saver( string $option ): callable {
		return static function ( $v ) use ( $option ) {
			$kind = self::all()[ $option ]['kind'];
			if ( 'number' === $kind && is_string( $v ) && '' === trim( $v ) ) {
				return 'zsv_sync_window_days' === $option ? 60 : 0;   // an emptied box is the default
			}
			$c = self::clean( $option, $v );
			if ( null !== $c ) {
				return $c;
			}
			if ( function_exists( 'add_settings_error' ) ) {
				/* translators: 1: the setting, 2: what it has to be */
				add_settings_error( $option, $option, esc_html( sprintf( __( '%1$s was not changed. %2$s', 'zorderz' ), self::all()[ $option ]['label'], self::wanted( $option ) ) ) );
			}
			return get_option( $option, '' );
		};
	}

	/** One line of the table, by the kind of value. */
	private static function row( string $name, array $o ): void {
		$v    = get_option( $name, null );
		$text = static function ( $x ): string { return is_scalar( $x ) ? (string) $x : ''; };
		echo '<tr><th>';
		if ( in_array( $o['kind'], array( 'on', 'off' ), true ) ) {
			echo esc_html( $o['label'] );
		} else {
			echo '<label for="' . esc_attr( $name ) . '">' . esc_html( $o['label'] ) . '</label>';
		}
		echo '</th><td>';
		$hint = isset( $o['hint'] ) ? implode( "\n", (array) $o['hint'] ) : '';
		switch ( $o['kind'] ) {
			case 'on':
			case 'off':
				$on = null === $v ? 'on' === $o['kind'] : ! in_array( strtolower( $text( $v ) ), array( '', '0', 'off', 'no', 'false' ), true );
				echo '<label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $on, true, false ) . ' /> ' . esc_html( $o['help'] ) . '</label>';
				echo '</td></tr>';
				return;
			case 'choice':
				echo '<select id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '">';
				foreach ( $o['choices'] as $k => $label ) {
					echo '<option value="' . esc_attr( $k ) . '"' . selected( $text( $v ) ? $text( $v ) : array_key_first( $o['choices'] ), $k, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select>';
				break;
			case 'user':
				wp_dropdown_users( array( 'name' => $name, 'id' => $name, 'selected' => (int) $v, 'show_option_none' => __( '(none)', 'zorderz' ), 'option_none_value' => 0 ) );
				break;
			case 'number':
				$n = is_numeric( $v ) ? $v : ( 'zsv_sync_window_days' === $name ? 60 : 0 );
				echo '<input type="number" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $n ) . '" min="' . esc_attr( (string) $o['min'] ) . '" max="' . esc_attr( (string) $o['most'] ) . '" step="any" />';
				break;
			case 'text':
				echo '<input type="text" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" class="large-text" value="' . esc_attr( $text( $v ) ) . '" placeholder="' . esc_attr( $hint ) . '" maxlength="' . esc_attr( (string) $o['max'] ) . '" />';
				break;
			default:
				$lines = array();
				foreach ( is_array( $v ) ? $v : ( null === $v ? array() : array( $text( $v ) ) ) as $k => $x ) {
					$lines[] = 'map' === $o['kind'] && '' !== (string) $k ? $k . ': ' . $text( $x ) : $text( $x );
				}
				echo '<textarea id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" rows="4" class="large-text" placeholder="' . esc_attr( $hint ) . '">' . esc_textarea( implode( "\n", $lines ) ) . '</textarea>';
		}
		if ( '' !== $o['help'] ) {
			echo '<p class="description">' . esc_html( $o['help'] ) . '</p>';
		}
		echo '</td></tr>';
	}

	/** The sections, as lines of the settings table. */
	public static function render(): void {
		foreach ( self::sections() as $id => $s ) {
			echo '<tr><th colspan="2"><h2>' . esc_html( $s[0] ) . '</h2>' . ( '' !== $s[1] ? '<p class="description">' . esc_html( $s[1] ) . '</p>' : '' ) . '</th></tr>';
			foreach ( self::all() as $name => $o ) {
				if ( $o['in'] === $id ) {
					self::row( $name, $o );
				}
			}
		}
	}

	/* ── the Identity Pack ──────────────────────────────────────── */

	/** The places in rules.yml these settings are read from. */
	public static function paths(): array {
		$out = array();
		foreach ( self::all() as $o ) {
			if ( '' !== $o['path'] ) {
				$out[ 'surveys.' . explode( '.', $o['path'] )[0] ] = 1;
			}
		}
		return array_keys( $out );
	}

	/** Is this what is stored already? A database gives a number back as text. */
	private static function same( $now, $new ): bool {
		return $now === $new || ( is_scalar( $now ) && is_scalar( $new ) && (string) $now === (string) $new );
	}

	/** rules.yml → these settings, each checked as the page checks it. */
	public static function plan( array $data ): array {
		$plan  = ZDZ_Identity_Pack::plan();
		$known = array();
		foreach ( self::all() as $name => $o ) {
			$p = explode( '.', $o['path'], 2 );
			if ( '' !== $o['path'] ) {
				$known[ 'surveys.' . $p[0] ][ $p[1] ?? '' ] = $name;
			}
		}
		foreach ( $known as $path => $names ) {
			if ( ! array_key_exists( $path, $data ) ) {
				continue;
			}
			$raw = $data[ $path ];
			if ( isset( $names[''] ) ) {
				$raw = array( '' => $raw );
			} elseif ( ! is_array( $raw ) ) {
				/* translators: %s: names */
				$plan['refused'][] = array( 'path' => $path, 'why' => sprintf( __( 'A map of: %s.', 'zorderz' ), implode( ', ', array_keys( $names ) ) ) );
				continue;
			} else {
				ZDZ_Identity_Pack::refuse_extra( $plan, $path, $raw, array_keys( $names ) );
			}
			foreach ( $names as $key => $name ) {
				if ( ! array_key_exists( $key, $raw ) ) {
					continue;
				}
				$v     = $raw[ $key ];
				$kind  = self::all()[ $name ]['kind'];
				$fits  = in_array( $kind, array( 'on', 'off' ), true ) ? is_bool( $v ) : ( 'lines' === $kind ? is_array( $v ) || is_string( $v ) : ( 'map' !== $kind || is_array( $v ) ) );
				$clean = $fits ? self::clean( $name, 'lines' === $kind ? ZDZ_Identity_Pack::as_list( $v ) : $v ) : null;
				$at    = '' === $key ? $path : "$path.$key";
				if ( null === $clean ) {
					$plan['refused'][] = array( 'path' => $at, 'why' => self::wanted( $name ) );
				} elseif ( ! self::same( get_option( $name, null ), $clean ) ) {
					ZDZ_Identity_Pack::plan_option( $plan, $at, $name, $clean );
				}
			}
		}
		return $plan;
	}
}
