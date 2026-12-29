<?php
/**
 * ZRP_Pack -- this app's settings from an Identity Pack.
 *
 *   catalog.yml      survey_tags             what a survey drive listens for, by a short name: { label, product,
 *                                            product_label, phrases: [ … ], marks: [ hard_to_see, ask, code ],
 *                                            choices: [ other tags, for "ask" ] } (zrp-names.php says what each does)
 *                    marketing.promote        what the trailers' banners and the yard signs promote: a list of lines
 *                    marketing.trailers       by vehicle key: { color: "#0072B2", banner: … }; where Team Roles keeps no
 *                                             vehicles also name, brand (the name on it), length_ft (or length_m), in_use
 *                    marketing.sign_designs   by design key, or a list with a name each: { name, brand, promotes, owned,
 *                                             width_in and height_in (or width_cm and height_cm), measured, in_use }
 *   rules.yml        marketing.sign_days      { home: 14, elsewhere: 28 }: how long a yard sign stays, in days
 *   territories.yml  canvassing.jurisdictions by the road map's code: { name: Exampleton, search: Town of Exampleton,
 *                                             places: [neighbourhoods in it], code_name: what its book of rules is called,
 *                                             hosts: [web sites that publish it] }; only the name is needed
 *
 * Every value is checked the way Settings checks it. What is refused is named with the reason, what is written shows in the
 * pack's preview, and revert puts back exactly what was there. Another part of the app adds its own keys on the filter
 * zrp_pack_entries: rows of { file, path, label, plan: callable( $value ): a ZDZ_Identity_Pack::plan() }.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Pack {

	public static function boot() {
		add_filter( 'zdz_identity_pack_consumers', array( __CLASS__, 'register' ) );
	}

	/** This app's own rows, and those its other parts add. */
	public static function entries() {
		$row  = function ( $file, $path, $label, $plan ) { return array( 'file' => $file, 'path' => $path, 'label' => $label, 'plan' => array( __CLASS__, $plan ) ); };
		$rows = array(
			$row( 'catalog', 'survey_tags', __( 'What the survey listens for', 'zorderz' ), 'plan_tags' ),
			$row( 'catalog', 'marketing.promote', __( 'What we promote', 'zorderz' ), 'plan_promote' ),
			$row( 'catalog', 'marketing.trailers', __( 'Trailers', 'zorderz' ), 'plan_trailers' ),
			$row( 'catalog', 'marketing.sign_designs', __( 'Yard signs', 'zorderz' ), 'plan_designs' ),
			$row( 'rules', 'marketing.sign_days', __( 'Yard signs', 'zorderz' ), 'plan_days' ),
			$row( 'territories', 'canvassing.jurisdictions', __( 'Names of places', 'zorderz' ), 'plan_places' ),
		);
		return array_values( array_filter( (array) apply_filters( 'zrp_pack_entries', $rows ), function ( $r ) {
			return is_array( $r ) && ! empty( $r['file'] ) && ! empty( $r['path'] ) && is_callable( $r['plan'] ?? null );
		} ) );
	}

	/** One entry in the pack's registry per row, each reading one path of one file. */
	public static function register( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( ! class_exists( 'ZDZ_Identity_Pack' ) || ! method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			return $consumers;
		}
		foreach ( self::entries() as $r ) {
			$path = (string) $r['path'];
			$plan = $r['plan'];
			$id   = 'route-planner-' . sanitize_key( str_replace( array( '.', '_' ), '-', $path ) );
			/* translators: %s: one of the app's settings */
			$label            = sprintf( __( 'Route Planner, %s', 'zorderz' ), (string) ( $r['label'] ?? $path ) );
			$consumers[ $id ] = ZDZ_Identity_Pack::option_consumer( $label, (string) $r['file'], array( $path ), function ( array $data ) use ( $path, $plan ) { return call_user_func( $plan, $data[ $path ] ); } );
		}
		return $consumers;
	}

	private static function refuse( array &$plan, $path, $why ) {
		$plan['refused'][] = array( 'path' => $path, 'why' => $why );
	}

	private static function text( $v, $max ) { return is_scalar( $v ) ? mb_substr( trim( sanitize_text_field( (string) $v ) ), 0, $max ) : ''; }

	/** A length or a size given in one of two units, in the first: [ value, understood ]. */
	private static function number( array $row, $field, $other, $per ) {
		if ( isset( $row[ $field ] ) ) {
			return array( is_numeric( $row[ $field ] ) ? (float) $row[ $field ] : 0.0, is_numeric( $row[ $field ] ) );
		}
		if ( isset( $row[ $other ] ) ) {
			return array( is_numeric( $row[ $other ] ) ? (float) $row[ $other ] / $per : 0.0, is_numeric( $row[ $other ] ) );
		}
		return array( 0.0, true );
	}

	/** The business's own tags, in place of those a pack brought before. One of Core's two takes only more phrases. */
	public static function plan_tags( $value ) {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'survey_tags';
		$core = zrp_core_vocabulary();
		$out  = array();
		if ( ! is_array( $value ) || count( $value ) > ZRP_Vocab::MAX_TAGS ) {
			/* translators: %d: how many tags are kept */
			self::refuse( $plan, $path, sprintf( __( 'Write each tag under a short name of its own, at most %d of them.', 'zorderz' ), ZRP_Vocab::MAX_TAGS ) );
			return $plan;
		}
		$known = $core + array_flip( array_map( array( 'ZRP_Vocab', 'slug' ), array_keys( $value ) ) );
		foreach ( $value as $slug => $r ) {
			$at    = "$path.$slug";
			$given = is_array( $r['phrases'] ?? null ) ? $r['phrases'] : array();
			$said  = array_values( array_unique( array_filter( array_map( array( 'ZRP_Vocab', 'clean_phrase' ), array_map( static function ( $p ) { return is_scalar( $p ) ? (string) $p : ''; }, $given ) ), 'strlen' ) ) );
			if ( ! is_string( $slug ) || ZRP_Vocab::slug( $slug ) !== $slug || ! is_array( $r ) || ! $said ) {
				self::refuse( $plan, $at, __( 'A tag needs a short name (2 to 40 small letters, digits, and _) and phrases that are said for it.', 'zorderz' ) );
				continue;
			}
			ZDZ_Identity_Pack::refuse_extra( $plan, $at, $r, isset( $core[ $slug ] ) ? array( 'phrases' ) : array( 'label', 'product', 'product_label', 'phrases', 'marks', 'choices' ) );
			foreach ( $given as $p ) {
				if ( ! is_scalar( $p ) || ( preg_match( '/[^\x00-\x7F]/', str_replace( "\u{2019}", "'", (string) $p ) ) ) ) {
					self::refuse( $plan, "$at.phrases", __( 'Phrases are matched in the letters a to z; another letter in one is left out.', 'zorderz' ) );
					break;
				}
			}
			$marks = ZRP_Vocab::marks( $r['marks'] ?? array() );
			if ( count( $marks ) !== count( (array) ( $r['marks'] ?? array() ) ) ) {
				self::refuse( $plan, "$at.marks", __( 'The marks are hard_to_see, ask, and code.', 'zorderz' ) );
			}
			$ways = ZRP_Vocab::choices( $r['choices'] ?? array() );
			if ( in_array( 'ask', $marks, true ) && ( ! $ways || array_diff_key( array_flip( $ways ), $known ) ) ) {
				self::refuse( $plan, "$at.choices", __( 'A tag marked "ask" needs the tags to choose from, each of them in this list.', 'zorderz' ) );
			}
			$label        = self::text( $r['label'] ?? '', 60 );
			$out[ $slug ] = array( '' !== $label ? $label : ucfirst( str_replace( '_', ' ', $slug ) ), ZRP_Vocab::slug( $r['product'] ?? '' ), self::text( $r['product_label'] ?? '', 60 ), array_slice( $said, 0, ZRP_Vocab::PHRASES ), $marks, $ways );
		}
		if ( $out ) {
			ZDZ_Identity_Pack::plan_option( $plan, $path, 'zrp_vocabulary', $out );
		}
		return $plan;
	}

	public static function plan_promote( $value ) {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'marketing.promote';
		$out  = array();
		foreach ( is_array( $value ) ? $value : preg_split( '/\r\n|\r|\n/', is_scalar( $value ) ? (string) $value : '' ) as $v ) {
			$t = self::text( $v, 120 );
			if ( '' === $t ) {
				self::refuse( $plan, $path, __( 'Each line is a few words: what a sign or a banner promotes.', 'zorderz' ) );
			} elseif ( ! in_array( $t, $out, true ) ) {
				$out[] = $t;
			}
		}
		$text = implode( "\n", $out );
		if ( count( $out ) > 40 || mb_strlen( $text ) > 2000 ) {
			self::refuse( $plan, $path, __( 'At most 40 lines, 2,000 characters in all.', 'zorderz' ) );
		} elseif ( $out ) {
			ZDZ_Identity_Pack::plan_key( $plan, $path, 'zrp_settings', 'trailer_signs', $text );
		}
		return $plan;
	}

	public static function plan_trailers( $value ) {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'marketing.trailers';
		$team = ZRP_Mkt::team_trailers();
		$was  = zrp_get_settings()['mkt_trailers'] ?? array();
		$out  = $was;
		if ( ! is_array( $value ) ) {
			self::refuse( $plan, $path, __( 'Write each trailer under its own key.', 'zorderz' ) );
			return $plan;
		}
		foreach ( $value as $key => $r ) {
			$at = "$path.$key";
			if ( '' === ZRP_Mkt::key_from_team( $key ) || ! is_array( $r ) ) {
				self::refuse( $plan, $at, __( 'A trailer needs a key of its own: small letters, digits and _, starting with a letter.', 'zorderz' ) );
				continue;
			}
			ZDZ_Identity_Pack::refuse_extra( $plan, $at, $r, array( 'name', 'brand', 'length_ft', 'length_m', 'color', 'banner', 'in_use' ) );
			$color = self::text( $r['color'] ?? '', 7 );
			if ( '' !== $color && ! preg_match( '/\A#[0-9a-fA-F]{6}\z/', $color ) ) {
				self::refuse( $plan, "$at.color", __( 'A color is written like "#0072B2", in quotes.', 'zorderz' ) );
				$color = '';
			}
			$row = array_merge( is_array( $was[ $key ] ?? null ) ? $was[ $key ] : array(), array_filter( array( 'color' => $color, 'banner' => self::text( $r['banner'] ?? '', 120 ) ), 'strlen' ) );
			if ( null === $team ) {
				list( $feet, $ok ) = self::number( $r, 'length_ft', 'length_m', 0.3048 );
				if ( ! $ok || $feet < 0 || $feet > 80 ) {
					self::refuse( $plan, "$at.length", __( 'A length is a number of feet (length_ft, at most 80) or meters (length_m).', 'zorderz' ) );
					$feet = 0.0;
				}
				$name = self::text( $r['name'] ?? ( $row['name'] ?? '' ), 40 );
				if ( '' === $name ) {
					self::refuse( $plan, $at, __( 'A trailer needs a name.', 'zorderz' ) );
					continue;
				}
				$row = array_merge( $row, array( 'name' => $name, 'brand' => self::text( $r['brand'] ?? ( $row['brand'] ?? '' ), 40 ), 'length_ft' => $feet > 0 ? round( $feet, 1 ) : (float) ( $row['length_ft'] ?? 0 ), 'active' => array_key_exists( 'in_use', $r ) && ! $r['in_use'] ? 0 : 1 ) );
			} elseif ( ! isset( $team[ $key ] ) ) {
				/* translators: %s: a trailer's key */
				$plan['notes'][] = sprintf( __( 'Team Roles has no trailer "%s"; its color and banner are kept for when it does.', 'zorderz' ), $key );
			}
			$out[ (string) $key ] = $row;
		}
		if ( count( $out ) > 60 ) {
			self::refuse( $plan, $path, __( 'At most 60 trailers.', 'zorderz' ) );
		} elseif ( $out !== $was ) {
			ZDZ_Identity_Pack::plan_key( $plan, $path, 'zrp_settings', 'mkt_trailers', $out );
		}
		return $plan;
	}

	public static function plan_designs( $value ) {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'marketing.sign_designs';
		$was  = ZRP_Signs::designs();
		$rows = $was;
		if ( ! is_array( $value ) ) {
			self::refuse( $plan, $path, __( 'Write each design under its own key, or as a list with a name each.', 'zorderz' ) );
			return $plan;
		}
		foreach ( $value as $k => $r ) {
			$r    = is_array( $r ) ? $r : array();
			$name = self::text( $r['name'] ?? '', 60 );
			$key  = is_string( $k ) ? $k : (string) ( $r['key'] ?? ( '' !== $name ? ZRP_Signs::key_for( $name, array() ) : '' ) );
			$at   = "$path." . ( '' !== $key ? $key : $k );
			if ( ! preg_match( '/\A[a-z0-9_]{1,' . ZRP_Signs::KEY_LEN . '}\z/', $key ) || ( '' === $name && ! isset( $was[ $key ] ) ) ) {
				self::refuse( $plan, $at, __( 'A design needs a name, and a key of at most 20 small letters, digits and _.', 'zorderz' ) );
				continue;
			}
			ZDZ_Identity_Pack::refuse_extra( $plan, $at, $r, array( 'key', 'name', 'brand', 'promotes', 'owned', 'width_in', 'height_in', 'width_cm', 'height_cm', 'measured', 'in_use' ) );
			$new = array_merge( $was[ $key ] ?? array( 'active' => 1 ), array_intersect_key( $r, array( 'brand' => 1, 'promotes' => 1, 'measured' => 1 ) ) );
			$new['name'] = '' !== $name ? $name : $was[ $key ]['name'];
			foreach ( array( 'w_in' => 'width', 'h_in' => 'height' ) as $f => $side ) {
				list( $inches, $ok ) = self::number( $r, $side . '_in', $side . '_cm', 2.54 );
				if ( ! $ok || $inches < 0 || $inches > 120 ) {
					self::refuse( $plan, "$at.$side", __( 'A side is a number of inches (_in, at most 120) or centimeters (_cm).', 'zorderz' ) );
				} elseif ( $inches > 0 ) {
					$new[ $f ] = $inches;
				}
			}
			if ( array_key_exists( 'owned', $r ) ) {
				if ( null !== $r['owned'] && '' !== $r['owned'] && ( ! is_numeric( $r['owned'] ) || $r['owned'] < 0 || $r['owned'] > 999 ) ) {
					self::refuse( $plan, "$at.owned", __( 'How many are owned is a whole number up to 999, or blank for no limit.', 'zorderz' ) );
				} else {
					$new['owned'] = $r['owned'];
				}
			}
			if ( array_key_exists( 'in_use', $r ) ) {
				$new['active'] = ! empty( $r['in_use'] );
			}
			$rows[ $key ] = $new;
		}
		if ( count( $rows ) > ZRP_Signs::MAX ) {
			/* translators: %d: how many designs are kept */
			self::refuse( $plan, $path, sprintf( __( 'At most %d designs.', 'zorderz' ), ZRP_Signs::MAX ) );
			return $plan;
		}
		$keep = ZRP_Signs::to_keep( $rows );
		if ( $keep !== ZRP_Signs::to_keep( $was ) ) {
			ZDZ_Identity_Pack::plan_option( $plan, $path, ZRP_Signs::OPTION, $keep );
		}
		return $plan;
	}

	public static function plan_days( $value ) {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'marketing.sign_days';
		ZDZ_Identity_Pack::refuse_extra( $plan, $path, $value, array( 'home', 'elsewhere' ) );
		foreach ( array( 'home' => array( 'sign_home_days', 120 ), 'elsewhere' => array( 'sign_world_days', 180 ) ) as $k => $to ) {
			if ( ! is_array( $value ) || ! isset( $value[ $k ] ) ) {
				continue;
			}
			$v = $value[ $k ];
			if ( ! preg_match( '/\A\d+\z/', is_scalar( $v ) ? (string) $v : '' ) || (int) $v < 1 || (int) $v > $to[1] ) {
				/* translators: %d: the most days it may be */
				self::refuse( $plan, "$path.$k", sprintf( __( 'A whole number of days, from 1 to %d.', 'zorderz' ), $to[1] ) );
				continue;
			}
			ZDZ_Identity_Pack::plan_key( $plan, "$path.$k", 'zrp_settings', $to[0], (int) $v );
		}
		return $plan;
	}

	public static function plan_places( $value ) {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'canvassing.jurisdictions';
		$out  = array();
		$rows = is_array( $value ) ? $value : array();
		$list = array_keys( $rows ) === array_keys( array_keys( $rows ) );   // a plain list: its numbers are no codes
		foreach ( $rows as $k => $r ) {
			$code = is_string( $k ) || ( ! $list && $k ) ? (string) $k : (string) ( is_array( $r ) ? ( $r['code'] ?? '' ) : '' );
			$one  = zrp_clean_jurisdictions( array( array( 'code' => $code ) + ( is_array( $r ) ? $r : array( 'name' => $r ) ) ) );
			if ( $one ) {
				$out += $one;
				ZDZ_Identity_Pack::refuse_extra( $plan, "$path." . key( $one ), $r, array( 'code', 'name', 'search', 'code_name', 'places', 'hosts' ) );
				$hosts = is_array( $r ) ? ( $r['hosts'] ?? array() ) : array();
				foreach ( is_array( $hosts ) ? $hosts : explode( ',', (string) $hosts ) as $h ) {
					$h = is_scalar( $h ) ? trim( (string) $h ) : '';
					if ( '' !== $h && ! in_array( strtolower( $h ), current( $one )['hosts'] ?? array(), true ) ) {
						self::refuse( $plan, "$path." . key( $one ) . '.hosts', __( 'A web site here is only its name, like rules.example.org.', 'zorderz' ) );
						break;
					}
				}
			} else {
				self::refuse( $plan, "$path." . ( '' !== $code ? $code : $k ), __( 'A place needs its code on the road map (letters, digits, - and _, at most 16) and a name.', 'zorderz' ) );
			}
		}
		if ( $out ) {
			ZDZ_Identity_Pack::plan_option( $plan, $path, 'zrp_jurisdictions', $out );
		}
		return $plan;
	}
}
