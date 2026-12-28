<?php
/**
 * ZEST_Sale_Paper - the business's own blank sale form (a PDF with boxes to fill), and which fact goes in which box.
 *
 *   blank     an administrator chooses the PDF on Zorderz -> Settings ("Your paper sale form") and says for each of its boxes
 *             what goes in it; an identity pack can name one by its address (document-conventions.yml `estimate.sale_form`).
 *             A second one, with the same boxes, is for a buyer of 65 or older, where the law asks that question
 *   kept      in wp-content/uploads/zorderz-forms/, never served directly, and pinned by its SHA-256: a blank that is not the
 *             one its boxes were chosen on is not filled
 *   filled    the server decides every word (words()), the browser puts them in the boxes (assets/js/sale-form.js). The filled
 *             form is printed or saved there and never sent anywhere
 *
 * Every line of the estimate has to be on the form, or the price would say more than the lines do: tax, a discount, and
 * whatever else is in the total stand as rows of their own unless the form has a box for them, and when there are more rows
 * than the form has, the last one says how many more there are, what they come to, and where they are listed.
 *
 * Option zest_sale_form: { file | blank_url, name, sha256, fields: { box: fact }, older: { file | blank_url, name, sha256 } }.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Sale_Paper {

	const DIR   = 'zorderz-forms';
	const MOST  = 5242880;   // 5 MB a blank
	const BOXES = 400;       // boxes of one form that can be given something
	const ROWS  = 40;        // rows of items a form can have
	const NONCE = 'zest_sale_paper';

	public static function init(): void {
		add_action( 'wp_ajax_zest_sale_paper', array( __CLASS__, 'ajax_save' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'rows' ), 12 );   // under what an estimate needs
	}

	/* ------------------------------------------------------------------ what is kept */

	private static function blank( $v ): ?array {
		if ( ! is_array( $v ) || ! preg_match( '/^[0-9a-f]{64}$/', (string) ( $v['sha256'] ?? '' ) ) ) {
			return null;
		}
		$file = (string) ( $v['file'] ?? '' );
		$url  = (string) ( $v['blank_url'] ?? '' );
		$out  = array( 'name' => (string) ( $v['name'] ?? '' ), 'sha256' => (string) $v['sha256'] );
		if ( preg_match( '/^sale-form-[a-z0-9]{8,40}\.pdf$/', $file ) ) {
			return $out + array( 'file' => $file );
		}
		return preg_match( '#^https://#', $url ) ? $out + array( 'blank_url' => $url ) : null;
	}

	/** The form as its option, or a pack, has it: { file | blank_url, name, sha256, fields, older }, or null. */
	public static function clean( $v ): ?array {
		$own = self::blank( $v );
		if ( null === $own || ! is_array( $v['fields'] ?? null ) ) {
			return null;
		}
		$fields = array();
		foreach ( $v['fields'] as $box => $fact ) {
			if ( is_scalar( $fact ) && '' !== trim( (string) $box ) && self::is_fact( (string) $fact ) && count( $fields ) < self::BOXES ) {
				$fields[ (string) $box ] = (string) $fact;
			}
		}
		return $own + array( 'fields' => $fields, 'older' => self::blank( $v['older'] ?? null ) );
	}

	/** The one for this buyer: the form with its blank, or null when the business has none for them. */
	public static function for_buyer( ?array $form, bool $older ): ?array {
		if ( null === $form || ! $older ) {
			return $form;
		}
		return $form['older'] ? array_diff_key( $form, array( 'file' => 1, 'blank_url' => 1, 'name' => 1, 'sha256' => 1 ) ) + $form['older'] : null;
	}

	/** The facts a box can hold, with their names for the settings page. */
	public static function facts(): array {
		return array(
			'prepared'    => __( 'Customer\'s name', 'zorderz' ),
			'phone'       => __( 'Customer\'s phone', 'zorderz' ),
			'email'       => __( 'Customer\'s email', 'zorderz' ),
			'street'      => __( 'Address: street', 'zorderz' ),
			'city'        => __( 'Address: city', 'zorderz' ),
			'state'       => __( 'Address: state', 'zorderz' ),
			'zip'         => __( 'Address: ZIP', 'zorderz' ),
			'country'     => __( 'Address: country', 'zorderz' ),
			'salesperson' => __( 'Salesperson\'s name', 'zorderz' ),
			'number'      => __( 'Estimate number', 'zorderz' ),
			'signing'     => __( 'Signing day', 'zorderz' ),
			'cancel_by'   => __( 'Last day to cancel (where your law pack sets one)', 'zorderz' ),
			'lines'       => __( 'The lines before tax', 'zorderz' ),
			'tax'         => __( 'Tax', 'zorderz' ),
			'discount'    => __( 'Discount', 'zorderz' ),
			'contract'    => __( 'Contract price', 'zorderz' ),
			'down'        => __( 'Down payment', 'zorderz' ),
			'final'       => __( 'Final payment', 'zorderz' ),
		);
	}

	public static function is_fact( string $fact ): bool {
		return isset( self::facts()[ $fact ] ) || ( preg_match( '/^items\.(\d{1,2})\.(what|notes|qty|price)$/', $fact, $m ) && (int) $m[1] < self::ROWS );
	}

	/* ------------------------------------------------------------------ what goes in the boxes */

	/**
	 * The words for the form's boxes: { fields: { box: text }, notes: what was left for the pen, and why }.
	 *
	 * @param array $facts ZEST_Sale_Form::facts(), with cancel_by where there is one
	 */
	public static function words( array $facts, array $form ): array {
		$want = array_map( 'strval', (array) $form['fields'] );
		$left = array();
		$rows = 0;
		$own  = false;   // has the form a box for a line's description?
		foreach ( $want as $fact ) {
			if ( preg_match( '/^items\.(\d+)\.(\w+)$/', $fact, $m ) ) {
				$rows = 'what' === $m[2] ? max( $rows, (int) $m[1] + 1 ) : $rows;
				$own  = $own || 'notes' === $m[2];
			}
		}
		$money = static function ( int $cents ): string {
			return $cents < 0 ? '(' . ZEST_Sale_Form::money( -$cents ) . ')' : ZEST_Sale_Form::money( $cents );
		};
		$items = array();
		foreach ( (array) ( $facts['items'] ?? array() ) as $it ) {
			$say     = (string) $it['what'];
			$more    = (string) $it['notes'];
			$items[] = array(
				'what'  => $own || '' === $more ? $say : ( '' === $say ? $more : $say . ' - ' . $more ),
				'notes' => $more,
				'qty'   => (string) $it['qty'],
				'price' => (string) $it['price'],
				'cents' => (int) ( $it['cents'] ?? 0 ),
			);
		}
		if ( $rows > 0 ) {
			foreach ( array( 'tax' => __( 'Tax', 'zorderz' ), 'discount' => __( 'Discount', 'zorderz' ), 'adjust' => __( 'Adjustment', 'zorderz' ) ) as $k => $name ) {
				$c = (int) ( $facts[ $k . '_cents' ] ?? 0 );
				$c = 'discount' === $k ? -$c : $c;
				if ( 0 !== $c && ! in_array( $k, $want, true ) ) {
					$items[] = array( 'what' => $name, 'notes' => '', 'qty' => '', 'price' => $money( $c ), 'cents' => $c );
				}
			}
			if ( count( $items ) > $rows ) {
				$rest    = array_slice( $items, $rows - 1 );
				$items   = array_slice( $items, 0, $rows - 1 );
				$items[] = array(
					/* translators: 1: how many lines, 2: an estimate's number */
					'what'  => sprintf( __( 'And %1$d more: see estimate #%2$s', 'zorderz' ), count( $rest ), (string) ( $facts['number'] ?? '' ) ),
					'notes' => '',
					'qty'   => '',
					'price' => $money( array_sum( array_column( $rest, 'cents' ) ) ),
				);
				$left[] = __( 'The form has fewer rows than the estimate has lines, so its last row points to the estimate. Print the estimate too and give it with the form.', 'zorderz' );
			}
		}
		$day   = static function ( string $ymd ): string {
			return ZEST_Sale_Form::valid_date( $ymd ) ? (string) wp_date( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format() : 'n/j/Y', (int) strtotime( $ymd . ' 12:00:00 UTC' ), new DateTimeZone( 'UTC' ) ) : '';
		};
		$whole = array(
			'signing'   => $day( (string) ( $facts['signing'] ?? '' ) ),
			'cancel_by' => $day( (string) ( $facts['cancel_by'] ?? '' ) ),
			'lines'     => '' !== (string) ( $facts['contract'] ?? '' ) ? $money( (int) ( $facts['lines_cents'] ?? 0 ) ) : '',
			'tax'       => (int) ( $facts['tax_cents'] ?? 0 ) > 0 ? $money( (int) $facts['tax_cents'] ) : '',
			'discount'  => (int) ( $facts['discount_cents'] ?? 0 ) > 0 ? $money( - (int) $facts['discount_cents'] ) : '',
		);
		$out   = array();
		$pen   = array();
		foreach ( $want as $box => $fact ) {
			$v = preg_match( '/^items\.(\d+)\.(what|notes|qty|price)$/', $fact, $m ) ? (string) ( $items[ (int) $m[1] ][ $m[2] ] ?? '' )
				: (string) ( $whole[ $fact ] ?? ( is_scalar( $facts[ $fact ] ?? null ) ? $facts[ $fact ] : '' ) );
			if ( '' === $v ) {
				continue;
			}
			if ( ZEST_Sale_Form::printable( $v ) ) {
				$out[ (string) $box ] = $v;
			} else {
				$pen[] = self::facts()[ $fact ] ?? __( 'a line of the estimate', 'zorderz' );
			}
		}
		if ( $pen ) {
			/* translators: %s: names of boxes, with commas between them */
			$left[] = sprintf( __( 'The form\'s letters cannot print these, so write them by hand: %s.', 'zorderz' ), implode( ', ', array_unique( $pen ) ) );
		}
		if ( in_array( 'cancel_by', $want, true ) && '' === $whole['cancel_by'] ) {
			$left[] = __( 'The last day to cancel was left for you to write.', 'zorderz' );
		}
		return array( 'fields' => $out, 'notes' => $left );
	}

	/* ------------------------------------------------------------------ the blank */

	private static function dir( bool $make = false ): string {
		$u = wp_upload_dir( null, false );
		if ( empty( $u['basedir'] ) ) {
			return '';
		}
		$dir = trailingslashit( (string) $u['basedir'] ) . self::DIR . '/';
		if ( $make ) {
			wp_mkdir_p( $dir );
			foreach ( array( 'index.php' => "<?php\n// Silence is golden.\n", '.htaccess' => "Require all denied\nDeny from all\n" ) as $f => $says ) {
				if ( is_dir( $dir ) && ! file_exists( $dir . $f ) ) {
					file_put_contents( $dir . $f, $says ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a small file of the app's own in the uploads folder
				}
			}
		}
		return $dir;
	}

	/** The blank itself, or '' when it is not there or not the one its boxes were chosen on. */
	public static function bytes( array $blank ): string {
		$b = '';
		if ( ! empty( $blank['file'] ) ) {
			$path = self::dir() . basename( (string) $blank['file'] );
			$b    = is_readable( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of this site
		} elseif ( ! empty( $blank['blank_url'] ) ) {
			$r = wp_safe_remote_get( (string) $blank['blank_url'], array( 'timeout' => 20, 'limit_response_size' => self::MOST + 1 ) );
			$b = is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ? '' : (string) wp_remote_retrieve_body( $r );
		}
		return '' !== $b && strlen( $b ) <= self::MOST && hash_equals( (string) $blank['sha256'], hash( 'sha256', $b ) ) ? $b : '';
	}

	/** An uploaded blank: its record, or a sentence why not. */
	private static function take( string $tmp, string $name ) {
		$b = (string) file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the upload, from its place on this server
		if ( strlen( $b ) > self::MOST ) {
			return __( 'This PDF is larger than 5 MB.', 'zorderz' );
		}
		if ( ! preg_match( '/^\s{0,1024}%PDF-\d/', $b ) ) {
			return __( 'This is not a PDF.', 'zorderz' );
		}
		$dir  = self::dir( true );
		$file = 'sale-form-' . bin2hex( random_bytes( 12 ) ) . '.pdf';
		if ( '' === $dir || strlen( $b ) !== (int) file_put_contents( $dir . $file, $b ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- into the uploads folder, under a name of the app's own
			return __( 'The PDF could not be kept on this site: its uploads folder cannot be written.', 'zorderz' );
		}
		return array( 'file' => $file, 'name' => mb_substr( $name, 0, 120, 'UTF-8' ), 'sha256' => hash( 'sha256', $b ) );
	}

	private static function drop( ?array $blank ): void {
		if ( $blank && ! empty( $blank['file'] ) ) {
			wp_delete_file( self::dir() . basename( (string) $blank['file'] ) );
		}
	}

	/* ------------------------------------------------------------------ the settings */

	/** zest_sale_paper { which: own | older, step: read | save | remove, fields, blank (file) }: administrators only. */
	public static function ajax_save(): void {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) || ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'zorderz' ) ), 403 );
		}
		$step  = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : 'save';
		$older = 'older' === ( isset( $_POST['which'] ) ? sanitize_key( wp_unslash( $_POST['which'] ) ) : '' );
		$had   = self::clean( get_option( ZEST_Sale_Form::OPT, null ) );
		if ( $older && ! $had ) {
			wp_send_json_error( array( 'message' => __( 'Choose your usual form first.', 'zorderz' ) ) );
		}
		$was = $older ? ( $had['older'] ?? null ) : $had;
		if ( 'read' === $step ) {   // the blank that is kept, for the page to list its boxes
			$b = $was ? self::bytes( $was ) : '';
			if ( '' === $b ) {
				wp_send_json_error( array( 'message' => __( 'The PDF is not there any more. Choose it again.', 'zorderz' ) ) );
			}
			wp_send_json_success( array( 'pdf' => base64_encode( $b ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a PDF inside a JSON answer
		}
		if ( 'remove' === $step ) {
			self::drop( $was );
			if ( $older ) {
				update_option( ZEST_Sale_Form::OPT, array( 'older' => null ) + $had );
			} else {
				self::drop( $had['older'] ?? null );
				delete_option( ZEST_Sale_Form::OPT );
			}
			wp_send_json_success( array( 'message' => __( 'Taken away.', 'zorderz' ) ) );
		}
		$new = null;
		$tmp = isset( $_FILES['blank']['tmp_name'] ) && is_string( $_FILES['blank']['tmp_name'] ) ? $_FILES['blank']['tmp_name'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- a server path, checked with is_uploaded_file()
		if ( '' !== $tmp ) {
			$new = is_uploaded_file( $tmp ) ? self::take( $tmp, isset( $_FILES['blank']['name'] ) ? sanitize_file_name( (string) wp_unslash( $_FILES['blank']['name'] ) ) : 'form.pdf' ) : __( 'The PDF did not arrive. Try again.', 'zorderz' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitize_file_name() around it
			if ( is_string( $new ) ) {
				wp_send_json_error( array( 'message' => $new ) );
			}
		}
		if ( ! $new && ! $was ) {
			wp_send_json_error( array( 'message' => __( 'Choose the PDF first.', 'zorderz' ) ) );
		}
		if ( $older ) {
			$form = array( 'older' => $new ?? $was ) + $had;
		} else {
			$fields = isset( $_POST['fields'] ) ? json_decode( (string) wp_unslash( $_POST['fields'] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- JSON: the boxes' names as text, and only facts of the list (clean())
			$form   = ( $new ?? array_diff_key( $was, array( 'fields' => 1, 'older' => 1 ) ) ) + array( 'fields' => is_array( $fields ) ? $fields : array(), 'older' => $had['older'] ?? null );
		}
		$form = self::clean( $form );
		if ( ! $form || ! $form['fields'] ) {
			self::drop( $new );
			wp_send_json_error( array( 'message' => __( 'Say for at least one box what goes in it.', 'zorderz' ) ) );
		}
		update_option( ZEST_Sale_Form::OPT, $form );
		if ( $new ) {
			self::drop( $was );
		}
		wp_send_json_success( array( 'message' => __( 'Saved.', 'zorderz' ), 'boxes' => count( $form['fields'] ) ) );
	}

	/** The PDF tool, which comes with the site's apps. '' when it is not there. */
	public static function tool(): string {
		$at = '../jobs/assets/vendor/pdf-lib.min.js';
		return defined( 'ZEST_DIR' ) && is_readable( ZEST_DIR . $at ) ? plugins_url( 'jobs/assets/vendor/pdf-lib.min.js', rtrim( ZEST_DIR, '/' ) ) : '';
	}

	/** The row on Zorderz -> Settings. */
	public static function rows(): void {
		$form = self::clean( get_option( ZEST_Sale_Form::OPT, null ) );
		$item = array();
		for ( $i = 1; $i <= self::ROWS; $i++ ) {
			/* translators: %d: which line of the estimate, from 1 */
			$item[ 'items.' . ( $i - 1 ) . '.what' ] = sprintf( __( 'Line %d: what it is', 'zorderz' ), $i );
			/* translators: %d: which line of the estimate, from 1 */
			$item[ 'items.' . ( $i - 1 ) . '.notes' ] = sprintf( __( 'Line %d: its description', 'zorderz' ), $i );
			/* translators: %d: which line of the estimate, from 1 */
			$item[ 'items.' . ( $i - 1 ) . '.qty' ] = sprintf( __( 'Line %d: quantity', 'zorderz' ), $i );
			/* translators: %d: which line of the estimate, from 1 */
			$item[ 'items.' . ( $i - 1 ) . '.price' ] = sprintf( __( 'Line %d: price', 'zorderz' ), $i );
		}
		wp_enqueue_script( 'zest-sale-paper', ZEST_URL . 'assets/js/sale-paper.js', array(), zest_asset_ver( 'assets/js/sale-paper.js' ), true );
		wp_localize_script( 'zest-sale-paper', 'zestSalePaper', array(
			'ajaxurl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::NONCE ),
			'tool'    => self::tool(),
			'fields'  => (object) ( $form['fields'] ?? array() ),
			'facts'   => self::facts() + $item,
			'words'   => array(
				'leave'   => __( 'Leave it for the pen', 'zorderz' ),
				'reading' => __( 'Reading the PDF…', 'zorderz' ),
				'none'    => __( 'This PDF has no boxes to type in. Add them in a PDF program first ("prepare a form"), then choose it here.', 'zorderz' ),
				'bad'     => __( 'This PDF could not be read. It may be locked with a password.', 'zorderz' ),
				'differs' => __( 'These boxes are not on this form: %s. Both forms have to have the same ones.', 'zorderz' ),
				'saving'  => __( 'Saving…', 'zorderz' ),
				'failed'  => __( 'It was not saved. Try again.', 'zorderz' ),
				'sure'    => __( 'Take this form away? The PDF is deleted from this site.', 'zorderz' ),
				'save'    => __( 'Save the form', 'zorderz' ),
			),
		) );
		$one = static function ( string $which, string $label, ?array $blank, string $about, bool $may = true ): void {
			echo '<div data-zest-paper="' . esc_attr( $which ) . '" style="margin:0 0 14px;"><p style="margin:0 0 4px;"><strong>' . esc_html( $label ) . '</strong>'
				. ( $blank ? ': ' . esc_html( '' !== $blank['name'] ? $blank['name'] : (string) ( $blank['blank_url'] ?? '' ) ) : '' ) . '</p>'
				. '<p class="description" style="max-width:700px;margin:0 0 6px;">' . esc_html( $about ) . '</p>'
				. ( $may ? '<label class="button">' . esc_html( $blank ? __( 'Choose another PDF', 'zorderz' ) : __( 'Choose the PDF', 'zorderz' ) ) . ' <input type="file" accept="application/pdf,.pdf" style="position:absolute;width:1px;height:1px;opacity:0;"></label> ' : '' )
				. ( $blank && 'own' === $which ? '<button type="button" class="button" data-do="show">' . esc_html__( 'What goes in which box', 'zorderz' ) . '</button> ' : '' )
				. ( $blank ? '<button type="button" class="button-link" data-do="remove">' . esc_html__( 'Take it away', 'zorderz' ) . '</button>' : '' )
				. '<div data-say role="status" style="margin-top:6px;"></div><div data-boxes></div></div>';
		};
		echo '<tr><th scope="row">' . esc_html__( 'Your paper sale form', 'zorderz' ) . '</th><td>';
		$one( 'own', __( 'Your form', 'zorderz' ), $form, __( 'A PDF with boxes to type in. "Sale form" on an estimate fills it in, for the salesperson to print or save. Without one, Sale form prints a plain sheet with the same facts.', 'zorderz' ) );
		$one( 'older', __( 'For a buyer of 65 or older', 'zorderz' ), $form['older'] ?? null, __( 'Only where your law gives them longer to cancel: the same form with that period in it, and the same boxes.', 'zorderz' ), null !== $form );
		echo '</td></tr>';
	}
}
