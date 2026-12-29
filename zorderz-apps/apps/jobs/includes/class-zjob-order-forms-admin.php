<?php
/**
 * ZJOB_Order_Forms_Admin — the business's supplier order forms, in Settings → Zorderz Jobs.
 *
 * An administrator makes a form here, or changes one, field by field: its name and its supplier, which lines of an estimate
 * go on it, its own fields and where each one's value is from (ZJOB_Order_Fill), how a row is found in the price book's
 * costs (ZJOB_Order_Costs), and the supplier's own blank PDF and/or spreadsheet. Where each value goes on the paper is its
 * map (JSON, see ZJOB_Order_Paper); a whole form can be pasted as JSON too. Each blank is checked to be what it says it is,
 * kept in wp-content/uploads/zorderz-forms/ (never served directly) and pinned by its SHA-256 at upload, so a blank that
 * changes later is refused until it is uploaded again. Forms written by an Identity Pack (mappings file) appear here too;
 * their blanks are uploaded the same way.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Order_Forms_Admin {

	const CAP      = 'manage_options';
	const MAX_SIZE = 5242880; // 5 MB a blank

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'maybe_save' ) );
		add_action( 'zjob_settings_after', array( __CLASS__, 'render' ) );
		require_once __DIR__ . '/class-zjob-order-checks-admin.php';
		ZJOB_Order_Checks_Admin::init();
	}

	/* =====================================================================================================================
	 * A FORM FROM THE BOXES OF THE PAGE
	 * ===================================================================================================================== */

	/** "W = White" lines as [ value => what stands after it ]; a line without "=" is its own value and name. PURE. */
	public static function pairs( string $text ): array {
		$out = array();
		foreach ( (array) preg_split( '/\R/u', $text ) as $line ) {
			$p = array_map( 'trim', explode( '=', (string) $line, 2 ) );
			if ( '' !== $p[0] ) {
				$out[ $p[0] ] = $p[1] ?? $p[0];
			}
		}
		return $out;
	}

	/** The same the other way round, for the box. PURE. */
	public static function pairs_text( array $pairs ): string {
		$out = array();
		foreach ( $pairs as $k => $v ) {
			$v     = is_array( $v ) ? implode( ', ', $v ) : (string) $v;
			$out[] = $v === (string) $k ? $v : $k . ' = ' . $v;
		}
		return implode( "\n", $out );
	}

	/**
	 * The form the boxes describe, over the one that was kept (its paper and anything the page has no box for stay). Checked
	 * by ZJOB_Project_Orders::clean_form() like any other. PURE.
	 *
	 * @param array $in  the posted boxes, unslashed
	 * @param array $was the kept form
	 */
	public static function from_boxes( array $in, array $was ): array {
		$t    = static function ( string $k ) use ( $in ): string {
			return is_scalar( $in[ $k ] ?? '' ) ? trim( (string) ( $in[ $k ] ?? '' ) ) : '';
		};
		$form = $was;
		foreach ( array( 'label', 'short', 'supplier', 'email', 'email_file', 'family', 'max_units', 'max_parts' ) as $k ) {
			$form[ $k ] = $t( $k );
		}
		$form['max_notes'] = $t( 'max_notes' ); // empty: the usual length
		$form['all_lines'] = '' !== $t( 'all_lines' );
		$form['prefill']   = '' !== $t( 'prefill' );
		$form['takes']     = array( 'unnamed' => $t( 'unnamed' ), 'not' => array() );
		foreach ( array( 'words', 'named', 'which', 'others' ) as $k ) {
			$form['takes'][ $k ] = ZJOB_Order_Fill::words( $t( 'takes_' . $k ) );
		}
		foreach ( array( 'takes_not' => false, 'takes_not_unnamed' => true ) as $box => $unnamed ) {
			foreach ( self::pairs( $t( $box ) ) as $words => $why ) {
				$form['takes']['not'][] = array( 'words' => ZJOB_Order_Fill::words( (string) $words ), 'why' => $why === (string) $words ? '' : $why, 'unnamed' => $unnamed );
			}
		}
		$form['pair']  = array( 'words' => ZJOB_Order_Fill::words( $t( 'pair_words' ) ), 'except' => ZJOB_Order_Fill::words( $t( 'pair_except' ) ), 'field' => $t( 'pair_field' ), 'values' => array_values( array_filter( array_map( 'trim', explode( ',', $t( 'pair_values' ) ) ), 'strlen' ) ) );
		$form['sizes'] = array( 'unit' => $t( 'sizes_unit' ), 'as' => $t( 'sizes_as' ), 'nearest' => $t( 'sizes_nearest' ), 'turn_below' => $t( 'sizes_turn_below' ), 'stock' => array() );
		foreach ( self::pairs( $t( 'sizes_stock' ) ) as $k => $size ) {
			if ( preg_match( '/\A\s*(\d+(?:\.\d+)?)\s*x\s*(\d+(?:\.\d+)?)\s*\z/i', $size, $m ) ) {
				$form['sizes']['stock'][] = array( 'k' => (string) $k, 'w' => (float) $m[1], 'h' => (float) $m[2] );
			}
		}
		$form['cost'] = array( 'family' => $t( 'cost_family' ), 'description' => $t( 'cost_description' ), 'sub_description' => $t( 'cost_sub_description' ), 'dimensions' => $t( 'cost_dimensions' ), 'part_field' => $t( 'cost_part_field' ) );
		foreach ( array( 'unit_fields', 'part_fields' ) as $list ) {
			$form[ $list ] = array();
			foreach ( is_array( $in[ $list ] ?? null ) ? $in[ $list ] : array() as $f ) {
				$c = static function ( string $k ) use ( $f ): string {
					return is_array( $f ) && is_scalar( $f[ $k ] ?? '' ) ? trim( (string) ( $f[ $k ] ?? '' ) ) : '';
				};
				if ( '' === $c( 'k' ) ) {
					continue; // an emptied key takes the field away
				}
				$row = array( 'k' => $c( 'k' ), 'label' => $c( 'label' ), 'type' => $c( 'type' ), 'required' => '' !== $c( 'required' ), 'max' => (int) $c( 'max' ), 'hint' => $c( 'hint' ), 'options' => array(), 'from' => $c( 'from' ), 'words' => array(), 'not_beside' => ZJOB_Order_Fill::words( $c( 'not_beside' ) ), 'side_of' => $c( 'side_of' ) );
				foreach ( self::pairs( $c( 'options' ) ) as $v => $name ) {
					$row['options'][] = array( (string) $v, $name );
				}
				foreach ( self::pairs( $c( 'words' ) ) as $v => $words ) {
					$row['words'][ (string) $v ] = ZJOB_Order_Fill::words( $words );
				}
				$form[ $list ][] = $row;
			}
		}
		return $form;
	}

	/** Is this file a PDF? (Its first bytes, never its name.) PURE. */
	public static function looks_pdf( string $head ): bool {
		return 0 === strpos( $head, '%PDF-' );
	}

	/** Is this file a spreadsheet package (a zip with a workbook in it)? */
	public static function looks_xlsx( string $path ): bool {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return false;
		}
		$z = new ZipArchive();
		if ( true !== $z->open( $path ) ) {
			return false;
		}
		$ok = false !== $z->locateName( '[Content_Types].xml' ) && false !== $z->locateName( 'xl/workbook.xml' );
		$z->close();
		return $ok;
	}

	public static function maybe_save(): void {
		if ( empty( $_POST['zjob_forms_action'] ) ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Only an administrator can do that.', 'zorderz' ) );
		}
		check_admin_referer( 'zjob_order_forms' );
		$act   = sanitize_key( wp_unslash( $_POST['zjob_forms_action'] ) );
		$forms = get_option( ZJOB_Project_Orders::OPT_FORMS, array() );
		$forms = is_array( $forms ) ? $forms : array();

		if ( 'delete' === $act ) {
			$key = sanitize_key( wp_unslash( $_POST['zjob_form_key'] ?? '' ) );
			if ( isset( $forms[ $key ] ) ) {
				unset( $forms[ $key ] );
				update_option( ZJOB_Project_Orders::OPT_FORMS, $forms, false );
				add_settings_error( 'zjob', 'form_deleted', __( 'Form removed. Orders already made on it keep their record.', 'zorderz' ), 'updated' );
			}
			return;
		}
		if ( 'save' !== $act ) {
			return;
		}
		$key = sanitize_key( wp_unslash( $_POST['zjob_form_key'] ?? '' ) );
		if ( '' === $key || 'materials' === $key ) {
			add_settings_error( 'zjob', 'form_key', __( 'Give the form a short key (letters, digits, dashes), other than "materials".', 'zorderz' ) );
			return;
		}
		$was = isset( $forms[ $key ] ) && is_array( $forms[ $key ] ) ? $forms[ $key ] : null;
		$map = json_decode( wp_unslash( (string) ( $_POST['zjob_form_map'] ?? '' ) ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce and capability checked above; the administrator's JSON map is validated by ZJOB_Project_Orders::clean_form() here and on every read.
		if ( ! empty( $_POST['zjob_form'] ) && is_array( $_POST['zjob_form'] ) ) {
			$map = self::from_boxes( wp_unslash( $_POST['zjob_form'] ), (array) $was ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the same: each box is read as plain text and validated by ZJOB_Project_Orders::clean_form().
			$raw = trim( wp_unslash( (string) ( $_POST['zjob_form_paper'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, validated by ZJOB_Order_Paper::clean_paper() here and on every read.
			if ( '' !== $raw ) {
				$pmap = json_decode( $raw, true );
				if ( ! is_array( $pmap ) ) {
					add_settings_error( 'zjob', 'form_paper', __( 'Where things go on the paper is not valid JSON. The form was not saved.', 'zorderz' ) );
					return;
				}
				$map['paper'] = $pmap;
			}
		} elseif ( ! is_array( $map ) ) {
			$map = $was;
		}
		if ( ! is_array( $map ) ) {
			add_settings_error( 'zjob', 'form_map', __( 'The form map is not valid JSON.', 'zorderz' ) );
			return;
		}
		$paper = is_array( $map['paper'] ?? null ) ? $map['paper'] : array();
		foreach ( array( 'pdf', 'xlsx' ) as $kind ) {
			$f = $_FILES[ 'zjob_form_' . $kind ] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- checked below.
			if ( ! is_array( $f ) || empty( $f['tmp_name'] ) || UPLOAD_ERR_OK !== (int) ( $f['error'] ?? 1 ) ) {
				continue;
			}
			$tmp = (string) $f['tmp_name'];
			if ( ! is_uploaded_file( $tmp ) || filesize( $tmp ) > self::MAX_SIZE ) {
				add_settings_error( 'zjob', 'form_file', __( 'A blank was too large or did not arrive.', 'zorderz' ) );
				continue;
			}
			$head = (string) file_get_contents( $tmp, false, null, 0, 8 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( 'pdf' === $kind ? ! self::looks_pdf( $head ) : ! self::looks_xlsx( $tmp ) ) {
				add_settings_error( 'zjob', 'form_type', 'pdf' === $kind ? __( 'The PDF blank is not a PDF.', 'zorderz' ) : __( 'The spreadsheet blank is not an .xlsx file.', 'zorderz' ) );
				continue;
			}
			$dir = ZJOB_Order_Paper::ensure_site_dir();
			$sha = (string) hash_file( 'sha256', $tmp );
			$dst = $key . '-' . substr( $sha, 0, 12 ) . '.' . $kind;
			if ( '' === $dir || ! move_uploaded_file( $tmp, $dir . $dst ) ) { // sentinel:allow administrator upload of a supplier form blank: is_uploaded_file, size and magic checked, private directory
				add_settings_error( 'zjob', 'form_store', __( 'The blank could not be stored.', 'zorderz' ) );
				continue;
			}
			$paper[ $kind ]           = is_array( $paper[ $kind ] ?? null ) ? $paper[ $kind ] : array();
			$paper[ $kind ]['where']  = 'site';
			$paper[ $kind ]['file']   = $dst;
			$paper[ $kind ]['sha256'] = $sha;
		}
		if ( $paper ) {
			$map['paper'] = $paper;
		}
		if ( null === ZJOB_Project_Orders::clean_form( $map ) ) {
			add_settings_error( 'zjob', 'form_fields', __( 'The form needs at least one field people fill in (unit_fields, each with k and label).', 'zorderz' ) );
			return;
		}
		$forms[ $key ] = $map;
		update_option( ZJOB_Project_Orders::OPT_FORMS, $forms, false );
		ZJOB_Project_Orders::flush_memo();
		add_settings_error( 'zjob', 'form_saved', __( 'Form saved.', 'zorderz' ), 'updated' );
	}

	/** One form's paper in words: which blanks it has, and whether each still matches its pin. */
	public static function paper_words( ?array $paper ): string {
		if ( ! $paper ) {
			return __( 'no paper: a list on screen only', 'zorderz' );
		}
		$bits = array();
		foreach ( array( 'pdf' => 'PDF', 'xlsx' => 'Excel' ) as $kind => $label ) {
			if ( empty( $paper[ $kind ] ) ) {
				continue;
			}
			$bits[] = $label . ': ' . ( ZJOB_Order_Paper::blank_ok( $paper, $kind ) ? __( 'ready', 'zorderz' ) : __( 'blank missing or changed, upload it again', 'zorderz' ) );
		}
		return implode( ' · ', $bits );
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$stored = get_option( ZJOB_Project_Orders::OPT_FORMS, array() );
		$stored = is_array( $stored ) ? $stored : array();
		?>
		<h2 id="zjob-order-forms"><?php esc_html_e( 'Supplier order forms', 'zorderz' ); ?></h2>
		<p style="max-width:740px"><?php esc_html_e( 'A material order can be filled in from the estimate and printed on a supplier\'s own form: a filled PDF and/or the supplier\'s spreadsheet with the cells written in. The built-in "Materials list" takes every line and prints on a plain sample form.', 'zorderz' ); ?></p>
		<table class="widefat striped" style="max-width:900px">
			<thead><tr><th><?php esc_html_e( 'Key', 'zorderz' ); ?></th><th><?php esc_html_e( 'Form', 'zorderz' ); ?></th><th><?php esc_html_e( 'Paper', 'zorderz' ); ?></th><th></th></tr></thead>
			<tbody>
			<?php foreach ( ZJOB_Project_Orders::forms() as $k => $f ) : ?>
				<tr>
					<td><code><?php echo esc_html( $k ); ?></code></td>
					<td><?php echo esc_html( $f['label'] ); ?></td>
					<td><?php echo esc_html( self::paper_words( $f['paper'] ?? null ) ); ?></td>
					<td>
						<?php if ( isset( $stored[ $k ] ) ) : ?>
						<a href="<?php echo esc_url( add_query_arg( 'zjob_form', $k ) . '#zjob-form' ); ?>"><?php esc_html_e( 'Change', 'zorderz' ); ?></a>
						<form method="post" style="display:inline">
							<?php wp_nonce_field( 'zjob_order_forms' ); ?>
							<input type="hidden" name="zjob_form_key" value="<?php echo esc_attr( $k ); ?>">
							<button type="submit" class="button-link-delete" name="zjob_forms_action" value="delete"><?php esc_html_e( 'Remove', 'zorderz' ); ?></button>
						</form>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		$key  = isset( $_GET['zjob_form'] ) ? sanitize_key( wp_unslash( $_GET['zjob_form'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which form to show; nothing is changed by it.
		$form = isset( $stored[ $key ] ) && is_array( $stored[ $key ] ) ? ZJOB_Project_Orders::clean_form( $stored[ $key ] ) : null;
		self::render_form( $form ? $key : '', $form, $form && is_array( $stored[ $key ]['paper'] ?? null ) ? $stored[ $key ]['paper'] : array() );
		?>
		<details style="max-width:900px;margin:1em 0">
			<summary><?php esc_html_e( 'Paste a whole form instead (JSON)', 'zorderz' ); ?></summary>
			<form method="post" enctype="multipart/form-data">
				<?php wp_nonce_field( 'zjob_order_forms' ); ?>
				<table class="form-table" role="presentation">
					<tr><th scope="row"><label for="zjob_form_key"><?php esc_html_e( 'Key', 'zorderz' ); ?></label></th>
						<td><input id="zjob_form_key" name="zjob_form_key" type="text" class="regular-text" placeholder="supplier-a-lamps"></td></tr>
					<tr><th scope="row"><label for="zjob_form_map"><?php esc_html_e( 'Form (JSON)', 'zorderz' ); ?></label></th>
						<td><textarea id="zjob_form_map" name="zjob_form_map" rows="8" class="large-text code" placeholder='{"label":"Supplier A lamps","supplier":"supplier-a","unit_fields":[{"k":"item","label":"Item","required":true},{"k":"qty","label":"Qty","type":"number"}],"paper":{"name":"Supplier-A","pdf":{"w":612,"h":792,"layout":"rows","po":[400,30,570,46],"unit_rows":[[200,218]],"unit_cols":{"item":[36,300],"qty":[300,360]}}}}'></textarea>
						<p class="description"><?php esc_html_e( 'Leave empty to keep the stored form and only replace a blank.', 'zorderz' ); ?></p></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Blank PDF', 'zorderz' ); ?></th><td><input name="zjob_form_pdf" type="file" accept="application/pdf"></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Blank spreadsheet', 'zorderz' ); ?></th><td><input name="zjob_form_xlsx" type="file" accept=".xlsx"></td></tr>
				</table>
				<p><button type="submit" name="zjob_forms_action" value="save" class="button"><?php esc_html_e( 'Save form', 'zorderz' ); ?></button></p>
			</form>
		</details>
		<?php
	}

	/** One row of the page: a label, a box, and a sentence about it. */
	private static function row( string $name, string $label, string $value, string $about = '', string $kind = 'text', array $choices = array() ): void {
		$id = 'zjob_form_' . $name;
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		self::box( 'zjob_form[' . $name . ']', $id, $value, $kind, $choices );
		if ( '' !== $about ) {
			echo '<p class="description">' . esc_html( $about ) . '</p>';
		}
		echo '</td></tr>';
	}

	/** One box: text, number, area, tick, or a choice. */
	public static function box( string $name, string $id, string $value, string $kind = 'text', array $choices = array(), string $label = '' ): void {
		$at = ' name="' . esc_attr( $name ) . '"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . ( '' !== $label ? ' aria-label="' . esc_attr( $label ) . '"' : '' );
		if ( 'area' === $kind ) {
			echo '<textarea rows="3" class="large-text"' . $at . '>' . esc_textarea( $value ) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $at is escaped where it is made.
		} elseif ( 'tick' === $kind ) {
			echo '<input type="checkbox" value="1"' . $at . checked( '1', $value, false ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the same.
		} elseif ( 'choice' === $kind ) {
			echo '<select' . $at . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the same.
			foreach ( $choices as $v => $said ) {
				echo '<option value="' . esc_attr( (string) $v ) . '"' . selected( (string) $v, $value, false ) . '>' . esc_html( $said ) . '</option>';
			}
			echo '</select>';
		} else {
			echo '<input type="' . ( 'number' === $kind ? 'number' : 'text' ) . '"' . ( 'number' === $kind ? ' min="0" step="any" class="small-text"' : ' class="regular-text"' ) . $at . ' value="' . esc_attr( $value ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the same.
		}
	}

	/** Where a field's value may come from, in words. */
	public static function sources(): array {
		return array(
			''                   => __( 'as usual (item, qty, and size fill themselves)', 'zorderz' ),
			'none'               => __( 'nowhere: a person fills it in', 'zorderz' ),
			'name'               => __( 'the line\'s name', 'zorderz' ),
			'detail'             => __( 'the line\'s detail', 'zorderz' ),
			'quantity'           => __( 'the quantity', 'zorderz' ),
			'size'               => __( 'the whole size', 'zorderz' ),
			'width'              => __( 'the width', 'zorderz' ),
			'height'             => __( 'the height', 'zorderz' ),
			'stock_size'         => __( 'the smallest stock size that covers it', 'zorderz' ),
			'words'              => __( 'a word the line says (a color, a handle)', 'zorderz' ),
			'side'               => __( 'the side: kept by Estimates, else a word the line says', 'zorderz' ),
			'customer_last_name' => __( 'the customer\'s last name', 'zorderz' ),
			'project_code'       => __( 'the project code', 'zorderz' ),
		);
	}

	/** The page of one form, or of a new one. */
	private static function render_form( string $key, ?array $form, array $paper ): void {
		$f     = $form ? $form : array( 'label' => '', 'short' => '', 'supplier' => '', 'email' => '', 'email_file' => '', 'family' => '', 'all_lines' => false, 'unit_fields' => array(), 'part_fields' => array(), 'cost' => null ) + ZJOB_Order_Fill::clean_form_part( array() );
		$t     = (array) $f['takes'];
		$words = static function ( $list ): string {
			return implode( ', ', (array) $list );
		};
		$not = array( array(), array() );
		foreach ( (array) ( $t['not'] ?? array() ) as $n ) {
			$not[ empty( $n['unnamed'] ) ? 0 : 1 ][ $words( $n['words'] ) ] = $n['why'];
		}
		$stock = array();
		foreach ( (array) ( $f['sizes']['stock'] ?? array() ) as $s ) {
			$stock[ $s['k'] ] = $s['w'] . ' x ' . $s['h'];
		}
		$families = array( '' => __( 'none', 'zorderz' ) );
		foreach ( class_exists( 'ZDZ_Price_Book' ) ? (array) ( ZDZ_Price_Book::published()['families'] ?? array() ) : array() as $k => $fam ) {
			$families[ (string) $k ] = (string) ( $fam['label'] ?? $k );
		}
		foreach ( array( (string) $f['family'], (string) ( $f['cost']['family'] ?? '' ) ) as $k ) {
			$families += array( $k => $k );
		}
		?>
		<details id="zjob-form" style="max-width:1100px;margin:1em 0"<?php echo $form ? ' open' : ''; ?>>
		<summary><strong><?php echo esc_html( $form ? sprintf( /* translators: %s: an order form's name */ __( 'Change "%s"', 'zorderz' ), $f['label'] ) : __( 'Add a form', 'zorderz' ) ); ?></strong></summary>
		<form method="post" enctype="multipart/form-data" style="max-width:1100px">
			<?php wp_nonce_field( 'zjob_order_forms' ); ?>
			<h4><?php esc_html_e( 'The form', 'zorderz' ); ?></h4>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><label for="zjob_form_boxes_key"><?php esc_html_e( 'Key', 'zorderz' ); ?></label></th>
					<td><input id="zjob_form_boxes_key" name="zjob_form_key" type="text" class="regular-text" placeholder="supplier-a-lamps" value="<?php echo esc_attr( $key ); ?>" pattern="[A-Za-z0-9\-]+"<?php echo $form ? ' readonly' : ' required'; ?>>
					<p class="description"><?php esc_html_e( 'Letters, digits, and dashes. It cannot be changed later.', 'zorderz' ); ?></p></td></tr>
				<?php
				self::row( 'label', __( 'Name', 'zorderz' ), $f['label'] );
				self::row( 'short', __( 'Short name', 'zorderz' ), $f['short'], __( 'Used in notices and messages. Empty: the name.', 'zorderz' ) );
				self::row( 'supplier', __( 'Supplier', 'zorderz' ), $f['supplier'], __( 'A short word for the supplier, the same on each of its forms (letters, digits, dashes).', 'zorderz' ) );
				self::row( 'email', __( 'Supplier\'s email address', 'zorderz' ), $f['email'], __( 'Where "Email" on an order writes to. The email is only ever a draft in the person\'s own mailbox.', 'zorderz' ) );
				self::row( 'email_file', __( 'File on that email', 'zorderz' ), $f['email_file'], '', 'choice', array( '' => __( 'the spreadsheet where the form has one, else the PDF', 'zorderz' ), 'xlsx' => __( 'the spreadsheet', 'zorderz' ), 'pdf' => __( 'the PDF', 'zorderz' ) ) );
				self::row( 'max_units', __( 'Lines on one form', 'zorderz' ), $f['max_units'] ? (string) $f['max_units'] : '', __( 'How many lines one copy holds. Empty: 40.', 'zorderz' ), 'number' );
				self::row( 'max_parts', __( 'Parts on one form', 'zorderz' ), $f['max_parts'] ? (string) $f['max_parts'] : '', '', 'number' );
				self::row( 'max_notes', __( 'Characters in its notes', 'zorderz' ), ZJOB_Order_Fill::MAX_NOTES === $f['max_notes'] ? '' : (string) $f['max_notes'], __( 'Empty: 600. 0: the form has no place for notes.', 'zorderz' ), 'number' );
				?>
			</table>
			<h4><?php esc_html_e( 'Which lines of an estimate go on it', 'zorderz' ); ?></h4>
			<p class="description"><?php esc_html_e( 'Words are whole words or short phrases, with commas between them. What does not go on the form is shown with the reason when an order is started.', 'zorderz' ); ?></p>
			<table class="form-table" role="presentation">
				<?php
				self::row( 'prefill', __( 'Fill it from the estimate', 'zorderz' ), $f['prefill'] ? '1' : '', '', 'tick' );
				self::row( 'all_lines', __( 'Every line', 'zorderz' ), $f['all_lines'] ? '1' : '', __( 'Every line goes on it, whatever it is. Only where nothing below says which.', 'zorderz' ), 'tick' );
				self::row( 'family', __( 'Products of this price-book family', 'zorderz' ), $f['family'], '', 'choice', $families );
				self::row( 'takes_words', __( 'Product words', 'zorderz' ), $words( $t['words'] ?? array() ), __( 'A line has to say one of these to be a product of this form.', 'zorderz' ), 'area' );
				self::row( 'takes_named', __( 'The maker\'s words', 'zorderz' ), $words( $t['named'] ?? array() ), __( 'A product line that says one of these is surely this form\'s: the maker\'s name, its product names.', 'zorderz' ), 'area' );
				self::row( 'takes_which', __( 'Words for exactly this product', 'zorderz' ), $words( $t['which'] ?? array() ), __( 'Where the maker has several: a line that says none of these is put on the list of things to check.', 'zorderz' ), 'area' );
				self::row( 'takes_others', __( 'Other makers\' words', 'zorderz' ), $words( $t['others'] ?? array() ), __( 'A line that says one of these is not this form\'s. One that names both makers is put on the list of things to check.', 'zorderz' ), 'area' );
				self::row( 'takes_not', __( 'Other work', 'zorderz' ), self::pairs_text( $not[0] ), __( 'One a line: words = the reason to show. "repair, service = A repair, not a new lamp."', 'zorderz' ), 'area' );
				self::row( 'takes_not_unnamed', __( 'Other work, unless the line names the maker', 'zorderz' ), self::pairs_text( $not[1] ), __( 'The same, for words that say something else once the maker is named: "garden = Not a lamp of this form."', 'zorderz' ), 'area' );
				self::row( 'unnamed', __( 'A product line that names no maker', 'zorderz' ), (string) ( $t['unnamed'] ?? 'check' ), '', 'choice', array( 'check' => __( 'goes on the form, to be checked', 'zorderz' ), 'leave' => __( 'is left out', 'zorderz' ) ) );
				self::row( 'pair_words', __( 'Words for a pair', 'zorderz' ), $words( $f['pair']['words'] ?? array() ), __( 'A line that says one of these is two units, such as a banner in two halves: two lines on the form, each half as wide.', 'zorderz' ) );
				self::row( 'pair_except', __( 'Not a pair', 'zorderz' ), $words( $f['pair']['except'] ?? array() ), __( 'Phrases that say one of those words and mean something else: "double check".', 'zorderz' ) );
				self::row( 'pair_field', __( 'The field that tells the two apart', 'zorderz' ), (string) ( $f['pair']['field'] ?? '' ), __( 'Its key, such as side.', 'zorderz' ) );
				self::row( 'pair_values', __( 'Its two values', 'zorderz' ), $words( $f['pair']['values'] ?? array() ), __( 'With a comma between them: L, R', 'zorderz' ) );
				?>
			</table>
			<h4><?php esc_html_e( 'How the supplier writes a size', 'zorderz' ); ?></h4>
			<table class="form-table" role="presentation">
				<?php
				self::row( 'sizes_unit', __( 'Unit', 'zorderz' ), (string) ( $f['sizes']['unit'] ?? '' ), '', 'choice', array( '' => __( 'the business\'s own', 'zorderz' ), 'in' => __( 'inches', 'zorderz' ), 'cm' => __( 'centimeters', 'zorderz' ), 'mm' => __( 'millimeters', 'zorderz' ) ) );
				self::row( 'sizes_as', __( 'Written as', 'zorderz' ), (string) ( $f['sizes']['as'] ?? 'decimal' ), '', 'choice', array( 'decimal' => '80.5', 'fraction' => '80 1/2' ) );
				self::row( 'sizes_nearest', __( 'Fractions to the nearest', 'zorderz' ), (string) ( $f['sizes']['nearest'] ?? 16 ), '', 'choice', array( 2 => '1/2', 4 => '1/4', 8 => '1/8', 16 => '1/16', 32 => '1/32' ) );
				self::row( 'sizes_turn_below', __( 'Taller than wide up to', 'zorderz' ), ! empty( $f['sizes']['turn_below'] ) ? (string) $f['sizes']['turn_below'] : '', __( 'A size written the other way round (wider than high, and at most this high) is turned. Empty: never.', 'zorderz' ), 'number' );
				self::row( 'sizes_stock', __( 'Sizes held in stock', 'zorderz' ), self::pairs_text( $stock ), __( 'One a line, for a supplier that sells fixed sizes: the value of the choice = width x height. "S = 12 x 24"', 'zorderz' ), 'area' );
				?>
			</table>
			<?php
			self::render_fields( 'unit_fields', __( 'Its lines', 'zorderz' ), $f['unit_fields'], true );
			self::render_fields( 'part_fields', __( 'Its parts (where the form has a list of parts)', 'zorderz' ), $f['part_fields'], false );
			?>
			<h4><?php esc_html_e( 'What the supplier charges', 'zorderz' ); ?></h4>
			<p class="description"><?php esc_html_e( 'Shown on an order, from the price book\'s costs, to those who may see costs. A line is looked up like a line of an estimate; {key} stands for one of the form\'s fields. Empty: its name, its other words, and its size.', 'zorderz' ); ?></p>
			<table class="form-table" role="presentation">
				<?php
				self::row( 'cost_family', __( 'Price-book family', 'zorderz' ), (string) ( $f['cost']['family'] ?? '' ), '', 'choice', $families );
				self::row( 'cost_description', __( 'A line\'s name', 'zorderz' ), (string) ( $f['cost']['description'] ?? '' ), __( 'For example: {type} lamp', 'zorderz' ) );
				self::row( 'cost_sub_description', __( 'A line\'s detail', 'zorderz' ), (string) ( $f['cost']['sub_description'] ?? '' ) );
				self::row( 'cost_dimensions', __( 'A line\'s size', 'zorderz' ), (string) ( $f['cost']['dimensions'] ?? '' ), __( 'For example: {width} x {height}', 'zorderz' ) );
				self::row( 'cost_part_field', __( 'The field with a part\'s code', 'zorderz' ), (string) ( $f['cost']['part_field'] ?? '' ), __( 'Its key. Empty: code.', 'zorderz' ) );
				?>
			</table>
			<h4><?php esc_html_e( 'The supplier\'s paper', 'zorderz' ); ?></h4>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><?php esc_html_e( 'Blank PDF', 'zorderz' ); ?></th><td><input name="zjob_form_pdf" type="file" accept="application/pdf"></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Blank spreadsheet', 'zorderz' ); ?></th><td><input name="zjob_form_xlsx" type="file" accept=".xlsx"></td></tr>
				<tr><th scope="row"><label for="zjob_form_paper"><?php esc_html_e( 'Where things go on it (JSON)', 'zorderz' ); ?></label></th>
					<td><textarea id="zjob_form_paper" name="zjob_form_paper" rows="6" class="large-text code"><?php echo esc_textarea( $paper ? (string) wp_json_encode( $paper, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '' ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Boxes are [left, top, right, bottom] in points from the top-left of the page; cells are like "B12". Without it the order is a list on the screen only.', 'zorderz' ); ?></p></td></tr>
			</table>
			<p><button type="submit" name="zjob_forms_action" value="save" class="button button-primary"><?php esc_html_e( 'Save form', 'zorderz' ); ?></button></p>
		</form>
		</details>
		<?php
	}

	/** The fields people fill in, one block each, with room for two more. */
	private static function render_fields( string $list, string $title, array $fields, bool $fill ): void {
		$types = array( 'text' => __( 'text', 'zorderz' ), 'number' => __( 'a number', 'zorderz' ), 'choice' => __( 'a choice', 'zorderz' ) );
		echo '<h4>' . esc_html( $title ) . '</h4><p class="description">' . esc_html__( 'Empty a field\'s key to take it away.', 'zorderz' ) . '</p>';
		foreach ( array_merge( $fields, array( array(), array() ) ) as $i => $fd ) {
			$n    = 'zjob_form[' . $list . '][' . $i . ']';
			$opts = array();
			foreach ( (array) ( $fd['options'] ?? array() ) as $o ) {
				$opts[ (string) $o[0] ] = (string) $o[1];
			}
			$cells = array(
				array( 'k', __( 'Key', 'zorderz' ), (string) ( $fd['k'] ?? '' ), 'text', array() ),
				array( 'label', __( 'Name', 'zorderz' ), (string) ( $fd['label'] ?? '' ), 'text', array() ),
				array( 'type', __( 'Kind', 'zorderz' ), (string) ( $fd['type'] ?? 'text' ), 'choice', $types ),
				array( 'required', __( 'Has to be filled in', 'zorderz' ), empty( $fd['required'] ) ? '' : '1', 'tick', array() ),
				array( 'max', __( 'Longest text', 'zorderz' ), empty( $fd['max'] ) ? '' : (string) $fd['max'], 'number', array() ),
				array( 'hint', __( 'Hint', 'zorderz' ), (string) ( $fd['hint'] ?? '' ), 'text', array() ),
				array( 'options', __( 'Choices, one a line: what goes on the form = its name', 'zorderz' ), self::pairs_text( $opts ), 'area', array() ),
			);
			if ( $fill ) {
				$cells[] = array( 'from', __( 'Its value comes from', 'zorderz' ), (string) ( $fd['from'] ?? '' ), 'choice', self::sources() );
				$cells[] = array( 'words', __( 'Words, one a line: what goes on the form = the words that mean it', 'zorderz' ), self::pairs_text( (array) ( $fd['words'] ?? array() ) ), 'area', array() );
				$cells[] = array( 'not_beside', __( 'Do not read the words before these', 'zorderz' ), implode( ', ', (array) ( $fd['not_beside'] ?? array() ) ), 'text', array() );
				$cells[] = array( 'side_of', __( 'Which side Estimates keeps', 'zorderz' ), (string) ( $fd['side_of'] ?? 'part' ), 'choice', array( 'part' => __( 'the part\'s own', 'zorderz' ), 'opposite' => __( 'the one opposite', 'zorderz' ) ) );
			}
			echo '<details' . ( $fd ? '' : ' class="zjob-form-new"' ) . ' style="margin:.5em 0;padding:.5em;border:1px solid #c3c4c7"><summary>' . esc_html( $fd ? $fd['label'] . ' (' . $fd['k'] . ')' : __( 'Add a field', 'zorderz' ) ) . '</summary><table class="form-table" role="presentation">';
			foreach ( $cells as $c ) {
				echo '<tr><th scope="row">' . esc_html( $c[1] ) . '</th><td>';
				self::box( $n . '[' . $c[0] . ']', '', $c[2], $c[3], $c[4], $c[1] );
				echo '</td></tr>';
			}
			echo '</table></details>';
		}
	}
}
