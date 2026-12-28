<?php
/**
 * ZDZ_Outside_Ai: which words of this one business may be told to an outside Ai service that is not under zero retention, and
 * the page where an administrator adds to them.
 *
 * ZDZ_Plain_Words knows everyday words and the words for things of any trade. What this business sells, where it works, and
 * whose names are makes come from here:
 *
 *   trade()    single words: of the catalog's items, their other names and their parts, of the price book, the business's own
 *              product words (catalog.yml vocabulary.plain_words and vocabulary.things, knowledge.yml privacy_view.safe_words),
 *              what the apps add (filter zdz_outside_ai_products), and the list typed on the page
 *   phrases()  the same, where several words stand together ("white oak table"), and the places of several words
 *   towns()    the towns the business works in: typed on the page, its places (territories.yml place_names), the town of its
 *              own address, and what the apps add (filter zdz_outside_ai_towns)
 *   makes()    makes that are people's names as well ("Alma"): in a search one of these before a word for a thing is the make
 *   models()   words after which a number is a model (catalog.yml vocabulary.model_words)
 *   visits()   what the business's visits go by after a customer's name (catalog.yml vocabulary.visit_words)
 *
 * A word of the catalog that the site knows as a customer's or a colleague's name, and no dictionary as a word, is not taken:
 * an item called after somebody must not open their name. A word an administrator types is taken as it is.
 *
 * SETTING: Zorderz, Ai usage, "What an outside Ai may be told"; option zdz_outside_ai_words { words, towns, makes }; pack
 * knowledge.yml outside_ai { words, towns, makes }. Empty at the start: a new business has the everyday words and its catalog.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Outside_Ai {

	const OPTION = 'zdz_outside_ai_words';
	const LISTS  = array( 'words', 'towns', 'makes' );

	/** The most entries of a list, and the longest one. */
	const MOST    = array( 'words' => 6000, 'towns' => 1000, 'makes' => 200 );
	const LONGEST = 60;

	const NONCE = 'zdz_outside_ai';

	/** @var array what was read in this request */
	private static $memo = array();

	public static function boot(): void {
		add_filter( 'zdz_identity_pack_consumers', array( __CLASS__, 'pack_consumer' ) );
		add_action( 'admin_post_zdz_outside_ai', array( __CLASS__, 'handle_save' ) );
	}

	public static function forget(): void {
		self::$memo = array();
	}

	/* ================================================================== the setting */

	/** Pure. What somebody typed or a pack carries, as it is kept: { words, towns, makes }, each a list of texts with a letter in them. */
	public static function clean( $raw ): array {
		$raw = is_array( $raw ) ? $raw : array();
		$out = array();
		foreach ( self::LISTS as $list ) {
			$have = array();
			foreach ( is_array( $raw[ $list ] ?? null ) ? $raw[ $list ] : array() as $w ) {
				$w = self::entry( $w );
				if ( '' !== $w ) {
					$have[ mb_strtolower( $w, 'UTF-8' ) ] = $have[ mb_strtolower( $w, 'UTF-8' ) ] ?? $w;
				}
			}
			$out[ $list ] = array_slice( array_values( $have ), 0, self::MOST[ $list ] );
		}
		return $out;
	}

	/** One entry, or '' when it is none: letters with spaces, digits, hyphens, dots, apostrophes, and "&" between them. Pure. */
	public static function entry( $w ): string {
		$w = is_scalar( $w ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $w ) ) : '';
		return mb_strlen( $w, 'UTF-8' ) <= self::LONGEST && preg_match( '/^(?=.*\p{L}{2})[\p{L}\p{N}][\p{L}\p{M}\p{N} &.\'’\/\-]*$/u', $w ) ? $w : '';
	}

	public static function get(): array {
		return self::clean( function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array() );
	}

	/** On zdz_identity_pack_consumers: knowledge.yml outside_ai, previewed, applied, and put back by the Identity Pack. */
	public static function pack_consumer( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) ) {
			$consumers['outside-ai'] = ZDZ_Identity_Pack::option_consumer( __( 'What an outside Ai may be told', 'zorderz' ), 'knowledge', array( 'outside_ai.words', 'outside_ai.towns', 'outside_ai.makes' ), array( __CLASS__, 'plan' ) );
		}
		return $consumers;
	}

	/** A pack's lists replace the ones here; an entry that is none is refused by name. */
	public static function plan( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		foreach ( self::LISTS as $list ) {
			$path = 'outside_ai.' . $list;
			if ( ! isset( $data[ $path ] ) ) {
				continue;
			}
			$typed = is_array( $data[ $path ] ) ? $data[ $path ] : array( $data[ $path ] );
			foreach ( $typed as $w ) {
				if ( '' === self::entry( $w ) ) {
					/* translators: %s: what the pack has in this place */
					$plan['refused'][] = array( 'path' => $path, 'why' => sprintf( __( '"%s" is no word or name: letters, with spaces, digits, or hyphens between them, at most 60.', 'zorderz' ), is_scalar( $w ) ? (string) $w : gettype( $w ) ) );
				}
			}
			$ok = self::clean( array( $list => $typed ) )[ $list ];
			if ( $ok ) {
				ZDZ_Identity_Pack::plan_key( $plan, $path, self::OPTION, $list, $ok );
			}
		}
		return $plan;
	}

	/* ================================================================== what the business sells */

	/** An option's list with its filter, each entry normalised. */
	private static function option_list( string $option, string $filter = '' ): array {
		$raw = function_exists( 'get_option' ) ? get_option( $option, array() ) : array();
		$raw = is_array( $raw ) ? $raw : array();
		$raw = '' !== $filter && function_exists( 'apply_filters' ) ? apply_filters( $filter, $raw ) : $raw;
		return ZDZ_Private::clean_list( is_array( $raw ) ? $raw : array() );
	}

	/** The names of the catalog and the price book: items, their other names, their makes and models, their parts. */
	private static function catalog(): array {
		$out = array();
		$add = static function ( $s ) use ( &$out ) {
			if ( is_scalar( $s ) && '' !== trim( (string) $s ) ) {
				$out[] = (string) $s;
			}
		};
		try {
			if ( class_exists( 'ZDZ_Item_Engine' ) ) {
				foreach ( (array) ZDZ_Item_Engine::all() as $it ) {
					foreach ( array( 'display_name', 'unit_noun_singular', 'unit_noun_plural' ) as $k ) {
						$add( $it[ $k ] ?? '' );
					}
					$add( str_replace( array( '-', '_' ), ' ', (string) ( $it['subtype'] ?? '' ) ) );
					$add( ( $it['attributes'] ?? array() )['brand'] ?? '' );
					foreach ( (array) ( $it['aliases'] ?? array() ) as $a ) {
						$add( is_array( $a ) ? ( $a['value'] ?? '' ) : $a );
					}
				}
			}
			$book = class_exists( 'ZDZ_Price_Book' ) ? ZDZ_Price_Book::published() : null;
			foreach ( is_array( $book ) ? (array) $book['items'] : array() as $it ) {
				foreach ( array( 'label', 'brand', 'model' ) as $k ) {
					$add( $it[ $k ] ?? '' );
				}
			}
		} catch ( Throwable $e ) {
			return $out; // no catalog: fewer words are known, so more is held
		}
		return $out;
	}

	/** { words: word => true, phrases: phrase => true }, from every place that has them. */
	private static function gathered(): array {
		if ( isset( self::$memo['gathered'] ) ) {
			return self::$memo['gathered'];
		}
		self::$memo['gathered'] = array( 'words' => array(), 'phrases' => array() ); // whoever asks while this is read gets the short answer
		$typed  = ZDZ_Private::clean_list( self::get()['words'] );
		$region = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::get( 'contact.address.region', '' ) : ''; // "IL"
		$own    = array_merge( $typed, self::option_list( ZDZ_Private::PLAIN_WORDS_OPT, 'zdz_private_plain_words' ), ZDZ_Private::clean_list( array( $region ) ) );
		$vocab  = class_exists( 'ZDZ_Privacy_View' ) && defined( 'ZDZ_Privacy_View::VOCAB_OPT' ) && function_exists( 'get_option' ) ? get_option( ZDZ_Privacy_View::VOCAB_OPT, array() ) : array();
		$vocab  = is_array( $vocab ) ? $vocab : array();
		/** Product words an app's own settings hold: a list of names of things. */
		$apps  = function_exists( 'apply_filters' ) ? apply_filters( 'zdz_outside_ai_products', array() ) : array();
		$found = array_merge(
			ZDZ_Private::clean_list( self::catalog() ),
			ZDZ_Private::clean_list( is_array( $apps ) ? $apps : array() ),
			self::option_list( ZDZ_Sealed::TRADE_WORDS_OPT, 'zdz_sealed_trade_words' ),
			ZDZ_Private::clean_list( function_exists( 'apply_filters' ) ? (array) apply_filters( 'zdz_private_not_first_names', array(), 'llm' ) : array() ),
			ZDZ_Private::clean_list( (array) ( $vocab['words'] ?? array() ) ),
			ZDZ_Private::clean_list( (array) ( $vocab['phrases'] ?? array() ) )
		);
		$people = self::people();
		$out    = array( 'words' => array(), 'phrases' => array() );
		foreach ( array( array( $own, false ), array( $found, true ) ) as list( $list, $check ) ) {
			foreach ( $list as $line ) {
				$line = (string) $line;
				if ( $check && isset( $people['whole'][ $line ] ) ) {
					continue; // an item that is called as a customer is
				}
				$words = explode( ' ', $line );
				$held  = false;
				foreach ( $words as $w ) {
					if ( strlen( $w ) < 2 || ctype_digit( $w ) ) {
						continue;
					}
					if ( $check && isset( $people['words'][ $w ] ) && ! ZDZ_Plain_Words::is_listed( $w ) ) {
						$held = true;
						continue;
					}
					$out['words'][ $w ] = true;
				}
				if ( ! $held && count( $words ) > 1 && count( $words ) < 6 ) {
					$out['phrases'][ $line ] = true;
				}
			}
		}
		return self::$memo['gathered'] = $out;
	}

	/** The names the site knows: { words: each single one, whole: every name in full }. */
	private static function people(): array {
		try {
			$idx = (array) ZDZ_Private::for( 'llm' )->index();
		} catch ( Throwable $e ) {
			$idx = array();
		}
		$own   = array_fill_keys( ZDZ_Private::own_names(), true );
		$words = array();
		foreach ( array( 'surname', 'first', 'team' ) as $part ) {
			foreach ( (array) ( $idx[ $part ] ?? array() ) as $name => $x ) {
				$words += isset( $own[ $name ] ) ? array() : array_fill_keys( explode( ' ', (string) $name ), true );
			}
		}
		return array( 'words' => $words, 'whole' => (array) ( $idx['ledger'] ?? array() ) + (array) ( $idx['other'] ?? array() ) );
	}

	/** @return array<string,true> */
	public static function trade(): array {
		return self::gathered()['words'];
	}

	/** @return array<string,true> Several words that are nobody together. */
	public static function phrases(): array {
		if ( ! isset( self::$memo['phrases'] ) ) {
			$out = self::gathered()['phrases'] + array_fill_keys( ZDZ_Private::places(), true );
			foreach ( array_keys( self::towns() ) as $k ) {
				if ( false !== strpos( (string) $k, ' ' ) ) {
					$out[ $k ] = true;
				}
			}
			self::$memo['phrases'] = $out;
		}
		return self::$memo['phrases'];
	}

	/* ================================================================== where it works, makes, and numbers */

	/** @return array<string,string> The town, normalised => as it is written. */
	public static function towns(): array {
		if ( isset( self::$memo['towns'] ) ) {
			return self::$memo['towns'];
		}
		$list = array_merge( self::get()['towns'], class_exists( 'ZDZ_Ask_Context' ) ? array_map( 'ucwords', ZDZ_Ask_Context::place_names() ) : array(), array_map( 'ucwords', ZDZ_Private::places() ) );
		$home = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::get( 'contact.address.locality', '' ) : '';
		$list[] = is_scalar( $home ) ? (string) $home : '';
		/** The towns the business works in, as an app knows them: a list of names. */
		$list = function_exists( 'apply_filters' ) ? apply_filters( 'zdz_outside_ai_towns', $list ) : $list;
		$out  = array();
		foreach ( is_array( $list ) ? $list : array() as $t ) {
			$t = self::entry( $t );
			$k = '' !== $t ? ZDZ_Private::norm( $t ) : '';
			if ( '' !== $k && ! isset( $out[ $k ] ) ) {
				$out[ $k ] = $t;
			}
		}
		return self::$memo['towns'] = $out;
	}

	/** Single words of the lists of $option and of $more. */
	private static function words_of( string $as, string $option, string $filter, array $more = array() ): array {
		if ( ! isset( self::$memo[ $as ] ) ) {
			$out = array();
			foreach ( array_merge( ZDZ_Private::clean_list( $more ), '' !== $option ? self::option_list( $option, $filter ) : array() ) as $line ) {
				$out += array_fill_keys( explode( ' ', (string) $line ), true );
			}
			self::$memo[ $as ] = $out;
		}
		return self::$memo[ $as ];
	}

	/** @return array<string,true> */
	public static function makes(): array {
		return self::words_of( 'makes', '', '', self::get()['makes'] );
	}

	/** @return array<string,true> */
	public static function models(): array {
		return self::words_of( 'models', ZDZ_Sealed::MODEL_WORDS_OPT, 'zdz_sealed_model_words' );
	}

	/** @return array<string,true> */
	public static function visits(): array {
		return self::words_of( 'visits', ZDZ_Private::VISIT_WORDS_OPT, 'zdz_private_job_words' );
	}

	/* ================================================================== the page: a part of Zorderz, Ai usage */

	/** POST admin-post.php?action=zdz_outside_ai -> the setting, then back to the page. */
	public static function handle_save(): void {
		if ( ! ZDZ_LLM_Admin::allowed() ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), 403 );
		}
		check_admin_referer( self::NONCE );
		$new = array();
		foreach ( self::LISTS as $list ) {
			$new[ $list ] = (array) preg_split( '/[\r\n,;]+/', sanitize_textarea_field( wp_unslash( (string) ( $_POST[ 'zdz_outside_' . $list ] ?? '' ) ) ), -1, PREG_SPLIT_NO_EMPTY );
		}
		$typed = array_sum( array_map( static function ( $l ) { return count( array_filter( array_map( 'trim', $l ), 'strlen' ) ); }, $new ) );
		$new   = self::clean( $new );
		update_option( self::OPTION, $new, false );
		$left = $typed - array_sum( array_map( 'count', $new ) );
		wp_safe_redirect( add_query_arg( array( 'page' => ZDZ_LLM_Admin::USAGE_PAGE, 'outside' => 1, 'left' => max( 0, $left ) ), admin_url( 'admin.php' ) ) . '#zdz-outside-ai' );
		exit;
	}

	/** The line somebody tries, as an outside Ai would be told it. Nothing of it is kept. Null when nothing was tried. */
	public static function tried(): ?array {
		if ( ! isset( $_POST['zdz_outside_try'] ) || ! ZDZ_LLM_Admin::allowed() || ! check_admin_referer( self::NONCE . '_try' ) ) {
			return null;
		}
		$line = mb_substr( sanitize_textarea_field( wp_unslash( (string) $_POST['zdz_outside_try'] ) ), 0, 2000, 'UTF-8' );
		return '' === trim( $line ) ? null : array( 'line' => $line, 'told' => ZDZ_Plain_Words::clean( $line ) );
	}

	/**
	 * The part of the page. Pure but for the lists.
	 *
	 * @param string     $save  the opening tag and hidden fields of the form that saves; '' leaves the forms out.
	 * @param string     $try   the same of the form that tries a line.
	 * @param array|null $tried tried().
	 * @param int|null   $left  after a save: how many entries were none.
	 */
	public static function section( string $save, string $try, ?array $tried = null, ?int $left = null ): string {
		$v = self::get();
		$h = '<div id="zdz-outside-ai"><h2>' . esc_html__( 'What an outside Ai may be told', 'zorderz' ) . '</h2>';
		if ( null !== $left ) {
			/* translators: %d: how many entries were not kept */
			$h .= '<p class="note">' . esc_html( $left > 0 ? sprintf( _n( 'Saved. %d entry was left out: it is no word or name, or it was there twice.', 'Saved. %d entries were left out: they are no words or names, or were there twice.', $left, 'zorderz' ), $left ) : __( 'Saved.', 'zorderz' ) ) . '</p>';
		}
		$who = array_values( array_filter( array_keys( ZDZ_Core_LLM::ROLES ), array( 'ZDZ_LLM_Road', 'outside' ) ) );
		$h  .= '<p>' . esc_html__( 'The model gateway, and a provider without a zero-retention contract, may keep what they are asked or pass it on. They are told only words that are known to be nobody\'s name: everyday words, sizes, your products, and your towns. Every other word stays here, and is put back into an answer that needs it.', 'zorderz' ) . '</p>';
		$h  .= '<p class="mute">' . esc_html( $who
			/* translators: %s: kinds of question to the Ai, in code words ("write, chat") */
			? sprintf( __( 'This applies now to: %s.', 'zorderz' ), implode( ', ', $who ) )
			: ( ZDZ_LLM_Road::ready( 'classify' )
				? __( 'Right now every question goes to a provider that keeps nothing, with customer details coded.', 'zorderz' )
				: __( 'Right now no Ai is set up, so nothing is asked.', 'zorderz' ) ) ) . '</p>';
		if ( ! ZDZ_Plain_Words::ready() ) {
			$h .= '<p class="note">' . esc_html__( 'The list of your customers\' names cannot be read right now, so nothing is sent to such a service.', 'zorderz' ) . '</p>';
		} elseif ( ! ZDZ_Plain_Words::knows_people() ) {
			$h .= '<p class="note">' . esc_html__( 'The site does not know any customer by name yet. Until it does, Leads and Surveys do not ask such a service. Their names arrive with your first estimates and invoices.', 'zorderz' ) . '</p>';
		}
		$h .= '<p class="mute">' . esc_html( sprintf(
			/* translators: 1: a number of words, 2: a number of towns */
			__( 'Known from your catalog, your price book, and your lists: %1$s words and %2$s towns. A new product is held until it is in the catalog or in the list below.', 'zorderz' ),
			number_format_i18n( count( self::trade() ) ), number_format_i18n( count( self::towns() ) )
		) ) . '</p>';
		if ( '' !== $save ) {
			$fields = array(
				'words' => array( __( 'More words that may be told, one on each line', 'zorderz' ), __( 'Makes, materials, and other words of your trade. If your business writes in another language than English, add its everyday words here as well. Never a person\'s name.', 'zorderz' ), 8 ),
				'towns' => array( __( 'Towns you work in, one on each line', 'zorderz' ), __( 'A town that is not here, in your places, or in your own address is not told.', 'zorderz' ), 5 ),
				'makes' => array( __( 'Makes that are people\'s names too, one on each line', 'zorderz' ), __( 'In a search such a name right before the name of a thing is read as the make; alone it is read as a person, and the Ai is not asked.', 'zorderz' ), 3 ),
			);
			$h .= $save;
			foreach ( $fields as $list => $f ) {
				$h .= '<label for="zdz-outside-' . $list . '">' . esc_html( $f[0] ) . '</label><textarea id="zdz-outside-' . $list . '" name="zdz_outside_' . $list . '" rows="' . (int) $f[2] . '" autocomplete="off" spellcheck="false" aria-describedby="zdz-outside-' . $list . '-d">' . esc_textarea( implode( "\n", $v[ $list ] ) ) . '</textarea><p class="mute" id="zdz-outside-' . $list . '-d">' . esc_html( $f[1] ) . '</p>';
			}
			$h .= '<p><button class="btn" type="submit">' . esc_html__( 'Save the words', 'zorderz' ) . '</button></p></form>';
		}
		if ( '' !== $try ) {
			$h .= $try . '<label for="zdz-outside-try">' . esc_html__( 'Try a line of an invoice', 'zorderz' ) . '</label><textarea id="zdz-outside-try" name="zdz_outside_try" rows="3" autocomplete="off">' . esc_textarea( $tried['line'] ?? '' ) . '</textarea>';
			$h .= '<p class="mute">' . esc_html__( 'Shows what such a service would be told. Nothing is sent, and nothing is kept.', 'zorderz' ) . '</p><p><button class="btn ghost" type="submit">' . esc_html__( 'Show', 'zorderz' ) . '</button></p></form>';
			if ( $tried ) {
				$h .= '<p role="status"><strong>' . esc_html__( 'It would be told:', 'zorderz' ) . '</strong><br>' . nl2br( esc_html( $tried['told'] ) ) . '</p>';
			}
		}
		return $h . '</div>';
	}
}
