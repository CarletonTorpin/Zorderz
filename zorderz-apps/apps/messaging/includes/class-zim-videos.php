<?php
/**
 * ZIM_Videos: which video sites may play inside a message, and what a video or a set of shared photos is called where a
 * message is read as plain text.
 *
 * A pasted player becomes a [zdz-video] token before the sanitizer runs (ZIM_Messages::extract_video_embeds()), and the
 * page builds the player again from the token. Neither side ever takes an address from the message: this list says which
 * addresses count as a player and how a video's id looks there, and the page's script (VIDEO_SITES in widget.js) holds
 * the one address it builds each player at. A site stands in both lists or in neither, so nothing typed on a settings
 * page can make the app show a page of any other address.
 *
 * Which of them play here is the business's choice: Messaging, Channels in WordPress, or mappings.yml
 * messaging.video_hosts in an Identity Pack. Vimeo alone until somebody chooses.
 *
 * @package Zorderz
 */

defined( 'ABSPATH' ) || exit;

final class ZIM_Videos {

	/** The video sites this business lets play in a message: a list of keys of SITES. */
	const OPT = 'zim_video_hosts';

	/**
	 * The sites that were checked. `hosts`: where their own share code puts the player (compared whole); `path`: where the
	 * video's id stands in that address; `hash`: the query field with the key of an unlisted video, '' for none.
	 */
	const SITES = array(
		'vimeo'   => array(
			'label' => 'Vimeo',
			'hosts' => array( 'player.vimeo.com' ),
			'path'  => '#\A/video/(\d{1,20})(?=/|\z)#',
			'hash'  => 'h',
		),
		'youtube' => array(
			'label' => 'YouTube',
			'hosts' => array( 'www.youtube.com', 'youtube.com', 'www.youtube-nocookie.com' ),
			'path'  => '#\A/embed/([A-Za-z0-9_-]{11})(?=/|\z)#',
			'hash'  => '',
		),
	);

	/** What plays where nobody has chosen. */
	const USUAL = array( 'vimeo' );

	/** The sites that play in this business's messages, in the order of SITES. An empty list is a choice too. */
	public static function chosen(): array {
		$own = function_exists( 'get_option' ) ? get_option( self::OPT, null ) : null;
		return array_values( array_intersect( array_keys( self::SITES ), is_array( $own ) ? $own : self::USUAL ) );
	}

	/** Every host whose player is read from a pasted message. `zim_video_embed_hosts` can add one for a Vimeo player under another name. */
	public static function hosts(): array {
		$hosts = array();
		foreach ( self::chosen() as $k ) {
			$hosts = array_merge( $hosts, self::SITES[ $k ]['hosts'] );
		}
		$out = array();
		foreach ( (array) apply_filters( 'zim_video_embed_hosts', $hosts ) as $h ) {
			$h = is_scalar( $h ) ? strtolower( trim( (string) $h ) ) : '';
			if ( '' !== $h ) {
				$out[] = $h;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The video an <iframe>'s address plays, or null for anything that is not a player on one of $hosts. The host is
	 * compared whole on the parsed address, so "player.vimeo.com.example.com" and "example.com/player.vimeo.com" are nobody.
	 *
	 * @return array{site:string,id:string,hash:string}|null
	 */
	public static function read( string $src, array $hosts ): ?array {
		$u = wp_parse_url( $src );
		if ( ! is_array( $u ) || 'https' !== strtolower( (string) ( $u['scheme'] ?? '' ) ) ) {
			return null;
		}
		$host = strtolower( (string) ( $u['host'] ?? '' ) );
		if ( ! in_array( $host, $hosts, true ) ) {
			return null;
		}
		$site = 'vimeo';   // a host that only the filter knows has a Vimeo player
		foreach ( self::SITES as $k => $s ) {
			if ( in_array( $host, $s['hosts'], true ) ) {
				$site = $k;
			}
		}
		$s = self::SITES[ $site ];
		if ( ! preg_match( $s['path'], (string) ( $u['path'] ?? '' ), $m ) ) {
			return null;
		}
		$q = array();
		parse_str( (string) ( $u['query'] ?? '' ), $q );
		$hash = '' !== $s['hash'] && is_string( $q[ $s['hash'] ] ?? null ) && preg_match( '/\A[0-9A-Za-z]+\z/', $q[ $s['hash'] ] ) ? $q[ $s['hash'] ] : '';
		return array( 'site' => $site, 'id' => $m[1], 'hash' => $hash );
	}

	/* ------------------------------------------------------------- as plain text */

	/**
	 * A message's text with each video and each set of shared photos in words, for a place that shows text and no
	 * players: the email about a new message. Anything else stays as it is.
	 */
	public static function in_words( string $text ): string {
		$text = (string) preg_replace_callback( '/\[zdz-video\]([0-9a-fA-F]*)\[\/zdz-video\]/', static function ( $m ) {
			$data  = 0 === strlen( $m[1] ) % 2 ? json_decode( (string) hex2bin( $m[1] ), true ) : null;
			$names = array();
			foreach ( is_array( $data ) && is_array( $data['c'] ?? null ) ? $data['c'] : array() as $c ) {
				$name = is_array( $c ) && is_scalar( $c[1] ?? null ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $c[1] ) ) : '';
				if ( '' !== $name ) {
					$names[] = $name;
				}
			}
			if ( ! $names ) {
				return __( '[Video. Open Messages to watch it.]', 'zorderz' );
			}
			/* translators: 1: how many chapters, 2: their names, with commas between */
			return sprintf( _n( '[Video with %1$d chapter: %2$s. Open Messages to watch it.]', '[Video with %1$d chapters: %2$s. Open Messages to watch it.]', count( $names ), 'zorderz' ), count( $names ), implode( ', ', $names ) );
		}, $text );
		return (string) preg_replace( '/\[ZDZ-MEDIA-SHARE-[a-f0-9]{16,64}\]/i', __( '[Photos or videos were shared with you. Open Messages to see them.]', 'zorderz' ), $text );
	}

	/* ------------------------------------------------------------- choosing them */

	/** The form on the Messaging page in WordPress. The page has checked who is asking. */
	public static function render_choice(): void {
		$on = self::chosen();
		?>
		<div class="card" style="max-width:none;margin:1em 0;padding:.5em 1em;">
			<h2 style="margin-top:.6em;"><?php esc_html_e( 'Videos in messages', 'zorderz' ); ?></h2>
			<p style="max-width:60em;"><?php esc_html_e( 'When somebody pastes the share code of a video ("Embed" on the video\'s own page), the video plays in the message. Choose which video sites may do that. The person who presses play is seen by that site, as on any page with its player. A video from a site that is not chosen shows as a link.', 'zorderz' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="zim_admin_video_hosts">
				<?php wp_nonce_field( 'zim_admin_video_hosts', '_zim_nonce' ); ?>
				<?php foreach ( self::SITES as $k => $s ) : ?>
					<label style="display:inline-block;margin:0 1.5em .8em 0;"><input type="checkbox" name="video_hosts[]" value="<?php echo esc_attr( $k ); ?>" <?php checked( in_array( $k, $on, true ) ); ?>> <?php echo esc_html( $s['label'] ); ?></label>
				<?php endforeach; ?>
				<p><?php submit_button( __( 'Save', 'zorderz' ), 'secondary', 'submit', false ); ?></p>
			</form>
		</div>
		<?php
	}

	/** Keeps the choice: known sites only, in the order of SITES. */
	public static function choose( array $keys ): void {
		update_option( self::OPT, array_values( array_intersect( array_keys( self::SITES ), $keys ) ) );
	}

	/**
	 * mappings.yml messaging.video_hosts: a list of site names ("vimeo", "youtube"). An empty list lets none play.
	 */
	public static function plan( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'messaging.video_hosts';
		$raw  = $data[ $path ] ?? null;
		if ( ! is_array( $raw ) ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => 'Give a list of video sites (known: ' . implode( ', ', array_keys( self::SITES ) ) . ').' );
			return $plan;
		}
		$ok = array();
		foreach ( $raw as $i => $v ) {
			$k = is_string( $v ) ? strtolower( trim( $v ) ) : '';
			if ( isset( self::SITES[ $k ] ) ) {
				$ok[] = $k;
			} else {
				$plan['refused'][] = array( 'path' => $path . '.' . $i, 'why' => 'Not a video site this app has a player for (known: ' . implode( ', ', array_keys( self::SITES ) ) . ').' );
			}
		}
		if ( $ok || ! $raw ) {
			ZDZ_Identity_Pack::plan_option( $plan, $path, self::OPT, array_values( array_intersect( array_keys( self::SITES ), $ok ) ) );
		}
		return $plan;
	}
}
