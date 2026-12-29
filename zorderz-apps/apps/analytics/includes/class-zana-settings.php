<?php
/**
 * ZANA_Settings — Zorderz → Chat: the chat's own settings, the business's facts, and the answer times.
 *
 *   "About you"              on (Core) / off; the weekly pass off (Core) / on
 *   Outreach rest period     days between outreach emails to one customer; 0 (Core) = off
 *   Mailbox words            supplies this business buys by email; admin topics that live in its mail (one a line)
 *   Postal-code lookup       a public service that names the place of a postal code; empty (Core): none is asked (ZANA_Referrals)
 *   Names of payment methods what this business calls the billing system's payment types (ZANA_Pay_Methods)
 *   Website pages            the pages the chat may open: name, address, other words for it, and what kind (ZANA_Page_Nav)
 *   Starter questions        per role, one a line; empty = Core's neutral questions
 *   Answers as they are written   on (Core) / off: finished lines show while an answer is being written (ZANA_Live_Answer)
 *   Quick planning           on (Core) / off: the quick model names the charts a figures question needs (ZANA_Turn_Planner)
 *   A second look at answers   off (Core) / complex / all: a quick model compares an answer with its data (ZANA_Second_Look)
 *   Word for customer view    typed in the chat, it turns customer view on and off (ZANA_Customer_View); empty (Core): only the button does
 *   Customer view: their own prices   off (Core) / on: a person names the customer who looks on first (ZANA_Customer_Own)
 *   Prices on the shared device   off (Core) / on: its ask bar answers price questions from the price book (ZANA_Price_Route)
 *   The shared device may ask     off (Core): it has no chat; on: counts, prices, and know-how, in one chat that is deleted
 *                            each day, with starter questions of its own (ZANA_Shared_Device)
 *   People may share chats   off (Core) / on: a person lets administrators read one chat of theirs, or all (ZANA_Chat_Sharing)
 *   Facts                    the business's own facts (add, edit, delete; import and export as a CSV file:
 *                            ZANA_Facts_File); two blank entries to start from (ZANA_Fact_Starters: legal names, who signs)
 *   Answer times             the last seven days by kind (ZANA_Turn_Timings)
 * Administrators only (manage_options); every option has its own sanitiser.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Settings {

	const PAGE  = 'zana-settings';
	const GROUP = 'zana_settings_group';

	public static function boot(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 45 );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_zana_fact_save', array( __CLASS__, 'post_fact_save' ) );
		add_action( 'admin_post_zana_fact_delete', array( __CLASS__, 'post_fact_delete' ) );
	}

	public static function menu(): void {
		$parent = menu_page_url( 'zdz-core-settings', false ) ? 'zdz-core-settings' : 'options-general.php';
		add_submenu_page( $parent, __( 'Chat', 'zorderz' ), __( 'Chat', 'zorderz' ), 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	/** The lookup's address; one that cannot be used is refused by name and the old one stays. */
	public static function place_url( $v ): string {
		$typed = is_scalar( $v ) ? trim( (string) $v ) : '';
		$url   = ZANA_Referrals::sanitize_place_url( $typed );
		if ( '' !== $typed && '' === $url ) {
			add_settings_error( self::GROUP, 'place_url', __( 'Postal-code lookup was not changed: it needs an address that begins with https:// and has {zip} in it.', 'zorderz' ) );
			return (string) get_option( ZANA_Referrals::PLACE_URL_OPT, '' );
		}
		return $url;
	}

	public static function register(): void {
		register_setting( self::GROUP, ZANA_User_Memory::ENABLED_OPT, array( 'type' => 'string', 'default' => '1', 'sanitize_callback' => array( __CLASS__, 'bool01' ) ) );
		register_setting( self::GROUP, ZANA_User_Memory::WEEKLY_OPT, array( 'type' => 'string', 'default' => '0', 'sanitize_callback' => array( __CLASS__, 'bool01' ) ) );
		register_setting( self::GROUP, ZANA_Email_Cooldown::DAYS_OPT, array( 'type' => 'integer', 'default' => 0, 'sanitize_callback' => array( 'ZANA_Email_Cooldown', 'sanitize_days' ) ) );
		register_setting( self::GROUP, ZANA_Mail_Relevance::SUPPLY_OPT, array( 'type' => 'array', 'default' => array(), 'sanitize_callback' => array( __CLASS__, 'word_lines' ) ) );
		register_setting( self::GROUP, ZANA_Mail_Relevance::ADMIN_OPT, array( 'type' => 'array', 'default' => array(), 'sanitize_callback' => array( __CLASS__, 'word_lines' ) ) );
		register_setting( self::GROUP, ZANA_Pay_Methods::OPTION, array( 'type' => 'string', 'default' => '', 'sanitize_callback' => array( __CLASS__, 'pay_methods' ) ) );
		register_setting( self::GROUP, ZANA_Referrals::PLACE_URL_OPT, array( 'type' => 'string', 'default' => '', 'sanitize_callback' => array( __CLASS__, 'place_url' ) ) );
		register_setting( self::GROUP, ZANA_Page_Nav::OPT, array( 'type' => 'string', 'default' => '', 'sanitize_callback' => array( __CLASS__, 'page_map' ) ) );
		register_setting( self::GROUP, ZANA_Live_Answer::OPTION, array( 'type' => 'string', 'default' => '1', 'sanitize_callback' => array( __CLASS__, 'bool01' ) ) );
		register_setting( self::GROUP, ZANA_Attach::OPTION, array( 'type' => 'string', 'default' => '0', 'sanitize_callback' => array( __CLASS__, 'bool01' ) ) );
		register_setting( self::GROUP, ZANA_Turn_Planner::OPTION, array( 'type' => 'string', 'default' => '1', 'sanitize_callback' => array( __CLASS__, 'bool01' ) ) );
		register_setting( self::GROUP, ZANA_Second_Look::OPTION, array( 'type' => 'string', 'default' => 'off', 'sanitize_callback' => array( 'ZANA_Second_Look', 'sanitize' ) ) );
		register_setting( self::GROUP, ZANA_Customer_Own::OPTION, array( 'type' => 'string', 'default' => '0', 'sanitize_callback' => array( __CLASS__, 'bool01' ) ) );
		register_setting( self::GROUP, ZANA_Customer_View::WORD_OPT, array( 'type' => 'string', 'default' => '', 'sanitize_callback' => array( 'ZANA_Customer_View', 'sanitize_word' ) ) );
		register_setting( self::GROUP, ZANA_Price_Route::SHARED_OPT, array( 'type' => 'string', 'default' => '0', 'sanitize_callback' => array( __CLASS__, 'bool01' ) ) );
		register_setting( self::GROUP, ZANA_Shared_Device::OPTION, array( 'type' => 'string', 'default' => '0', 'sanitize_callback' => array( __CLASS__, 'bool01' ) ) );
		register_setting( self::GROUP, ZANA_Shared_Device::MODEL_OPT, array( 'type' => 'string', 'default' => 'same', 'sanitize_callback' => array( 'ZANA_Shared_Device', 'sanitize_model' ) ) );
		register_setting( self::GROUP, ZANA_Shared_Device::STARTERS_OPT, array( 'type' => 'string', 'default' => '', 'sanitize_callback' => array( 'ZANA_Starters', 'sanitize' ) ) );
		register_setting( self::GROUP, ZANA_Chat_Sharing::OPTION, array( 'type' => 'string', 'default' => '0', 'sanitize_callback' => array( __CLASS__, 'bool01' ) ) );
		foreach ( array_keys( ZANA_Starters::BUCKETS ) as $b ) {
			register_setting( self::GROUP, ZANA_Starters::OPTION_PREFIX . $b, array( 'type' => 'string', 'default' => '', 'sanitize_callback' => array( 'ZANA_Starters', 'sanitize' ) ) );
		}
	}

	/**
	 * Tell the person which lines of a "this = that" box are not kept, once a request (WordPress cleans a new option twice).
	 *
	 * @param callable $reads callable( string $line ): bool, is this line one that is kept?
	 */
	public static function say_left_out( string $option, string $title, string $typed, callable $reads ): void {
		static $said = array();
		$left = array();
		foreach ( preg_split( '/[\r\n]+/', $typed ) as $line ) {
			if ( '' !== trim( $line ) && ! $reads( $line ) ) {
				$left[] = '"' . trim( sanitize_text_field( $line ) ) . '"';
			}
		}
		if ( $left && ! isset( $said[ $option ] ) && function_exists( 'add_settings_error' ) ) {
			$said[ $option ] = true;
			/* translators: 1: the title of the box, 2: the lines that were left out */
			add_settings_error( $option, $option, sprintf( __( '%1$s: %2$s was left out. A line needs an equals sign with words on both sides.', 'zorderz' ), $title, implode( ', ', array_slice( $left, 0, 5 ) ) ) );
		}
	}

	/** The box of payment names: what is kept of it, and a word about what is not. */
	public static function pay_methods( $v ): string {
		if ( is_string( $v ) ) {
			self::say_left_out( ZANA_Pay_Methods::OPTION, __( 'Names of payment methods', 'zorderz' ), $v, static function ( $line ) { return '' !== ZANA_Pay_Methods::sanitize( $line ); } );
		}
		return ZANA_Pay_Methods::sanitize( $v );
	}

	public static function bool01( $v ): string {
		return empty( $v ) || '0' === (string) $v ? '0' : '1';
	}

	/** One word or phrase a line (letters, digits, spaces, hyphens, apostrophes; 2–40 characters; at most 80). */
	public static function word_lines( $v ): array {
		$v   = is_array( $v ) ? $v : preg_split( '/[\r\n,]+/', (string) $v );
		$out = array();
		foreach ( (array) $v as $w ) {
			$w = strtolower( trim( (string) $w ) );
			if ( preg_match( '/^[a-z0-9][a-z0-9 \'\-]{1,39}$/', $w ) ) {
				$out[] = $w;
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 80 );
	}

	/** The website pages: the rows of the settings page, or a whole list (JSON text or an array). What cannot be read keeps the old list. */
	public static function page_map( $v ): string {
		if ( is_array( $v ) && isset( $v['rows'] ) ) {
			$left = array();
			$map  = ZANA_Page_Nav::from_rows( (array) $v['rows'], $left );
			if ( $left && function_exists( 'add_settings_error' ) ) {
				$left = array_map( static function ( $n ) { return '"' . sanitize_text_field( $n ) . '"'; }, array_slice( $left, 0, 5 ) );
				/* translators: %s: names of pages, in quotes */
				add_settings_error( ZANA_Page_Nav::OPT, 'zana_page_map', esc_html( sprintf( __( 'Website pages: %s was left out. A page needs a name, and its address as your browser shows it, such as https://www.example.com/services.', 'zorderz' ), implode( ', ', $left ) ) ) );
			}
			return $map ? (string) wp_json_encode( $map ) : '';
		}
		if ( is_string( $v ) ) {
			$v = trim( $v );
			if ( '' === $v ) {
				return '';
			}
			$v = json_decode( $v, true );
		}
		if ( ! is_array( $v ) ) {
			if ( function_exists( 'add_settings_error' ) ) {
				add_settings_error( ZANA_Page_Nav::OPT, 'zana_page_map', __( 'The website pages could not be read, so the list stays as it was.', 'zorderz' ) );
			}
			$was = get_option( ZANA_Page_Nav::OPT, '' );
			return is_string( $was ) ? $was : (string) wp_json_encode( $was );
		}
		$map = ZANA_Page_Nav::clean_map( $v );
		return $map ? (string) wp_json_encode( $map ) : '';
	}

	/** The rows of the website pages, with three empty ones under them. */
	private static function page_rows(): string {
		$kinds = array(
			'primary_pages'   => __( 'A page', 'zorderz' ),
			'tools'           => __( 'A tool, such as a price calculator', 'zorderz' ),
			'company_utility' => __( 'About the company', 'zorderz' ),
		);
		$blank = array( 'group' => 'primary_pages', 'id' => '', 'name' => '', 'url' => '', 'words' => '', 'category' => '', 'description' => '' );
		$h     = '<table class="widefat striped" style="max-width:1000px"><thead><tr><th>' . esc_html__( 'Name', 'zorderz' ) . '</th><th>' . esc_html__( 'Address', 'zorderz' ) . '</th><th>' . esc_html__( 'Other words for it', 'zorderz' ) . '</th><th>' . esc_html__( 'What it is', 'zorderz' ) . '</th></tr></thead><tbody>';
		foreach ( array_merge( ZANA_Page_Nav::rows(), array_fill( 0, 3, $blank ) ) as $i => $r ) {
			$n   = ZANA_Page_Nav::OPT . '[rows][' . $i . ']';
			$box = static function ( string $k, string $label, string $hint = '', string $type = 'text' ) use ( $n, $r ): string {
				return '<input type="' . $type . '" class="widefat" name="' . esc_attr( $n . '[' . $k . ']' ) . '" value="' . esc_attr( $r[ $k ] ) . '" placeholder="' . esc_attr( $hint ) . '" aria-label="' . esc_attr( $label ) . '" />';
			};
			$h  .= '<tr><td>' . $box( 'name', __( 'Name', 'zorderz' ), '' === $r['name'] ? __( 'Services', 'zorderz' ) : '' );
			foreach ( array( 'id', 'category', 'description' ) as $k ) {
				$h .= '<input type="hidden" name="' . esc_attr( $n . '[' . $k . ']' ) . '" value="' . esc_attr( $r[ $k ] ) . '" />';
			}
			$h .= '</td><td>' . $box( 'url', __( 'Address', 'zorderz' ), '' === $r['name'] ? 'https://www.example.com/services' : '' ) . '</td><td>' . $box( 'words', __( 'Other words for it', 'zorderz' ), '' === $r['name'] ? __( 'what we do, our work', 'zorderz' ) : '' ) . '</td><td><select name="' . esc_attr( $n . '[group]' ) . '" aria-label="' . esc_attr__( 'What it is', 'zorderz' ) . '">';
			foreach ( $kinds as $g => $label ) {
				$h .= '<option value="' . esc_attr( $g ) . '"' . selected( $g, $r['group'], false ) . '>' . esc_html( $label ) . '</option>';
			}
			$h .= '</select></td></tr>';
		}
		return $h . '</tbody></table>';
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$labels = ZANA_Starters::labels();
		echo '<div class="wrap"><h1>' . esc_html__( 'Chat', 'zorderz' ) . '</h1>';
		settings_errors();
		echo '<form method="post" action="options.php">';
		settings_fields( self::GROUP );
		echo '<table class="form-table" role="presentation">';
		$row = function ( $label, $html, $desc = '' ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $html . ( '' !== $desc ? '<p class="description">' . esc_html( $desc ) . '</p>' : '' ) . '</td></tr>';   // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $html is built from escaped parts below
		};
		$check = function ( $opt, $on ) {
			return '<input type="hidden" name="' . esc_attr( $opt ) . '" value="0" /><label><input type="checkbox" name="' . esc_attr( $opt ) . '" value="1"' . checked( $on, true, false ) . ' /> ' . esc_html__( 'On', 'zorderz' ) . '</label>';
		};
		$row( __( '"About you"', 'zorderz' ), $check( ZANA_User_Memory::ENABLED_OPT, ZANA_User_Memory::enabled() ), __( 'People can ask the chat to remember a sentence about how they like to work, and see and delete each one.', 'zorderz' ) );
		$row( __( '"About you": weekly pass', 'zorderz' ), $check( ZANA_User_Memory::WEEKLY_OPT, ZANA_User_Memory::weekly_enabled() ), __( 'Once a week, at most one new sentence a person, from a habit seen on three different days. The site\'s Ai writes it.', 'zorderz' ) );
		$row( __( 'Outreach rest period (days)', 'zorderz' ), '<input type="number" min="0" max="' . (int) ZANA_Email_Cooldown::MAX_DAYS . '" class="small-text" name="' . esc_attr( ZANA_Email_Cooldown::DAYS_OPT ) . '" value="' . (int) ZANA_Email_Cooldown::days() . '" />', __( '0 = off. Days between one outreach email to a customer and the next. Job emails and replies are always allowed.', 'zorderz' ) );
		$row( __( 'Supplies bought by email', 'zorderz' ), '<textarea rows="3" cols="50" name="' . esc_attr( ZANA_Mail_Relevance::SUPPLY_OPT ) . '">' . esc_textarea( implode( "\n", self::word_lines( get_option( ZANA_Mail_Relevance::SUPPLY_OPT, array() ) ) ) ) . '</textarea>', __( 'One a line. "How many … have I ordered?" with one of these is answered from the person\'s mail.', 'zorderz' ) );
		$row( __( 'Admin topics in the mailbox', 'zorderz' ), '<textarea rows="3" cols="50" name="' . esc_attr( ZANA_Mail_Relevance::ADMIN_OPT ) . '">' . esc_textarea( implode( "\n", self::word_lines( get_option( ZANA_Mail_Relevance::ADMIN_OPT, array() ) ) ) ) . '</textarea>', __( 'One a line, added to insurance, license, bonding, workers\' comp and payroll tax.', 'zorderz' ) );
		$row( __( 'Answers as they are written', 'zorderz' ), $check( ZANA_Live_Answer::OPTION, '0' !== (string) get_option( ZANA_Live_Answer::OPTION, '1' ) ), __( 'The chat shows an answer\'s finished lines while the rest is being written. The checked answer then takes their place. Off: every answer arrives whole.', 'zorderz' ) );
		$row( __( 'Quick planning', 'zorderz' ), $check( ZANA_Turn_Planner::OPTION, '0' !== (string) get_option( ZANA_Turn_Planner::OPTION, '1' ) ), __( 'For a question about figures, a quick model picks the charts to read, and the main model writes the answer from them. Off: the main model does both.', 'zorderz' ) );
		$looks = '';
		foreach ( ZANA_Second_Look::labels() as $v => $label ) {
			$looks .= '<label style="display:block"><input type="radio" name="' . esc_attr( ZANA_Second_Look::OPTION ) . '" value="' . esc_attr( $v ) . '"' . checked( ZANA_Second_Look::mode(), $v, false ) . ' /> ' . esc_html( $label ) . '</label>';
		}
		$row( __( 'A second look at answers', 'zorderz' ), $looks, __( 'Before an answer is shown, the quick model compares it with the data it was written from. When a figure is wrong, the answer is written once more, and a line under it says what was found. It takes some seconds longer and counts toward the person\'s daily Ai allowance.', 'zorderz' )
			. ( 0 === ZANA_LLM_Client::form_seconds() ? ' ' . __( 'This site has no quick model now, so nothing is looked at.', 'zorderz' ) : '' ) );
		$row( __( 'Pictures and PDFs in the chat', 'zorderz' ), $check( ZANA_Attach::OPTION, ZANA_Attach::pictures() ), __( 'People can add pictures and PDFs to a question. They are sent to the Ai as they are, with every name and number they show. Off: only text files (CSV, TXT, MD, JSON, and HTML) can be added; they are read on this server, and customer details in them are coded.', 'zorderz' ) );
		$row( __( 'Word for customer view', 'zorderz' ), '<input type="text" class="regular-text" maxlength="' . (int) ZANA_Customer_View::WORD_MAX . '" name="' . esc_attr( ZANA_Customer_View::WORD_OPT ) . '" value="' . esc_attr( ZANA_Customer_View::word() ) . '" />', __( 'Customer view is for a screen that a customer sees: company figures, records, earlier chats, and changes are off in the chat until it is turned off, or for four hours. The button is under the starter questions of a new chat. A word here does the same when somebody sends it as a message on its own. Empty: only the button.', 'zorderz' ) );
		$row( __( 'Customer view: their own prices', 'zorderz' ), $check( ZANA_Customer_Own::OPTION, ZANA_Customer_Own::enabled() ), __( 'Before customer view begins, a person can say which customer looks on. The chat may then speak of that customer\'s own estimates and invoices, and of the list prices of your price book. They are read before the view begins; while the customer looks on nothing is looked up, and every other amount, customer, and record stays closed. Off: no amount is shown at all.', 'zorderz' ) );
		$row( __( 'Prices on the shared device', 'zorderz' ), $check( ZANA_Price_Route::SHARED_OPT, '1' === (string) get_option( ZANA_Price_Route::SHARED_OPT, '0' ) ), __( 'The shared device\'s ask bar answers short price questions from the price book, and nothing else. Never while Estimates hides prices (blind pricing).', 'zorderz' ) );
		$row( __( 'The shared device may ask questions', 'zorderz' ), $check( ZANA_Shared_Device::OPTION, ZANA_Shared_Device::on() ), __( 'Off: the shared device has no chat, and no button for it. On: it is answered there with counts (jobs, customers, estimates, leads), prices from the price book, and how things are done, from the facts below that everybody may see and from Knowledge\'s documents for all employees. Never a customer\'s name or contact, no other amount of money, nothing about one person, no mail, no files, and no changes. The device has one chat; "New chat" deletes it, and it is deleted by itself a day after it was begun. Its answers count toward one daily Ai allowance.', 'zorderz' ) );
		$which = '';
		foreach ( ZANA_Shared_Device::model_labels() as $v => $label ) {
			$which .= '<label style="display:block"><input type="radio" name="' . esc_attr( ZANA_Shared_Device::MODEL_OPT ) . '" value="' . esc_attr( $v ) . '"' . checked( ZANA_Shared_Device::model(), $v, false ) . ' /> ' . esc_html( $label ) . '</label>';
		}
		$row( __( 'Which model answers on the shared device', 'zorderz' ), $which, __( 'The quick model costs less for each question. The daily Ai allowance stays the same. The models and their prices are set under Zorderz → Ai usage.', 'zorderz' )
			. ( ZANA_Shared_Device::has_quick_model() ? '' : ' ' . __( 'This site has no quick model with a price now, so the shared device is answered by the same model as everybody.', 'zorderz' ) ) );
		$row( __( 'Starter questions: the shared device', 'zorderz' ), '<textarea rows="3" cols="80" name="' . esc_attr( ZANA_Shared_Device::STARTERS_OPT ) . '" placeholder="' . esc_attr( implode( "\n", ZANA_Shared_Device::default_starters() ) ) . '">' . esc_textarea( (string) get_option( ZANA_Shared_Device::STARTERS_OPT, '' ) ) . '</textarea>', __( 'One a line; three are shown at a time. Empty = the neutral questions shown greyed. Ask for counts and for know-how, not for money or customers.', 'zorderz' ) );
		$row( __( 'People may share chats with administrators', 'zorderz' ), $check( ZANA_Chat_Sharing::OPTION, ZANA_Chat_Sharing::on() ), __( 'A person can let the administrators read one of their chats, or all of them, and stop at any time. Only the person can switch that on. An administrator reads, and changes nothing; every reading is in the activity log, and the person sees who opened what. Turning this off takes back everything that was shared.', 'zorderz' ) );
		$row( __( 'Names of payment methods', 'zorderz' ), '<textarea rows="3" cols="50" name="' . esc_attr( ZANA_Pay_Methods::OPTION ) . '" placeholder="' . esc_attr__( 'Quick transfer = Bank Transfer', 'zorderz' ) . '">' . esc_textarea( (string) get_option( ZANA_Pay_Methods::OPTION, '' ) ) . '</textarea>', __( 'One a line: what people here say = the payment type in your billing system. The chat then understands the word in a question about payments and writes it beside the type.', 'zorderz' ) );
		$row( __( 'Postal-code lookup', 'zorderz' ), '<input type="url" class="regular-text" style="max-width:100%" maxlength="300" placeholder="https://zip.example.com/{zip}" name="' . esc_attr( ZANA_Referrals::PLACE_URL_OPT ) . '" value="' . esc_attr( (string) get_option( ZANA_Referrals::PLACE_URL_OPT, '' ) ) . '" />', __( 'For "Needs a referral", when a postal code is in no territory of yours: the address of a public service that answers with the name of the place, as JSON, with {zip} where the code goes. It is sent the postal code and nothing else. Empty: no code leaves the site.', 'zorderz' ) );
		$row( __( 'Website pages', 'zorderz' ), self::page_rows(), __( 'The pages of your website that people may ask the chat for ("show me the services page"). Other words, with commas between them: what people here call that page. A tool opens also when the question names a price. To take a page off, empty its name and its address. Save to get more empty rows. No page here: the chat opens none.', 'zorderz' ) );
		foreach ( $labels as $b => $label ) {
			/* translators: %s: a role */
			$row( sprintf( __( 'Starter questions: %s', 'zorderz' ), $label ), '<textarea rows="3" cols="80" name="' . esc_attr( ZANA_Starters::OPTION_PREFIX . $b ) . '" placeholder="' . esc_attr( implode( "\n", ZANA_Starters::defaults( $b ) ) ) . '">' . esc_textarea( (string) get_option( ZANA_Starters::OPTION_PREFIX . $b, '' ) ) . '</textarea>', __( 'One a line. Empty = the neutral questions shown greyed.', 'zorderz' ) );
		}
		echo '</table>';
		submit_button();
		echo '</form>';
		self::render_facts();
		ZANA_Facts_File::render();
		ZANA_Estimates_File::render();
		ZANA_Digest::render();
		ZANA_Feed_Block::render();
		ZANA_Turn_Timings::render_panel();
		echo '</div>';
	}

	private static function render_facts(): void {
		echo '<h2>' . esc_html__( 'The business\'s facts', 'zorderz' ) . '</h2><p>' . esc_html__( 'What the chat may state about the business. A fact above someone\'s level is never in their chat.', 'zorderz' ) . '</p>';
		$facts = ZANA_Company_Facts::get_all();
		if ( $facts ) {
			echo '<table class="widefat striped" style="max-width:1100px"><thead><tr><th>' . esc_html__( 'Id', 'zorderz' ) . '</th><th>' . esc_html__( 'Category', 'zorderz' ) . '</th><th>' . esc_html__( 'Label', 'zorderz' ) . '</th><th>' . esc_html__( 'Value', 'zorderz' ) . '</th><th>' . esc_html__( 'Who sees it', 'zorderz' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $facts as $f ) {
				$del = wp_nonce_url( admin_url( 'admin-post.php?action=zana_fact_delete&id=' . rawurlencode( (string) $f['id'] ) ), 'zana_fact_delete_' . $f['id'] );
				echo '<tr><td><code>' . esc_html( $f['id'] ) . '</code></td><td>' . esc_html( $f['category'] ) . '</td><td>' . esc_html( $f['label'] ) . '</td><td>' . esc_html( mb_substr( (string) $f['value'], 0, 300 ) ) . '</td><td>' . esc_html( $f['tier_limit'] ) . '</td><td><a href="' . esc_url( $del ) . '">' . esc_html__( 'Delete', 'zorderz' ) . '</a></td></tr>';
			}
			echo '</tbody></table>';
		}
		// A blank entry the administrator chose fills the form with its labels (ZANA_Fact_Starters); nothing is stored here.
		$blank = class_exists( 'ZANA_Fact_Starters' ) ? ZANA_Fact_Starters::chosen() : null;
		if ( class_exists( 'ZANA_Fact_Starters' ) ) {
			echo ZANA_Fact_Starters::links_html( admin_url( 'admin.php?page=' . self::PAGE ) );   // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- links_html() escapes every address and label it writes
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="zana_fact_save" />';
		wp_nonce_field( 'zana_fact_save' );
		echo '<p><input name="id" value="' . esc_attr( $blank ? $blank['id'] : '' ) . '" placeholder="' . esc_attr__( 'id (e.g. opening_hours)', 'zorderz' ) . '" /> <select name="category">';
		foreach ( ZANA_Company_Facts::CATEGORIES as $c ) {
			echo '<option value="' . esc_attr( $c ) . '"' . selected( $blank ? $blank['category'] : '', $c, false ) . '>' . esc_html( $c ) . '</option>';
		}
		echo '</select> <select name="tier_limit">';
		foreach ( ZANA_Company_Facts::TIER_LIMITS as $t ) {
			echo '<option value="' . esc_attr( $t ) . '"' . selected( $blank ? $blank['tier_limit'] : '', $t, false ) . '>' . esc_html( $t ) . '</option>';
		}
		echo '</select> <input name="label" value="' . esc_attr( $blank ? $blank['label'] : '' ) . '" placeholder="' . esc_attr__( 'label', 'zorderz' ) . '" /></p><p><textarea name="value" rows="' . ( $blank ? 10 : 3 ) . '" cols="80" placeholder="' . esc_attr__( 'the fact (saving an existing id replaces it)', 'zorderz' ) . '">' . esc_textarea( $blank ? ZANA_Fact_Starters::template( $blank['id'] ) : '' ) . '</textarea></p>';
		submit_button( __( 'Save fact', 'zorderz' ), 'secondary', 'submit', false );
		echo '</form>';
	}

	public static function post_fact_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), 403 );
		}
		check_admin_referer( 'zana_fact_save' );
		$fact = array(
			'id'         => wp_unslash( (string) ( $_POST['id'] ?? '' ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ZANA_Company_Facts::save() sanitizes every field (allow-lists, wp_strip_all_tags) before it is stored
			'category'   => wp_unslash( (string) ( $_POST['category'] ?? '' ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ZANA_Company_Facts::save() sanitizes every field (allow-lists, wp_strip_all_tags) before it is stored
			'label'      => wp_unslash( (string) ( $_POST['label'] ?? '' ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ZANA_Company_Facts::save() sanitizes every field (allow-lists, wp_strip_all_tags) before it is stored
			'value'      => wp_unslash( (string) ( $_POST['value'] ?? '' ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ZANA_Company_Facts::save() sanitizes every field (allow-lists, wp_strip_all_tags) before it is stored
			'tier_limit' => wp_unslash( (string) ( $_POST['tier_limit'] ?? 'all' ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ZANA_Company_Facts::save() sanitizes every field (allow-lists, wp_strip_all_tags) before it is stored
		);
		if ( class_exists( 'ZANA_Fact_Starters' ) ) {
			// a blank entry's labels left as they came are not facts: they are dropped, and an entry with nothing typed is refused below
			$fact['value'] = ZANA_Fact_Starters::filled( sanitize_key( $fact['id'] ), $fact['value'] );
		}
		$r = ZANA_Company_Facts::save( $fact );
		if ( empty( $r['success'] ) ) {
			wp_die( esc_html( (string) $r['error'] ), 400 );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	public static function post_fact_delete(): void {
		$id = sanitize_key( wp_unslash( (string) ( $_GET['id'] ?? '' ) ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), 403 );
		}
		check_admin_referer( 'zana_fact_delete_' . $id );
		ZANA_Company_Facts::delete( $id );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}
}
