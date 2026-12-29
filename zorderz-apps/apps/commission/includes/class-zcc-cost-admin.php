<?php
/**
 * ZCC_Cost_Admin: the "Costs" tab of the Commission settings.
 *
 * Every catalog item with what it costs the business, by its kind of goods, those without a cost too; a form for one item; the
 * whole book out and in as a CSV file, with what would change shown before anything is; and the history of the costs.
 *
 * Costs are for administrators who may see them (ZCC_Visibility::may_see_costs(): never in Privacy View, on the shared device,
 * or while an administrator looks at the app as somebody else). The reading and the writing are ZCC_Cost_Book's.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Cost_Admin {

	/** What a file would change, kept for the person who sent it until they say yes: transient name + user id. */
	const WAITS     = 'zcc_cost_file_';
	const WAITS_FOR = 900;   // seconds

	/** What was typed when it could not be saved, for the next page only: costs do not go into an address. Name + user id. */
	const TYPED = 'zcc_cost_typed_';

	/** What a saved cost changes, for the next page only: amounts do not go into an address either. Name + user id. */
	const EFFECT = 'zcc_cost_effect_';

	const SAID_MAX = 20;

	public static function init(): void {
		foreach ( [ 'save', 'remove', 'move', 'export', 'file', 'file_yes' ] as $do ) {
			add_action( 'admin_post_zcc_cost_' . $do, [ __CLASS__, 'do_' . $do ] );
		}
	}

	private static function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) || ! ZCC_Visibility::may_see_costs( get_current_user_id() ) || ! check_admin_referer( $action ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), '', [ 'response' => 403 ] );
		}
	}

	private static function url( array $args = [] ): string {
		return add_query_arg( $args + [ 'page' => ZCC_Admin::PAGE, 'tab' => 'costs' ], admin_url( 'options-general.php' ) );
	}

	private static function back( array $args ): void {
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	private static function field( string $k ): string {
		return isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the nonce before any field is read
	}

	/* ── what the forms do ── */

	public static function do_save(): void {
		self::guard( 'zcc_cost_save' );
		$id  = self::field( 'item_id' );
		$in  = [ 'off' => '1' !== self::field( 'in_use' ), 'cost' => self::field( 'formula' === self::field( 'kind' ) ? 'factor' : 'cost' ) ];
		foreach ( [ 'kind', 'percent', 'formula', 'w', 'h', 'source', 'from' ] as $k ) {
			$in[ $k ] = self::field( $k );
		}
		$item = ZCC_Cost_Book::id( $id );
		$open = '' !== $item ? ZCC_Cost_Effect::open_lines( $item ) : [ 'months' => [], 'more' => false ];
		$was  = ZCC_Cost_Effect::sums( $item, $open );
		$res  = ZCC_Cost_Book::save( $id, $in, get_current_user_id() );
		if ( $res['ok'] ) {
			set_transient( self::EFFECT . get_current_user_id(), ZCC_Cost_Effect::words( $open, $was, ZCC_Cost_Effect::sums( $item, $open ) ), 60 );
			self::back( [ 'zcc_msg' => __( 'Cost saved.', 'zorderz' ) ] );
		}
		set_transient( self::TYPED . get_current_user_id(), $in, 60 );
		self::back( [ 'zcc_msg' => $res['error'] . ' ' . __( 'Nothing was saved.', 'zorderz' ), 'item' => ZCC_Cost_Book::id( $id ) ] );
	}

	public static function do_remove(): void {
		self::guard( 'zcc_cost_remove' );
		$res = ZCC_Cost_Book::remove( self::field( 'item_id' ), get_current_user_id() );
		self::back( [ 'zcc_msg' => $res['ok'] ? __( 'The cost was taken out.', 'zorderz' ) : $res['error'] ] );
	}

	public static function do_move(): void {
		self::guard( 'zcc_cost_move' );
		$n = ZCC_Cost_Book::move_catalog_costs( get_current_user_id() );
		/* translators: %d: number of items. */
		self::back( [ 'zcc_msg' => sprintf( __( 'Items moved into the cost book: %d.', 'zorderz' ), $n ) ] );
	}

	public static function do_export(): void {
		self::guard( 'zcc_cost_export' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="costs-' . current_time( 'Y-m-d' ) . '.csv"' );
		echo ZCC_Cost_File::csv(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a CSV download, not a page: ZDZ_Csv quotes every cell and defuses formulas
		exit;
	}

	public static function do_file(): void {
		self::guard( 'zcc_cost_file' );
		$f    = $_FILES['costs'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- only its path and error are read, and the path is checked with is_uploaded_file(); guard() checked the nonce
		$path = is_array( $f ) && is_string( $f['tmp_name'] ?? null ) && UPLOAD_ERR_OK === (int) ( $f['error'] ?? 1 ) ? $f['tmp_name'] : '';
		if ( '' === $path || ! is_uploaded_file( $path ) || (int) filesize( $path ) > ZCC_Cost_File::MAX_BYTES ) {
			self::back( [ 'zcc_msg' => __( 'No file arrived, or it is larger than 1 MB. Choose a CSV file and try again.', 'zorderz' ) ] );
		}
		$read = ZCC_Cost_File::read( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the upload just checked, on this server
		set_transient( self::WAITS . get_current_user_id(), $read, self::WAITS_FOR );
		self::back( [ 'file' => 1 ] );
	}

	public static function do_file_yes(): void {
		self::guard( 'zcc_cost_file_yes' );
		$key  = self::WAITS . get_current_user_id();
		$read = get_transient( $key );
		delete_transient( $key );   // a second press finds nothing left to do
		if ( ! is_array( $read ) || empty( $read['changes'] ) ) {
			self::back( [ 'zcc_msg' => __( 'The file is no longer here. Choose it again.', 'zorderz' ) ] );
		}
		$changes = array_filter( $read['changes'], static function ( $id ) { return is_array( zcc_item_get( (string) $id ) ); }, ARRAY_FILTER_USE_KEY );
		/* translators: %d: how many costs */
		self::back( [ 'zcc_msg' => sprintf( __( 'Costs taken over from the file: %d.', 'zorderz' ), ZCC_Cost_Book::write( $changes, get_current_user_id(), 'file' ) ) ] );
	}

	/* ── the tab ── */

	/** The caller has checked who is looking (ZCC_Admin::render()). */
	public static function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the address chooses what is shown; nothing is changed by it
		$item = isset( $_GET['item'] ) ? ZCC_Cost_Book::id( sanitize_text_field( wp_unslash( (string) $_GET['item'] ) ) ) : '';
		$file = isset( $_GET['file'] );
		$bare = isset( $_GET['show'] ) && 'none' === $_GET['show'];
		// phpcs:enable
		$public = ZCC_Cost_Book::catalog_costs();
		$effect = get_transient( self::EFFECT . get_current_user_id() );
		if ( is_string( $effect ) && '' !== $effect ) {
			delete_transient( self::EFFECT . get_current_user_id() );
			echo '<div class="notice notice-info inline"><p>' . esc_html( $effect ) . '</p></div>';
		}
		?>
		<h2><?php esc_html_e( 'Costs', 'zorderz' ); ?></h2>
		<p class="description"><?php esc_html_e( 'What each item of your catalog costs you. Commission on what is left after costs goes by it. A change counts for every month that is not locked, or from the month you name for it. Only administrators can read this.', 'zorderz' ); ?></p>
		<?php if ( $public ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php
				/* translators: %d: number of catalog items. */
				printf( esc_html__( 'Catalog items that keep a cost in their attributes, which every signed-in person can read: %d. Move them here:', 'zorderz' ), count( $public ) );
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="zcc_cost_move"><?php wp_nonce_field( 'zcc_cost_move' ); ?><p><button class="button"><?php esc_html_e( 'Move costs into the cost book', 'zorderz' ); ?></button></p></form></div>
		<?php endif; ?>
		<?php
		if ( $file ) {
			self::render_file();
		}
		if ( '' !== $item ) {
			$typed = get_transient( self::TYPED . get_current_user_id() );
			delete_transient( self::TYPED . get_current_user_id() );
			self::render_form( $item, is_array( $typed ) ? $typed : null );
		}
		self::render_list( $bare );
		self::render_files_form();
		self::render_history();
	}

	private static function name( string $id ): string {
		$item = zcc_item_get( $id );
		return is_array( $item ) && '' !== (string) ( $item['display_name'] ?? '' ) ? (string) $item['display_name'] : $id;
	}

	private static function person( int $uid ): string {
		$u = $uid > 0 ? get_userdata( $uid ) : false;
		return $u ? (string) $u->display_name : '';
	}

	/** The items by their kind of goods, with their cost; then what the book has for items that are gone. */
	private static function render_list( bool $bare ): void {
		$items   = class_exists( 'ZDZ_Item_Engine' ) ? (array) ZDZ_Item_Engine::all() : [];
		$entries = ZCC_Cost_Book::entries();
		$groups  = [];
		$without = 0;
		foreach ( $items as $id => $it ) {
			$e    = ZCC_Cost_Book::takes_cost( $it ) ? ZCC_Cost_Book::cost_attrs( (string) $id, $it ) : null;
			$none = null !== $e && '' === ZCC_Cost_Book::kind_of( $e );
			$without += $none ? 1 : 0;
			if ( $none || ! $bare ) {
				$groups[ (string) $it['subtype'] ][ (string) $id ] = [ $it, $e ];
			}
		}
		uksort( $groups, static function ( $a, $b ) { return ( '' === (string) $a ) <=> ( '' === (string) $b ) ?: strcasecmp( ZCC_Classifier::kind_name( (string) $a ), ZCC_Classifier::kind_name( (string) $b ) ); } );
		if ( ! $items ) {
			echo '<p><em>' . esc_html__( 'The catalog is empty. Add your items under Zorderz → Item Engine first, or bring them with an Identity Pack.', 'zorderz' ) . '</em></p>';
		} else {
			echo '<p>';
			if ( $bare ) {
				echo '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Show every item', 'zorderz' ) . '</a>';
			} elseif ( $without ) {
				/* translators: %d: a number of items */
				echo '<a href="' . esc_url( self::url( [ 'show' => 'none' ] ) ) . '">' . esc_html( sprintf( __( 'Items without a cost: %d', 'zorderz' ), $without ) ) . '</a>. ' . esc_html__( 'Their lines earn commission on the whole price.', 'zorderz' );
			} else {
				esc_html_e( 'Every item has a cost.', 'zorderz' );
			}
			echo '</p>';
		}
		foreach ( $groups as $kind => $rows ) {
			uasort( $rows, static function ( $a, $b ) { return strcasecmp( (string) $a[0]['display_name'], (string) $b[0]['display_name'] ); } );
			echo '<h3>' . esc_html( '' === $kind ? __( 'No kind', 'zorderz' ) : ZCC_Classifier::kind_name( (string) $kind ) ) . '</h3>';
			self::table_head( [ __( 'Item', 'zorderz' ), __( 'Cost', 'zorderz' ), __( 'Source', 'zorderz' ), __( 'Changed', 'zorderz' ), '' ], 'zcc-costs' );
			foreach ( $rows as $id => list( $it, $e ) ) {
				self::row( $id, (string) $it['display_name'], $e, isset( $entries[ $id ] ) ? $entries[ $id ] : null );
			}
			echo '</tbody></table>';
		}
		$gone = array_diff_key( $entries, $items );
		if ( $gone && ! $bare ) {
			echo '<h3>' . esc_html__( 'For items that are not in the catalog, or not in use', 'zorderz' ) . '</h3>';
			self::table_head( [ __( 'Item', 'zorderz' ), __( 'Cost', 'zorderz' ), __( 'Source', 'zorderz' ), __( 'Changed', 'zorderz' ), '' ], 'zcc-costs' );
			foreach ( $gone as $id => $e ) {
				self::row( (string) $id, self::name( (string) $id ), (array) $e, (array) $e, true );
			}
			echo '</tbody></table>';
		}
	}

	private static function table_head( array $heads, string $class = '' ): void {
		echo '<table class="widefat striped zcc-table ' . esc_attr( $class ) . '"><thead><tr>';
		foreach ( $heads as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
	}

	/** One item: $e is the cost that counts (null: it takes none), $own the book's entry, which knows who wrote it. */
	private static function row( string $id, string $name, ?array $e, ?array $own, bool $gone = false ): void {
		echo '<tr><td data-label="' . esc_attr__( 'Item', 'zorderz' ) . '"><strong>' . esc_html( '' !== $name ? $name : $id ) . '</strong><br><small>' . esc_html( $id ) . '</small></td>';
		echo '<td data-label="' . esc_attr__( 'Cost', 'zorderz' ) . '">' . esc_html( null === $e ? __( 'takes none: not commissionable', 'zorderz' ) : ZCC_Cost_Book::words( $e ) );
		if ( null !== $e && null === $own && '' !== ZCC_Cost_Book::kind_of( $e ) ) {
			echo '<br><small>' . esc_html__( 'in the catalog, where everybody can read it', 'zorderz' ) . '</small>';
		}
		echo '</td><td data-label="' . esc_attr__( 'Source', 'zorderz' ) . '">' . esc_html( (string) ( $e['source'] ?? '' ) ) . '</td>';
		$at = (int) ( $own['at'] ?? 0 );
		echo '<td data-label="' . esc_attr__( 'Changed', 'zorderz' ) . '">' . esc_html( $at > 0 ? trim( wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $at ) . ' · ' . self::person( (int) ( $own['by'] ?? 0 ) ), ' ·' ) : '' ) . '</td><td>';
		if ( null !== $e && ! $gone ) {
			echo '<a class="button button-small" href="' . esc_url( self::url( [ 'item' => $id ] ) . '#zcc-cost-form' ) . '">' . esc_html( '' === ZCC_Cost_Book::kind_of( $e ) ? __( 'Set a cost', 'zorderz' ) : __( 'Change', 'zorderz' ) ) . '</a>';
		}
		if ( $gone ) {
			self::remove_button( $id );
		}
		echo '</td></tr>';
	}

	private static function remove_button( string $id ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="zcc_cost_remove"><input type="hidden" name="item_id" value="' . esc_attr( $id ) . '">';
		wp_nonce_field( 'zcc_cost_remove' );
		echo '<button class="button button-small">' . esc_html__( 'Take out', 'zorderz' ) . '</button></form>';
	}

	/** The form for one item, with what it costs now, or with what was typed when that could not be saved. */
	private static function render_form( string $id, ?array $typed ): void {
		$item = zcc_item_get( $id );
		if ( ! is_array( $item ) || ! ZCC_Cost_Book::takes_cost( $item ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( is_array( $item ) ? __( 'Lines of this item are booked without a cost, so it takes no cost here.', 'zorderz' ) : __( 'There is no catalog item with that id.', 'zorderz' ) ) . '</p></div>';
			return;
		}
		$e    = ZCC_Cost_Book::cost_attrs( $id, $item );
		$kind = ZCC_Cost_Book::kind_of( $e );
		$n    = static function ( string $k ) use ( $e ): string { return isset( $e[ $k ] ) ? (string) (float) $e[ $k ] : ''; };
		$now  = [
			'kind'    => '' !== $kind ? $kind : 'each',
			'cost'    => 'each' === $kind ? $n( 'cost' ) : '',
			'factor'  => 'formula' === $kind ? $n( 'cost' ) : '',
			'percent' => 'percent' === $kind ? ( isset( $e['cost_percent'] ) ? $n( 'cost_percent' ) : $n( 'cost' ) ) : '',
			'formula' => (string) ( $e['cost_formula'] ?? '' ),
			'w'       => $n( 'cost_width_in' ),
			'h'       => $n( 'cost_height_in' ),
			'source'  => (string) ( $e['source'] ?? '' ),
			// Once commissions were worked out, a cost begins with this month unless somebody says otherwise: what people have seen stays.
			'from'    => ZCC_Ledger::has_months_before( (string) current_time( 'Y-m' ) ) ? (string) current_time( 'Y-m' ) : '',
			'off'     => ! empty( $e['off'] ),
		];
		if ( $typed ) {
			$say = static function ( string $k ) use ( $typed ): string { return is_scalar( $typed[ $k ] ?? null ) ? (string) $typed[ $k ] : ''; };
			$now = [ 'off' => ! empty( $typed['off'] ), 'factor' => 'formula' === $say( 'kind' ) ? $say( 'cost' ) : '', 'cost' => 'formula' === $say( 'kind' ) ? '' : $say( 'cost' ) ];
			foreach ( [ 'kind', 'percent', 'formula', 'w', 'h', 'source', 'from' ] as $k ) {
				$now[ $k ] = $say( $k );
			}
		}
		$sign  = ZDZ_Business_Profile::sign();
		$box   = static function ( string $name, string $value, string $label, string $attrs = 'min="0"' ): void {
			echo '<input type="number" step="any" ' . $attrs . ' name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" aria-label="' . esc_attr( $label ) . '" class="small-text" style="width:8em">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attrs is a fixed text of this method
		};
		$radio = static function ( string $value, string $label ) use ( $now ): void {
			echo '<label><input type="radio" name="kind" value="' . esc_attr( $value ) . '"' . checked( $now['kind'], $value, false ) . '> <strong>' . esc_html( $label ) . '</strong></label><br>';
		};
		?>
		<div class="card zcc-card" id="zcc-cost-form">
		<h3><?php
			/* translators: %s: an item */
			echo esc_html( sprintf( __( 'What does "%s" cost you?', 'zorderz' ), (string) $item['display_name'] ) );
		?></h3>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="zcc_cost_save"><input type="hidden" name="item_id" value="<?php echo esc_attr( $id ); ?>"><?php wp_nonce_field( 'zcc_cost_save' ); ?>
			<p><?php $radio( 'each', __( 'The same for each piece', 'zorderz' ) ); ?>
				<?php $box( 'cost', $now['cost'], __( 'Cost each', 'zorderz' ) ); ?> <?php echo esc_html( $sign ); ?>
			</p>
			<p><?php $radio( 'percent', __( 'A share of what is billed', 'zorderz' ) ); ?>
				<?php $box( 'percent', $now['percent'], __( 'Share in percent', 'zorderz' ), 'min="0" max="100"' ); ?> %
			</p>
			<p><?php $radio( 'formula', __( 'By a formula, for goods that cost by their size', 'zorderz' ) ); ?>
				<input type="text" name="formula" class="regular-text" style="max-width:100%" value="<?php echo esc_attr( $now['formula'] ); ?>" placeholder="width_in * height_in * cost" aria-label="<?php esc_attr_e( 'Formula', 'zorderz' ); ?>">
				<br><label class="zcc-below"><?php esc_html_e( 'with cost =', 'zorderz' ); ?> <?php $box( 'factor', $now['factor'], __( 'The number that "cost" stands for', 'zorderz' ) ); ?></label>
				<br><small><?php esc_html_e( 'It gives the cost of one piece. It can use width_in and height_in (inches), quantity, and cost. The size is read from the invoice line.', 'zorderz' ); ?></small>
				<br><span class="zcc-below"><?php esc_html_e( 'Usual size, for a line that says none:', 'zorderz' ); ?>
				<?php $box( 'w', $now['w'], __( 'Width in inches', 'zorderz' ) ); ?> x <?php $box( 'h', $now['h'], __( 'Height in inches', 'zorderz' ) ); ?> <?php esc_html_e( 'inches', 'zorderz' ); ?></span>
				<br><small><?php esc_html_e( 'Without a usual size no cost is taken off such a line, and the invoice is listed for a person to look at.', 'zorderz' ); ?></small>
			</p>
			<p><label><?php esc_html_e( 'Source, if you like: whose price list, and of when', 'zorderz' ); ?><br>
				<input type="text" name="source" class="regular-text" style="max-width:100%" maxlength="<?php echo (int) ZCC_Cost_Book::MAX_SOURCE; ?>" value="<?php echo esc_attr( $now['source'] ); ?>"></label></p>
			<p><label><?php esc_html_e( 'It counts from', 'zorderz' ); ?> <input type="month" name="from" value="<?php echo esc_attr( $now['from'] ); ?>" placeholder="2027-01" pattern="\d{4}-\d{2}"></label>
				<br><small><?php esc_html_e( 'For invoices paid in this month and later. The months before it keep the cost they had. Empty: for every month that is not locked.', 'zorderz' ); ?></small></p>
			<p><label><input type="checkbox" name="in_use" value="1"<?php checked( ! $now['off'] ); ?>> <?php esc_html_e( 'In use', 'zorderz' ); ?></label>
				<br><small><?php esc_html_e( 'Switched off, no line is charged this cost, and its lines are listed for a person to look at.', 'zorderz' ); ?></small></p>
			<p><button class="button button-primary"><?php esc_html_e( 'Save cost', 'zorderz' ); ?></button> <a class="button" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Cancel', 'zorderz' ); ?></a></p>
		</form>
		<?php
		if ( isset( ZCC_Cost_Book::entries()[ $id ] ) ) {
			self::remove_button( $id );
		}
		$open = ZCC_Cost_Effect::open_lines( $id )['months'];
		if ( $open ) {
			$first = ZCC_Month_Lock::month_name( (string) array_key_first( $open ) );
			$last  = ZCC_Month_Lock::month_name( (string) array_key_last( $open ) );
			$many  = array_sum( array_column( $open, 'invoices' ) );
			echo '<p class="description">' . esc_html( $first === $last
				/* translators: 1: how many invoices, 2: a month */
				? sprintf( __( 'On invoices of %2$s, which is not locked: %1$d. After saving you see what changes there.', 'zorderz' ), $many, $first )
				/* translators: 1: how many invoices, 2: the first month, 3: the last month */
				: sprintf( __( 'On invoices of months that are not locked: %1$d, from %2$s to %3$s. After saving you see what changes there.', 'zorderz' ), $many, $first, $last ) ) . '</p>';
		}
		self::changes( ZCC_Cost_Log::recent( $id, 10 ), __( 'What it cost before', 'zorderz' ) );
		echo '</div>';
	}

	private static function render_files_form(): void {
		?>
		<h3><?php esc_html_e( 'The whole cost book as a file', 'zorderz' ); ?></h3>
		<p class="description"><?php esc_html_e( 'Download it, fill it in with a spreadsheet, and bring it back. You see what would change before anything does. An item the file leaves out, or leaves without a cost, stays as it is.', 'zorderz' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="zcc_cost_export"><?php wp_nonce_field( 'zcc_cost_export' ); ?>
			<p><button class="button"><?php esc_html_e( 'Download as CSV', 'zorderz' ); ?></button></p></form>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="zcc_cost_file"><?php wp_nonce_field( 'zcc_cost_file' ); ?>
			<p><label><?php esc_html_e( 'CSV file', 'zorderz' ); ?> <input type="file" name="costs" accept=".csv,text/csv" required style="max-width:100%"></label> <button class="button"><?php esc_html_e( 'Show what would change', 'zorderz' ); ?></button></p></form>
		<?php
	}

	/** What the file that was just sent would change. */
	private static function render_file(): void {
		$read = get_transient( self::WAITS . get_current_user_id() );
		if ( ! is_array( $read ) ) {
			return;
		}
		echo '<div class="card zcc-card"><h3>' . esc_html__( 'What the file would change', 'zorderz' ) . '</h3>';
		if ( $read['errors'] ) {
			echo '<p>' . esc_html__( 'These rows cannot be used, and change nothing:', 'zorderz' ) . '</p><ul class="ul-disc">';
			foreach ( array_slice( $read['errors'], 0, self::SAID_MAX ) as $why ) {
				echo '<li>' . esc_html( (string) $why ) . '</li>';
			}
			if ( count( $read['errors'] ) > self::SAID_MAX ) {
				/* translators: %d: how many more rows */
				echo '<li>' . esc_html( sprintf( __( 'and %d more', 'zorderz' ), count( $read['errors'] ) - self::SAID_MAX ) ) . '</li>';
			}
			echo '</ul>';
		}
		if ( ! $read['changes'] ) {
			echo '<p>' . esc_html__( 'Nothing would change.', 'zorderz' ) . '</p></div>';
			return;
		}
		self::table_head( [ __( 'Item', 'zorderz' ), __( 'Now', 'zorderz' ), __( 'From the file', 'zorderz' ) ] );
		foreach ( $read['changes'] as $id => $e ) {
			$item = zcc_item_get( (string) $id );
			echo '<tr><td data-label="' . esc_attr__( 'Item', 'zorderz' ) . '"><strong>' . esc_html( self::name( (string) $id ) ) . '</strong></td>'
				. '<td data-label="' . esc_attr__( 'Now', 'zorderz' ) . '">' . esc_html( ZCC_Cost_Book::words( ZCC_Cost_Book::cost_attrs( (string) $id, (array) $item ) ) ) . '</td>'
				. '<td data-label="' . esc_attr__( 'From the file', 'zorderz' ) . '">' . esc_html( ZCC_Cost_Book::words( $e ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		/* translators: 1: how many rows say what is there already, 2: how many rows have no cost */
		echo '<p class="description">' . esc_html( sprintf( __( 'Rows that say what is there already: %1$d. Rows without a cost, left as they are: %2$d.', 'zorderz' ), (int) $read['same'], (int) $read['empty'] ) ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="zcc_cost_file_yes">';
		wp_nonce_field( 'zcc_cost_file_yes' );
		/* translators: %d: how many costs */
		echo '<p><button class="button button-primary">' . esc_html( sprintf( __( 'Use the costs of the file (%d)', 'zorderz' ), count( $read['changes'] ) ) ) . '</button> <a class="button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Cancel', 'zorderz' ) . '</a></p></form></div>';
	}

	private static function render_history(): void {
		echo '<h3>' . esc_html__( 'History', 'zorderz' ) . '</h3>';
		self::changes( ZCC_Cost_Log::recent(), '' );
	}

	/** Changes of costs as a table; null could not be read. */
	private static function changes( ?array $rows, string $head ): void {
		if ( '' !== $head ) {
			if ( ! $rows ) {
				return;
			}
			echo '<h4>' . esc_html( $head ) . '</h4>';
		}
		if ( ! $rows ) {
			echo '<p><em>' . esc_html( null === $rows ? __( 'The history could not be read. Reload the page.', 'zorderz' ) : __( 'No cost was changed yet.', 'zorderz' ) ) . '</em></p>';
			return;
		}
		self::table_head( [ __( 'When', 'zorderz' ), __( 'Item', 'zorderz' ), __( 'Before', 'zorderz' ), __( 'After', 'zorderz' ), __( 'By', 'zorderz' ) ] );
		foreach ( $rows as $r ) {
			echo '<tr>';
			foreach ( [
				[ __( 'When', 'zorderz' ), (string) wp_date( trim( get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ) ), $r['at'] ) ],
				[ __( 'Item', 'zorderz' ), self::name( $r['item_id'] ) ],
				[ __( 'Before', 'zorderz' ), ZCC_Cost_Book::words( $r['was'] ) ],
				[ __( 'After', 'zorderz' ), ZCC_Cost_Book::words( $r['now'] ) ],
				[ __( 'By', 'zorderz' ), trim( self::person( $r['by'] ) . ', ' . ZCC_Cost_Log::how_text( $r['how'] ), ', ' ) ],
			] as list( $label, $cell ) ) {
				echo '<td data-label="' . esc_attr( $label ) . '">' . esc_html( $cell ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}
}
