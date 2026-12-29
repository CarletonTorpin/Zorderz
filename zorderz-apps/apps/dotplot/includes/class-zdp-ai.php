<?php
/**
 * ZDP_Ai: a sentence in, a proposed plot out.
 *
 * The site's Ai does one thing: it fills in the form. It counts nothing and draws nothing, and what it answers is not
 * trusted: ZDP_Spec holds every field against what is registered here, and what does not fit is a sentence, not a guess.
 * What it is told of is read from the register each time, and only what THIS person may put on a plot: a mark they may not
 * see is never named to it.
 *
 * It asks on the platform's one road for an app's question (ZDZ_LLM_Road): the site's Ai router once it is set up, else the
 * model gateway with the model of its own slot. A customer named in the words is coded on both, and the call counts in the
 * budget. The keys are the platform's.
 *
 * WHEN IT FAILS. Three failures in a row pause it for a quarter of an hour (Zdz_Service_Breaker), so nobody waits for the
 * same trouble a fourth time; an administrator can try again before that. A pause is not the same as "not set up", and the
 * screen says which it is. What only an administrator can put right (a key, the budget) never pauses it. One person asks
 * at most HOURLY times an hour. The form needs no Ai and works all the while.
 *
 * @package Zorderz\DotPlot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ZDP_Ai' ) ) {

	class ZDP_Ai {

		/** The gateway's model slot; falls back to the platform's base model. */
		const SLOT    = 'report';
		const SERVICE = 'dotplot_ai';
		const HOURLY  = 20;
		const LONGEST = 600;

		/** The kinds of failure that are about the Ai itself, not about how this site is set up. */
		const SICK = array( 'slow', 'net', 'busy', 'http', 'other' );

		/** What the road is told about who asks. */
		private static function context( int $viewer ): array {
			return array(
				'caller'  => 'dotplot',
				'user_id' => $viewer,
				'model'   => class_exists( 'ZDZ_Model_Registry' ) ? (string) ZDZ_Model_Registry::model_for( self::SLOT ) : '',
				'seconds' => 45,
			);
		}

		/** Can a plot be asked for in words now? { state: ready | paused | off, why, minutes } */
		public static function availability( int $viewer ): array {
			if ( ! class_exists( 'ZDZ_LLM_Road' ) || ! ZDZ_LLM_Road::ready( 'extract', self::context( 0 ) ) ) {
				$why = class_exists( 'ZDZ_LLM_Road' ) && ZDP_Access::is_admin( $viewer ) ? __( 'To say in words what you want to see, set up the site\'s Ai first (Zorderz → Ai usage). The form works without it.', 'zorderz' ) : __( 'The Ai is not set up on this site, so use the form.', 'zorderz' );
				return array( 'state' => 'off', 'why' => $why, 'minutes' => 0 );
			}
			if ( class_exists( 'Zdz_Service_Breaker' ) && Zdz_Service_Breaker::is_open( self::SERVICE ) ) {
				return array( 'state' => 'paused', 'why' => __( 'The Ai did not answer three times in a row, so it is left alone for a while. The form works.', 'zorderz' ), 'minutes' => max( 1, (int) ceil( Zdz_Service_Breaker::retry_after( self::SERVICE ) / 60 ) ) );
			}
			return array( 'state' => 'ready', 'why' => '', 'minutes' => 0 );
		}

		/** Try again before the pause is over (an administrator). */
		public static function retry(): void {
			if ( class_exists( 'Zdz_Service_Breaker' ) ) {
				Zdz_Service_Breaker::record_success( self::SERVICE );
			}
		}

		/**
		 * The plot a sentence asks for, or why there is none.
		 *
		 * @return array|WP_Error a checked spec
		 */
		public static function plan( string $said, int $viewer ) {
			$said = trim( $said );
			if ( '' === $said ) {
				return new WP_Error( 'zdp_say', __( 'Say what you want to see.', 'zorderz' ) );
			}
			if ( mb_strlen( $said ) > self::LONGEST ) {
				return new WP_Error( 'zdp_say', __( 'That is longer than it has to be. One or two sentences are enough.', 'zorderz' ) );
			}
			$menu = self::menu( $viewer );
			if ( ! $menu ) {
				return new WP_Error( 'zdp_nothing', __( 'There is nothing you can plot on this site yet.', 'zorderz' ) );
			}
			$can = self::availability( $viewer );
			if ( 'ready' !== $can['state'] ) {
				return new WP_Error( 'zdp_ai_' . $can['state'], $can['why'] );
			}
			if ( ! self::take_turn( $viewer ) ) {
				/* translators: %s: how often one may ask in an hour */
				return new WP_Error( 'zdp_often', sprintf( __( 'You have asked %s times this hour. Use the form for the next one: it draws the same plot.', 'zorderz' ), number_format_i18n( self::hourly() ) ) );
			}

			$answer = ZDZ_LLM_Road::ask( 'extract', array( 'system' => self::instructions( $menu ), 'content' => $said, 'json' => true ), self::context( $viewer ) );
			if ( is_wp_error( $answer ) ) {
				$kind = (string) ( ( (array) $answer->get_error_data() )['kind'] ?? '' );
				if ( in_array( $kind, self::SICK, true ) && class_exists( 'Zdz_Service_Breaker' ) ) {
					Zdz_Service_Breaker::record_failure( self::SERVICE );
				}
				return new WP_Error( 'zdp_ai', $answer->get_error_message() );
			}
			if ( class_exists( 'Zdz_Service_Breaker' ) ) {
				Zdz_Service_Breaker::record_success( self::SERVICE );
			}

			$got = ZDZ_Core_LLM::parse_json( (string) $answer['text'] );
			if ( ! is_array( $got ) ) {
				return new WP_Error( 'zdp_say', __( 'That could not be turned into a plot. Say what a row is, and what a dot means.', 'zorderz' ) );
			}
			if ( isset( $got['miss'] ) ) {
				return new WP_Error( 'zdp_miss', self::miss( is_scalar( $got['miss'] ) ? (string) $got['miss'] : '', $menu ) );
			}
			return ZDP_Spec::check( array_intersect_key( $got, array_flip( ZDP_Spec::FIELDS ) ) );
		}

		private static function hourly(): int {
			return max( 1, (int) apply_filters( 'zdz_dotplot_hourly', self::HOURLY ) );
		}

		/** One more question in this hour, or false when there were enough. */
		private static function take_turn( int $viewer ): bool {
			$key = 'zdp_said_' . $viewer . '_' . gmdate( 'YmdH' );
			$n   = (int) get_transient( $key );
			if ( $n >= self::hourly() ) {
				return false;
			}
			set_transient( $key, $n + 1, HOUR_IN_SECONDS );
			return true;
		}

		/** Everything this person may put on a plot: kind of row => what there is for it. */
		public static function menu( int $viewer ): array {
			$out = array();
			foreach ( ZDP_Rows::all() as $key => $kind ) {
				$marks = ZDP_Marks::for_rows( $key, ZDP_Access::of( $viewer, $key ) );
				if ( $marks ) {
					$out[ $key ] = array( 'kind' => $kind, 'marks' => $marks );
				}
			}
			return $out;
		}

		private static function instructions( array $menu ): string {
			$l = array(
				'You turn one sentence into the description of a dot plot. Answer with JSON and nothing else.',
				'A dot plot: every row is one thing, every column is one day, and a dot says that something happened to that thing on that day.',
				'',
			);
			foreach ( $menu as $key => $m ) {
				$l[]   = 'ROWS "' . $key . '": ' . $m['kind']['label'];
				$steps = array();
				foreach ( $m['marks'] as $mk => $mark ) {
					$l[] = '  mark ' . $mk . ': ' . $mark['label'];
					if ( '' !== $mark['family'] ) {
						$steps[ $mark['family'] ][] = $mk;
					}
				}
				foreach ( $steps as $name => $of ) {
					if ( count( $of ) > 1 ) {
						$l[] = '  steps of one thing ("' . $name . '"), in order: ' . implode( ', ', $of );
					}
				}
				if ( $m['kind']['groups'] ) {
					$l[] = '  group by: ' . implode( ', ', array_keys( $m['kind']['groups'] ) );
				}
				$l[] = '  sort by: ' . implode( ', ', array_keys( $m['kind']['sorts'] + ZDP_Rows::dot_sorts() ) );
				$l[] = '';
			}
			$l[] = 'draw: "dots" (a dot a day), "spans" (the wait between steps; only when every mark is a step of the same thing), or "density" (darker for more; only with one mark).';
			$l[] = 'marks: at most ' . ZDP_Spec::MARKS . ', or ' . ZDP_Spec::STEPS . ' when all are steps of one thing. Fewer read better.';
			$l[] = 'window: {"last": days}, today included, ' . ZDP_Spec::DAYS_LEAST . ' to ' . ZDP_Spec::DAYS_MOST . ', ' . ZDP_Spec::DAYS_USUAL . ' unless a time is named; or {"from":"YYYY-MM-DD","to":"YYYY-MM-DD"} for two dates. Today is ' . current_time( 'Y-m-d' ) . '.';
			$l[] = '';
			$l[] = 'The shape: {"rows":"<rows>","marks":["<mark>"],"window":{"last":84},"draw":"dots","group":[],"sort":{"by":"first","dir":"asc"},"title":"<a short name>"}';
			$l[] = '';
			$l[] = '1. Use only the names listed above. They are all there is.';
			$l[] = '2. Never count, add up, or guess a figure: you choose fields, you answer no question.';
			$l[] = '3. When the sentence asks for something that is not listed, answer exactly {"miss":"<one sentence that says what is missing>"}.';
			return implode( "\n", $l );
		}

		/** What it could not find, and what there is instead. */
		private static function miss( string $said, array $menu ): string {
			$have = array();
			foreach ( $menu as $m ) {
				$have = array_merge( $have, array_column( $m['marks'], 'label' ) );
			}
			$said = mb_substr( sanitize_text_field( $said ), 0, 300 );
			/* translators: %s: a list of marks, for example "Estimate written, Photo taken" */
			return trim( $said . ' ' . sprintf( __( 'You can plot: %s.', 'zorderz' ), implode( ', ', array_slice( array_unique( $have ), 0, 12 ) ) ) );
		}
	}
}
