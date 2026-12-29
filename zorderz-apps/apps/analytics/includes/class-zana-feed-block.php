<?php
/**
 * ZANA_Feed_Block: advertising and website traffic in the chat's data.
 *
 * A question about advertising (ads, campaigns, clicks, cost per lead …) or about the website (traffic, visitors, page views …)
 * gets the figures of the dates it names, from this site's own tables (ZANA_Feeds): nothing is asked of an outside service while
 * somebody waits. No date in it, nor in the question before: the last 30 days read. Only for people who see the company's
 * figures, as the sales figures beside it; the shared device and Demo Mode get none.
 *
 * SPENT AGAINST INVOICED. Which lead sources advertising brings, and which one a website channel stands for, only the business
 * knows: two lists on Zorderz → Chat, empty at first. With them the block sets what was spent beside what was invoiced for
 * those sources in the same days, from the ledger's own figures. Without them it holds no such comparison.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZANA_Feed_Block {

	const AD_SOURCES      = 'zana_ad_sources';        // list of lead sources, as the ledger writes them
	const CHANNEL_SOURCES = 'zana_channel_sources';   // website channel => lead source
	const GROUP           = 'zana_feed_group';
	const DAYS            = 30;                       // without a date
	const FOLLOW_UP       = 14;                       // words of a follow-up that may lean on the question before
	const MAX_SPANS       = 3;

	/** What an identity pack may set, in its file mappings: the first list, and the second. */
	const PACK = array( 'advertising.lead_sources', 'advertising.channel_sources' );

	const WORDS = array(
		'ads' => '/\b(?:ads?|adverts?|advertis(?:ing|ements?|ed)|adwords|campaigns?|marketing|ppc|pay[- ]per[- ]click|cost per (?:click|lead|conversion)|cpc|cpl|roas|return on ad|click[- ]through|impressions)\b/iu',
		'web' => '/\b(?:web ?sites?|web ?pages?|(?:web|site|search|organic|website)[- ]traffic|traffic|visitors?|page ?views?|sessions?|landing pages?|bounce rate|google analytics)\b/iu',
	);

	public static function boot(): void {
		add_filter( 'zdz_analytics_data_context', array( __CLASS__, 'data_context' ), 40, 4 );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_filter( 'zdz_identity_pack_consumers', array( __CLASS__, 'pack_consumer' ) );
	}

	/* ─────────────────────────── the question ─────────────────────────── */

	/** The question without what an app's card shared with it. */
	private static function question( string $message ): string {
		$a = ZANA_Markers::data_start();
		$b = ZANA_Markers::data_end();
		$q = (string) preg_replace( '/' . preg_quote( $a, '/' ) . '[\s\S]*?(?:' . preg_quote( $b, '/' ) . '|\z)/', ' ', $message );
		return mb_strlen( trim( $q ) ) <= 2000 ? trim( $q ) : '';
	}

	/** Which sources a question is about. */
	public static function about( string $q ): array {
		return array_values( array_filter( array_keys( self::WORDS ), static function ( $k ) use ( $q ) { return 1 === preg_match( self::WORDS[ $k ], $q ); } ) );
	}

	/**
	 * What a question needs: { feeds: [ ads, web ], spans: [ [ from, to, label ] ] }; no feeds when it is about something else,
	 * no spans when it names a time that was not understood. A short follow-up takes what it leaves out from the question before.
	 */
	public static function wanted( string $message, array $history, string $today ): array {
		$q     = self::question( $message );
		$feeds = self::about( $q );
		$spans = '' !== $q ? ZANA_Ledger_Answers::periods_named( $q ) : array();
		$asked = array_values( array_filter( $history, static function ( $h ) { return is_array( $h ) && 'user' === ( $h['role'] ?? '' ); } ) );
		if ( $asked && '' !== $q && str_word_count( $q ) <= self::FOLLOW_UP && ( ! $feeds || array() === $spans ) ) {
			foreach ( array_slice( array_reverse( $asked ), 0, 2 ) as $h ) {
				$before = self::question( (string) ( $h['content'] ?? '' ) );
				if ( ! $feeds && $spans && self::about( $before ) ) {
					$feeds = self::about( $before ); // "and in May?"
				} elseif ( $feeds && array() === $spans ) {
					$spans = ZANA_Ledger_Answers::periods_named( $before );
				}
				if ( $feeds && $spans ) {
					break;
				}
			}
		}
		if ( ! $feeds ) {
			return array( 'feeds' => array(), 'spans' => array() );
		}
		if ( array() === $spans ) {
			$to    = ( new DateTimeImmutable( $today . ' 12:00:00', new DateTimeZone( 'UTC' ) ) )->modify( '-1 day' );
			/* translators: %d: a number of days */
			$spans = array( array( $to->modify( '-' . ( self::DAYS - 1 ) . ' days' )->format( 'Y-m-d' ), $to->format( 'Y-m-d' ), sprintf( __( 'the last %d days', 'zorderz' ), self::DAYS ) ) );
		}
		$out = array();
		foreach ( array_slice( (array) $spans, 0, self::MAX_SPANS ) as $p ) {
			$from = substr( (string) ( $p[0] ?? '' ), 0, 10 );
			$to   = substr( (string) ( $p[1] ?? '' ), 0, 10 );
			$to   = '' === $to || $to > $today ? $today : $to;
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) && $from <= $to ) {
				$out[] = array( $from, $to, (string) ( $p[2] ?? '' ) );
			}
		}
		return array( 'feeds' => $feeds, 'spans' => $out );
	}

	/* ─────────────────────────── the block ─────────────────────────── */

	/** zdz_analytics_data_context: adds the figures of the sources that are connected or were read before. */
	public static function data_context( $data, $message = '', $user_id = 0, $context = array() ) {
		$data    = is_array( $data ) ? $data : array();
		$context = is_array( $context ) ? $context : array();
		if ( ! empty( $context['signals']['web'] ) ) {
			return $data; // the person asked for a search of the web
		}
		try {
			$want = self::wanted( (string) $message, (array) ( $context['history'] ?? array() ), ZANA_Feeds::today() );
			$has  = array_filter( $want['feeds'], static function ( $f ) { return '' !== ZANA_Feeds::state( $f )['through']; } );
			if ( ! $has || ! $want['spans'] ) {
				return $data;
			}
			$ctx = ZANA_Ledger_Access::context( (int) $user_id );
			if ( ! ZANA_Ledger_Access::may( $ctx, 'company' ) ) {
				return $data;
			}
			$out = array();
			foreach ( $want['spans'] as $p ) {
				$sales = self::by_source( $p, $ctx );
				foreach ( $has as $feed ) {
					$out[] = 'ads' === $feed ? self::ads_text( $p, $sales ) : self::web_text( $p, $sales );
				}
			}
			$text = implode( "\n\n", $out );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics: the advertising and website figures failed (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only
			return $data;
		}
		$data['text']             = trim( (string) ( $data['text'] ?? '' ) . "\n\n" . $text );
		$data['verified_figures'] = array_values( array_unique( array_merge( (array) ( $data['verified_figures'] ?? array() ), ZANA_Copy_First::figures_in( $text ), self::foreign_figures( $text ) ) ) );
		return $data;
	}

	/** Invoices of a span by lead source, as the ledger counts them: lower-case label => { n, value }; null when the two lists are empty or the copy cannot answer. */
	private static function by_source( array $p, array $ctx ): ?array {
		if ( ! self::ad_sources() && ! self::channel_sources() ) {
			return null;
		}
		$read = ZANA_Copy_First::read( 'invoices', $p, $ctx );
		if ( 'none' === $read['how'] ) {
			return null;
		}
		$out = array();
		foreach ( ZANA_Copy_First::invoices( $read['rows'], array(), ZANA_Feeds::today() )['groups']['source'] ?? array() as $label => $g ) {
			$k         = mb_strtolower( (string) $label );
			$out[ $k ] = array( 'n' => ( $out[ $k ]['n'] ?? 0 ) + (int) $g['n'], 'value' => ( $out[ $k ]['value'] ?? 0.0 ) + (float) $g['value'] );
		}
		return $out;
	}

	private static function count( $n, int $places = 0 ): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::number( $n, $places ) : number_format( (float) $n, $places );
	}

	/** A number of conversions: whole, or with one place when it is a share. */
	private static function some( float $n ): string {
		return self::count( $n, abs( $n - round( $n ) ) < 0.05 ? 0 : 1 );
	}

	/** An amount in the currency of the advertising account. */
	private static function amount( float $v, string $currency ): string {
		return self::own_currency( $currency ) ? (string) ZDZ_Business_Profile::money( $v ) : ZDZ_Business_Profile::sign_for( $currency ) . self::count( $v, 2 );
	}

	private static function own_currency( string $currency ): bool {
		return '' === $currency || strtoupper( (string) ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) ) === $currency;
	}

	private static function pct( $a, $b ): string {
		return $b > 0 ? self::count( 100 * $a / $b, 1 ) . '%' : 'n/a';
	}

	/** The head of a block, and what of the span was not read. */
	private static function head( string $feed, string $title, array $p, ?array $c ): array {
		$out = array( '=== ' . $title . ' · ' . ( '' !== $p[2] ? $p[2] . ' (' : '(' ) . $p[0] . ' to ' . $p[1] . ') ===' );
		if ( null === $c ) {
			$out[] = 'No figures for these days. ' . ZANA_Feeds::reach_words( $feed ) . ' Say so; do not estimate.';
		} elseif ( $c[0] > $p[0] || $c[1] < $p[1] ) {
			$out[] = 'These figures cover only ' . $c[0] . ' to ' . $c[1] . ' of that time' . ( $c[1] < $p[1] ? ' (they are read once a night, up to the day before)' : '' ) . '. Say so in the answer.';
		}
		return $out;
	}

	public static function ads_text( array $p, ?array $sales ): string {
		$c   = ZANA_Feeds::covered( 'ads', $p[0], $p[1] );
		$out = self::head( 'ads', 'ADVERTISING (the business\'s own advertising account)', $p, $c );
		if ( null === $c ) {
			return implode( "\n", $out );
		}
		$a     = ZANA_Feeds::ads( $c[0], $c[1] );
		$cur   = $a['currency'];
		$line  = static function ( array $r ) use ( $cur ): string {
			return 'spent ' . self::amount( $r['spent'], $cur ) . ', ' . self::count( $r['clicks'] ) . ' clicks, shown ' . self::count( $r['shown'] ) . ' times, ' . self::some( $r['conversions'] ) . ' conversions';
		};
		$out[] = 'Total: ' . $line( $a ) . '.';
		$out[] = 'Clicks for the times shown: ' . self::pct( $a['clicks'], $a['shown'] )
			. '. A click cost ' . ( $a['clicks'] > 0 ? self::amount( $a['spent'] / $a['clicks'], $cur ) : 'n/a' )
			. '. A conversion cost ' . ( $a['conversions'] > 0 ? self::amount( $a['spent'] / $a['conversions'], $cur ) : 'n/a' ) . '.';
		if ( $a['campaigns'] ) {
			$out[] = 'By campaign:';
			foreach ( array_slice( $a['campaigns'], 0, 15 ) as $r ) {
				$out[] = '  ' . $r['name'] . ': ' . $line( $r );
			}
			if ( count( $a['campaigns'] ) > 15 ) {
				$out[] = '  and ' . ( count( $a['campaigns'] ) - 15 ) . ' more campaigns';
			}
		}
		$out[] = 'A conversion is what the advertising account counts (a form sent, a call), credited to the day of the click. It is not a lead or a sale of this business\'s own records.';
		if ( null !== $sales && self::ad_sources() ) {
			$n = 0;
			$v = 0.0;
			foreach ( self::ad_sources() as $s ) {
				$g  = $sales[ mb_strtolower( $s ) ] ?? array( 'n' => 0, 'value' => 0.0 );
				$n += $g['n'];
				$v += $g['value'];
			}
			$out[] = 'Invoices dated ' . $p[0] . ' to ' . $p[1] . ' whose lead source advertising brings (' . implode( ', ', self::ad_sources() ) . '): ' . self::count( $n ) . ', ' . ZDZ_Business_Profile::money( $v ) . '.'
				. ( $a['spent'] > 0 && self::own_currency( $cur ) && $c === array( $p[0], $p[1] ) ? ' For each ' . ZDZ_Business_Profile::money( 1 ) . ' spent, ' . ZDZ_Business_Profile::money( $v / $a['spent'] ) . ' was invoiced.' : '' );
		}
		return implode( "\n", $out );
	}

	public static function web_text( array $p, ?array $sales ): string {
		$c   = ZANA_Feeds::covered( 'web', $p[0], $p[1] );
		$out = self::head( 'web', 'WEBSITE TRAFFIC (the business\'s own website statistics)', $p, $c );
		if ( null === $c ) {
			return implode( "\n", $out );
		}
		$w = ZANA_Feeds::web( $c[0], $c[1] );
		$a = $w['all'] + array( 'sessions' => 0, 'engaged' => 0, 'visitors' => 0, 'new_visitors' => 0, 'views' => 0, 'seconds' => 0, 'conversions' => 0.0 );
		$s = $a['sessions'];
		$out[] = 'Visits (sessions): ' . self::count( $s ) . '. Pages viewed: ' . self::count( $a['views'] ) . ', ' . ( $s > 0 ? self::count( $a['views'] / $s, 1 ) : 'n/a' ) . ' a visit. A visit lasted ' . ( $s > 0 ? self::count( round( $a['seconds'] / $s ) ) . ' seconds' : 'n/a' )
			. ' on average. Left at once (bounce rate): ' . self::pct( max( 0, $s - $a['engaged'] ), $s ) . '. Conversions: ' . self::some( $a['conversions'] ) . '.';
		$out[] = 'Visitors, day by day added up: ' . self::count( $a['visitors'] ) . ' (somebody who came on two days counts twice), new ones ' . self::count( $a['new_visitors'] ) . '.';
		$list = static function ( string $title, array $rows, string $what, int $top ) use ( &$out ): void {
			if ( $rows ) {
				$out[] = $title;
				foreach ( array_slice( $rows, 0, $top ) as $r ) {
					$out[] = '  ' . $r['name'] . ': ' . ( 'views' === $what ? self::count( $r['views'] ) . ' views, ' : '' ) . self::count( $r['sessions'] ) . ' visits, bounce rate ' . self::pct( max( 0, $r['sessions'] - $r['engaged'] ), $r['sessions'] ) . ( $r['conversions'] > 0 ? ', ' . self::some( $r['conversions'] ) . ' conversions' : '' );
				}
			}
		};
		$list( 'By channel (how they came):', $w['channel'], 'sessions', 15 );
		$list( 'By town of the visitor (the first ones):', $w['town'], 'sessions', 10 );
		$list( 'Pages (the most viewed ones):', $w['page'], 'views', 10 );
		if ( null !== $sales && self::channel_sources() ) {
			$rows = array();
			foreach ( self::channel_sources() as $channel => $source ) {
				foreach ( $w['channel'] as $r ) {
					if ( 0 === strcasecmp( $r['name'], $channel ) && isset( $sales[ mb_strtolower( $source ) ] ) ) {
						$g      = $sales[ mb_strtolower( $source ) ];
						$rows[] = '  ' . $r['name'] . ' (' . self::count( $r['sessions'] ) . ' visits), lead source "' . $source . '": ' . self::count( $g['n'] ) . ' invoices, ' . ZDZ_Business_Profile::money( $g['value'] );
					}
				}
			}
			if ( $rows ) {
				$out[] = 'Channels beside the invoices of the lead source the business matched them with (the same days, not the same people):';
				$out   = array_merge( $out, $rows );
			}
		}
		return implode( "\n", $out );
	}

	/** Amounts in the advertising account's own currency, when it is not the business's. */
	private static function foreign_figures( string $text ): array {
		$cur = ZANA_Feeds::state( 'ads' )['currency'];
		if ( self::own_currency( $cur ) || ! preg_match_all( '/' . preg_quote( ZDZ_Business_Profile::sign_for( $cur ), '/' ) . '\d[\d.,\'\x{2019}\x{00A0}]*/u', $text, $m ) ) {
			return array();
		}
		return array_map( static function ( $x ) { return rtrim( $x, ".,'\u{2019}\u{00A0}" ); }, $m[0] );
	}

	/* ─────────────────────────── the two lists ─────────────────────────── */

	/** One lead source a line; at most 40. */
	public static function clean_list( $v ): array {
		$v   = is_array( $v ) ? $v : preg_split( '/[\r\n]+/', is_string( $v ) ? $v : '' );
		$out = array();
		foreach ( $v as $x ) {
			$x = is_string( $x ) ? mb_substr( trim( sanitize_text_field( $x ) ), 0, 80 ) : '';
			if ( '' !== $x ) {
				$out[ mb_strtolower( $x ) ] = $x;
			}
		}
		return array_slice( array_values( $out ), 0, 40 );
	}

	/** The form's box: what clean_map() keeps of it, and a word about every line it does not. */
	public static function take_map( $v ): array {
		if ( is_string( $v ) ) {
			ZANA_Settings::say_left_out( self::CHANNEL_SOURCES, __( 'Website channels and lead sources', 'zorderz' ), $v, static function ( $line ) { return (bool) self::clean_map( $line ); } );
		}
		return self::clean_map( $v );
	}

	/** "Channel = lead source", one a line, or a map; at most 40. */
	public static function clean_map( $v ): array {
		if ( ! is_array( $v ) ) {
			$map = array();
			foreach ( preg_split( '/[\r\n]+/', is_string( $v ) ? $v : '' ) as $line ) {
				$two = explode( '=', $line, 2 );
				if ( 2 === count( $two ) ) {
					$map[ $two[0] ] = $two[1];
				}
			}
			$v = $map;
		}
		$out = array();
		foreach ( $v as $k => $x ) {
			$k = mb_substr( trim( sanitize_text_field( (string) $k ) ), 0, 80 );
			$x = is_string( $x ) ? mb_substr( trim( sanitize_text_field( $x ) ), 0, 80 ) : '';
			if ( '' !== $k && '' !== $x ) {
				$out[ $k ] = $x;
			}
		}
		return array_slice( $out, 0, 40, true );
	}

	public static function ad_sources(): array {
		return self::clean_list( get_option( self::AD_SOURCES, array() ) );
	}

	public static function channel_sources(): array {
		return self::clean_map( get_option( self::CHANNEL_SOURCES, array() ) );
	}

	public static function register(): void {
		register_setting( self::GROUP, self::AD_SOURCES, array( 'type' => 'array', 'default' => array(), 'sanitize_callback' => array( __CLASS__, 'clean_list' ) ) );
		register_setting( self::GROUP, self::CHANNEL_SOURCES, array( 'type' => 'array', 'default' => array(), 'sanitize_callback' => array( __CLASS__, 'take_map' ) ) );
	}

	/** On Zorderz → Chat: how the two sources stand, and the two lists. */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<h2 id="zana-feeds">' . esc_html__( 'Advertising and website traffic', 'zorderz' ) . '</h2><p style="max-width:900px">' . esc_html__( 'The chat can answer questions about what advertising cost and who visited the website, for people who see the company\'s figures. Both are off until they are connected on Zorderz → Credentials. They are read once a night.', 'zorderz' ) . '</p><ul class="ul-disc">';
		foreach ( ZANA_Feed_Link::services() as $svc => $def ) {
			$feed = 'advertising' === $svc ? 'ads' : 'web';
			$said = ZANA_Feed_Link::is_connected( $feed ) || '' !== ZANA_Feeds::state( $feed )['through'] ? ZANA_Feeds::reach_words( $feed ) . ( ZANA_Feed_Link::is_connected( $feed ) ? '' : ' ' . __( 'Not connected now.', 'zorderz' ) ) : __( 'Off.', 'zorderz' );
			echo '<li>' . esc_html( $def['label'] ) . ': ' . esc_html( $said ) . '</li>';
		}
		echo '</ul><form method="post" action="' . esc_url( admin_url( 'options.php' ) ) . '">';
		settings_fields( self::GROUP );
		$map = array();
		foreach ( self::channel_sources() as $k => $x ) {
			$map[] = $k . ' = ' . $x;
		}
		$row = static function ( string $label, string $name, string $value, string $sample, string $help ): void {
			echo '<tr><th scope="row"><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><textarea rows="3" cols="50" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" placeholder="' . esc_attr( $sample ) . '">' . esc_textarea( $value ) . '</textarea><p class="description">' . esc_html( $help ) . '</p></td></tr>';
		};
		echo '<table class="form-table" role="presentation">';
		$row( __( 'Lead sources that advertising brings', 'zorderz' ), self::AD_SOURCES, implode( "\n", self::ad_sources() ), __( 'Paid search', 'zorderz' ), __( 'One a line, as your invoices name them. The chat then sets what was invoiced for them beside what was spent. Empty: no such comparison.', 'zorderz' ) );
		$row( __( 'Website channels and lead sources', 'zorderz' ), self::CHANNEL_SOURCES, implode( "\n", $map ), 'Organic Search = Website', __( 'One a line: the channel as your website statistics name it = the lead source on your invoices. Empty: channels are shown by themselves.', 'zorderz' ) );
		echo '</table>';
		submit_button( __( 'Save these lists', 'zorderz' ), 'secondary' );
		echo '</form>';
	}

	/* ─────────────────────────── the identity pack ─────────────────────────── */

	public static function pack_consumer( $consumers ) {
		$consumers                        = is_array( $consumers ) ? $consumers : array();
		$consumers['advertising-figures'] = array(
			'label'    => __( 'Advertising and website traffic', 'zorderz' ),
			'files'    => array( 'mappings' ),
			'paths'    => array( 'mappings' => self::PACK ),
			'preview'  => array( __CLASS__, 'pack_preview' ),
			'apply'    => array( __CLASS__, 'pack_apply' ),
			'snapshot' => array( __CLASS__, 'pack_snapshot' ),
			'restore'  => array( __CLASS__, 'pack_restore' ),
		);
		return $consumers;
	}

	/** What a pack carries: path => { raw, value: as it would be kept }. Pure. */
	public static function pack_read( array $files ): array {
		$ad  = $files['mappings']['advertising'] ?? null;
		$out = array();
		foreach ( self::PACK as $path ) {
			$key = substr( $path, strlen( 'advertising.' ) );
			if ( is_array( $ad ) && array_key_exists( $key, $ad ) ) {
				$out[ $path ] = array( 'raw' => $ad[ $key ], 'value' => self::PACK[0] === $path ? self::clean_list( $ad[ $key ] ) : self::clean_map( is_array( $ad[ $key ] ) ? $ad[ $key ] : array() ) );
			}
		}
		return $out;
	}

	private static function in_words( array $v ): string {
		$out = array();
		foreach ( $v as $k => $x ) {
			$out[] = is_int( $k ) ? $x : $k . ' = ' . $x;
		}
		return implode( ', ', $out );
	}

	public static function pack_preview( array $files ): array {
		$rows = array();
		foreach ( self::pack_read( $files ) as $path => $r ) {
			$now    = self::PACK[0] === $path ? self::ad_sources() : self::channel_sources();
			$rows[] = ! $r['value'] && ! empty( $r['raw'] )
				? array( 'file' => 'mappings', 'path' => $path, 'kind' => 'refused', 'why' => __( 'nothing in it is a name of a lead source', 'zorderz' ) )
				: array( 'file' => 'mappings', 'path' => $path, 'from' => self::in_words( $now ), 'to' => self::in_words( $r['value'] ) );
		}
		return $rows;
	}

	public static function pack_apply( array $files, $slug = '' ): array {
		$ok = array_filter( self::pack_read( $files ), static function ( $r ) { return $r['value'] || empty( $r['raw'] ); } );
		if ( isset( $ok[ self::PACK[0] ] ) ) {
			update_option( self::AD_SOURCES, $ok[ self::PACK[0] ]['value'], false );
		}
		if ( isset( $ok[ self::PACK[1] ] ) ) {
			update_option( self::CHANNEL_SOURCES, $ok[ self::PACK[1] ]['value'], false );
		}
		/* translators: %d: how many lists */
		return $ok ? array( sprintf( _n( 'advertising: %d list set', 'advertising: %d lists set', count( $ok ), 'zorderz' ), count( $ok ) ) ) : array();
	}

	/** The two lists as they are (null: never set). */
	public static function pack_snapshot( array $files = array(), $slug = '' ) {
		return array( 'sources' => get_option( self::AD_SOURCES, null ), 'channels' => get_option( self::CHANNEL_SOURCES, null ) );
	}

	public static function pack_restore( $kept ): array {
		$kept = is_array( $kept ) ? $kept : array();
		isset( $kept['sources'] ) ? update_option( self::AD_SOURCES, $kept['sources'], false ) : delete_option( self::AD_SOURCES );
		isset( $kept['channels'] ) ? update_option( self::CHANNEL_SOURCES, $kept['channels'], false ) : delete_option( self::CHANNEL_SOURCES );
		return array();
	}
}
