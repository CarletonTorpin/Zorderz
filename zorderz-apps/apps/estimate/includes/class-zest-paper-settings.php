<?php
/**
 * ZEST_Paper_Settings - "Your estimates and invoices on paper" on Zorderz -> Settings (administrators), and its part of an
 * Identity Pack.
 *
 *   Invoice numbers      zest_invoice_number   a template and where it starts (ZEST_Invoice_Numbers)
 *   When it is due       zest_invoice_due_days in how many days an invoice made from an estimate is due
 *   Usual terms          zest_default_terms    of a paper whose terms are left empty; zest_usual_terms_for: on every paper, or
 *                        on the Document desk's only
 *   When you are paid    zest_payment_schedule which estimates get a payment schedule, and its payments (ZEST_Payment_Plan)
 *   Words                zest_paper_words      the business's own words on its paper (ZEST_Paper_Words)
 *
 * document-conventions.yml
 *   estimate:
 *     invoice_number: { template: "{YYYY}-{NNNN}", start: 1 }
 *     invoice_due_days: 14
 *     usual_terms_on: all            # or desk; the terms themselves are desk.default_terms
 *     words: { lang: "es", invoice: "Factura", billed_to: "Facturado a" }      # any key of ZEST_Paper_Words::all()
 *
 * (the payment schedule in a pack: rules.yml, estimates.payment_schedule, ZEST_Pack)
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Paper_Settings {

	const GROUP = 'zdz_core_settings_group';

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'rows' ) );
		add_filter( 'zdz_identity_pack_consumers', array( __CLASS__, 'pack' ) );
	}

	public static function register(): void {
		$one = static function ( string $option, string $type, $default, string $clean ): void {
			register_setting( self::GROUP, $option, array( 'type' => $type, 'default' => $default, 'sanitize_callback' => array( __CLASS__, $clean ) ) );
		};
		$one( ZEST_Invoice_Numbers::OPTION, 'array', array(), 'clean_number' );
		$one( ZEST_Doc_Renderer::DUE_DAYS_OPT, 'string', '', 'clean_days' );
		$one( ZEST_Doc_Renderer::TERMS_FOR_OPT, 'string', 'all', 'clean_terms_for' );
		$one( ZEST_Paper_Words::OPTION, 'array', array(), 'clean_words' );
		$one( ZEST_Payment_Plan::OPT, 'array', array(), 'clean_schedule' );
	}

	/* ------------------------------------------------------------------ what a saved form becomes */

	/** What could not be kept is said, and what was stored stays. */
	private static function refuse( string $option, string $why, $default ) {
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( $option, $option, $why, 'error' );
		}
		return get_option( $option, $default );
	}

	private static function number_help(): string {
		return __( 'An invoice number is made of letters, digits, - / . _ # and spaces, the date as {YYYY}, {YY}, and {MM}, and one place that counts, such as {NNNN}. It starts at a whole number.', 'zorderz' );
	}

	public static function clean_number( $v ) {
		$ok = ZEST_Invoice_Numbers::clean( $v );
		if ( null === $ok ) {
			return self::refuse( ZEST_Invoice_Numbers::OPTION, __( 'The invoice numbers were not changed.', 'zorderz' ) . ' ' . self::number_help(), array() );
		}
		return '' === $ok['template'] && 0 === $ok['start'] ? array() : $ok;
	}

	public static function clean_days( $v ) {
		$v = is_scalar( $v ) ? trim( (string) $v ) : '';
		if ( '' !== $v && ( 1 !== preg_match( '/^\d{1,3}\z/', $v ) || (int) $v > 365 ) ) {
			return self::refuse( ZEST_Doc_Renderer::DUE_DAYS_OPT, __( 'An invoice is due in 0 to 365 days. The number of days was not changed.', 'zorderz' ), '' );
		}
		return '' === $v ? '' : (string) (int) $v;
	}

	public static function clean_terms_for( $v ): string {
		return 'desk' === $v ? 'desk' : 'all';
	}

	public static function clean_words( $v ) {
		$got = ZEST_Paper_Words::check( $v );
		return '' !== $got['why'] ? self::refuse( ZEST_Paper_Words::OPTION, $got['why'] . ' ' . __( 'The words on your paper were not changed.', 'zorderz' ), array() ) : $got['words'];
	}

	/**
	 * The payment schedule as the form sends it (it says so with form = 1; what a pack or the app writes itself passes as it
	 * is). A deposit rule an Identity Pack gave stays until payments are typed in its place. What cannot be read changes nothing.
	 */
	public static function clean_schedule( $v ) {
		if ( ! is_array( $v ) || empty( $v['form'] ) ) {
			return is_array( $v ) ? $v : array();
		}
		$was    = get_option( ZEST_Payment_Plan::OPT, array() );
		$was    = is_array( $was ) ? $was : array();
		$refuse = static function ( string $why ) {
			return self::refuse( ZEST_Payment_Plan::OPT, __( 'When you are paid was not changed.', 'zorderz' ) . ' ' . $why, array() );
		};
		$groups = array();
		$used   = array();
		foreach ( (array) ( $v['groups'] ?? array() ) as $g ) {
			$text  = static function ( string $k ) use ( $g ): string { return is_array( $g ) && is_scalar( $g[ $k ] ?? null ) ? trim( (string) $g[ $k ] ) : ''; };
			$names = array();
			foreach ( (array) preg_split( '/[,;\r\n]+/', $text( 'names' ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
				$name = ZEST_Payment_Plan::clean_name( $w );
				if ( '' === $name ) {
					/* translators: %s: what was typed */
					return $refuse( sprintf( __( '"%s" is not a word a line is known by: letters, digits, spaces, and hyphens, at most 40.', 'zorderz' ), trim( (string) $w ) ) );
				}
				$names[] = $name;
			}
			$family = $text( 'price_book_family' );
			if ( ! $names && '' === $family ) {
				continue;   // an empty row, or one taken off
			}
			$id = strtolower( $text( 'id' ) );
			if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9_\-]{0,39}\z/', $id ) || isset( $used[ $id ] ) ) {
				$base = '' !== $text( 'label' ) ? $text( 'label' ) : (string) ( $names[0] ?? '' );
				$base = function_exists( 'remove_accents' ) ? remove_accents( $base ) : $base;
				$base = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $base ) ), '-' );
				$base = '' !== $base ? substr( $base, 0, 30 ) : 'work';
				$id   = $base;
				for ( $n = 2; isset( $used[ $id ] ); $n++ ) {
					$id = $base . '-' . $n;
				}
			}
			$used[ $id ] = true;
			$label       = $text( 'label' );
			$label       = function_exists( 'mb_substr' ) ? mb_substr( $label, 0, 60 ) : substr( $label, 0, 60 );
			$groups[]    = array( 'id' => $id, 'label' => '' !== $label ? $label : (string) ( $names[0] ?? $id ), 'names' => array_slice( array_values( array_unique( $names ) ), 0, 60 ), 'price_book_family' => $family );
		}
		$rows = array();
		foreach ( (array) ( $v['parts'] ?? array() ) as $r ) {
			if ( is_array( $r ) && '' !== (string) ( $r['when'] ?? '' ) ) {
				$rows[] = $r;
			}
		}
		$parts = array();
		foreach ( $rows as $i => $r ) {
			$typed = trim( is_scalar( $r['amount'] ?? null ) ? (string) $r['amount'] : '' );
			$money = 'money' === ( $r['unit'] ?? '' );
			$cents = '' !== $typed && $money ? ZEST_Docs_Gate::typed_cents( $typed ) : null;
			$n     = '' !== $typed && ! $money ? ZDZ_Business_Profile::read_number( rtrim( $typed, '% ' ), 2, false ) : null;
			if ( '' !== $typed && ( $money ? null === $cents : ! is_numeric( $n ) ) && $i < count( $rows ) - 1 ) {
				/* translators: %d: which payment */
				return $refuse( sprintf( __( 'Payment %d: the amount could not be read.', 'zorderz' ), $i + 1 ) );
			}
			$parts[] = array( 'when' => $r['when'], 'words' => $r['words'] ?? '' ) + ( null !== $cents ? array( 'fixed_cents' => $cents ) : ( is_numeric( $n ) ? array( 'percent' => (float) $n ) : array() ) );
		}
		$got = ZEST_Payment_Plan::check_parts( $parts );
		if ( '' !== $got['why'] ) {
			return $refuse( $got['why'] );
		}
		$every = ! empty( $v['every'] );
		$dep   = is_array( $was['deposit'] ?? null ) ? $was['deposit'] : array();
		if ( ( $every || $groups ) && ! $got['parts'] && ! $dep ) {
			return $refuse( __( 'Say what is paid and when: at least two payments.', 'zorderz' ) );
		}
		if ( ! $every && ! $groups && ! $got['parts'] && ! $dep ) {
			return array();
		}
		return array( 'groups' => $groups, 'deposit' => $dep ) + ( $got['parts'] ? array( 'parts' => $got['parts'] ) : array() ) + ( $every ? array( 'every' => true ) : array() );
	}

	/* ------------------------------------------------------------------ the rows */

	/** An amount as it is typed: "500", "1234,50". */
	private static function typed( float $n ): string {
		$s = rtrim( rtrim( number_format( $n, 2, '.', '' ), '0' ), '.' );
		return class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::typed_number( $s ) : $s;
	}

	/** "When you are paid": which estimates, and the payments. */
	private static function schedule_row(): void {
		$c      = get_option( ZEST_Payment_Plan::OPT, array() );
		$c      = is_array( $c ) ? $c : array();
		$parts  = ZEST_Payment_Plan::check_parts( $c['parts'] ?? array() )['parts'];
		$groups = array_values( array_filter( (array) ( $c['groups'] ?? array() ), 'is_array' ) );
		$name   = ZEST_Payment_Plan::OPT;
		$whens  = array(
			''        => __( 'Not used', 'zorderz' ),
			'approve' => __( 'When they approve the estimate', 'zorderz' ),
			'sign'    => __( 'When they sign the agreement', 'zorderz' ),
			'start'   => __( 'When the work begins', 'zorderz' ),
			'half'    => __( 'When half of the work is done', 'zorderz' ),
			'done'    => __( 'When the work is done', 'zorderz' ),
		);
		$sign = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::sign() ) : '$';
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'When you are paid', 'zorderz' ); ?></th>
			<td>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>[form]" value="1" />
				<p style="margin-top:0;"><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[every]" value="1" <?php checked( ! empty( $c['every'] ) ); ?> /> <?php esc_html_e( 'A payment schedule for every estimate with a price', 'zorderz' ); ?></label></p>
				<p><?php esc_html_e( 'Or only for work whose line has one of these words in its name:', 'zorderz' ); ?></p>
				<?php for ( $i = 0; $i < count( $groups ) + 1; $i++ ) : ?>
					<?php $g = $groups[ $i ] ?? array(); ?>
				<p>
					<input type="hidden" name="<?php echo esc_attr( "{$name}[groups][{$i}][id]" ); ?>" value="<?php echo esc_attr( (string) ( $g['id'] ?? '' ) ); ?>" />
					<input type="hidden" name="<?php echo esc_attr( "{$name}[groups][{$i}][price_book_family]" ); ?>" value="<?php echo esc_attr( (string) ( $g['price_book_family'] ?? '' ) ); ?>" />
					<input type="text" maxlength="60" style="max-width:12em;" name="<?php echo esc_attr( "{$name}[groups][{$i}][label]" ); ?>" value="<?php echo esc_attr( (string) ( $g['label'] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'Kind of work', 'zorderz' ); ?>" aria-label="<?php esc_attr_e( 'Kind of work', 'zorderz' ); ?>" />
					<input type="text" style="max-width:24em;" name="<?php echo esc_attr( "{$name}[groups][{$i}][names]" ); ?>" value="<?php echo esc_attr( implode( ', ', array_filter( array_map( 'strval', (array) ( $g['names'] ?? array() ) ), 'strlen' ) ) ); ?>" placeholder="<?php esc_attr_e( 'words, with commas between them', 'zorderz' ); ?>" aria-label="<?php esc_attr_e( 'Its words', 'zorderz' ); ?>" />
				</p>
				<?php endfor; ?>
				<?php $open = min( ZEST_Payment_Plan::PARTS_MAX, max( 3, count( $parts ) ) ); ?>
				<?php for ( $i = 0; $i < ZEST_Payment_Plan::PARTS_MAX; $i++ ) : ?>
					<?php if ( $i === $open ) : ?>
				<details><summary><?php esc_html_e( 'More payments', 'zorderz' ); ?></summary>
					<?php endif; ?>
					<?php
					$p     = $parts[ $i ] ?? array();
					$money = isset( $p['fixed_cents'] );
					$field = "{$name}[parts][{$i}]";
					/* translators: %d: which payment */
					$say   = sprintf( __( 'Payment %d', 'zorderz' ), $i + 1 );
					?>
				<p style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
					<span style="min-width:6.5em;"><?php echo esc_html( $say ); ?></span>
					<input type="text" inputmode="decimal" maxlength="14" style="width:7em;" name="<?php echo esc_attr( $field ); ?>[amount]" value="<?php echo esc_attr( $money ? self::typed( (int) $p['fixed_cents'] / 100 ) : ( isset( $p['percent'] ) ? self::typed( (float) $p['percent'] ) : '' ) ); ?>" placeholder="<?php echo esc_attr( ! empty( $p['rest'] ) ? __( 'the rest', 'zorderz' ) : '' ); ?>" aria-label="<?php echo esc_attr( $say . ': ' . __( 'how much', 'zorderz' ) ); ?>" />
					<select name="<?php echo esc_attr( $field ); ?>[unit]" aria-label="<?php echo esc_attr( $say . ': ' . __( 'percent or amount', 'zorderz' ) ); ?>">
						<option value="percent" <?php selected( ! $money ); ?>><?php esc_html_e( '% of the price', 'zorderz' ); ?></option>
						<option value="money" <?php selected( $money ); ?>><?php echo esc_html( $sign ); ?></option>
					</select>
					<select name="<?php echo esc_attr( $field ); ?>[when]" aria-label="<?php echo esc_attr( $say . ': ' . __( 'when', 'zorderz' ) ); ?>">
						<?php foreach ( $whens as $k => $w ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( (string) ( $p['when'] ?? '' ), $k ); ?>><?php echo esc_html( $w ); ?></option>
						<?php endforeach; ?>
					</select>
					<input type="text" maxlength="100" style="max-width:18em;" name="<?php echo esc_attr( $field ); ?>[words]" value="<?php echo esc_attr( (string) ( $p['words'] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'in your own words, if you like', 'zorderz' ); ?>" aria-label="<?php echo esc_attr( $say . ': ' . __( 'when, in your own words', 'zorderz' ) ); ?>" />
				</p>
				<?php endfor; ?>
				<?php if ( $open < ZEST_Payment_Plan::PARTS_MAX ) : ?>
				</details>
				<?php endif; ?>
				<?php if ( ! $parts && ! empty( $c['deposit'] ) ) : ?>
				<p class="description" style="max-width:700px;"><?php esc_html_e( 'Until you type payments here, a deposit and the rest: the deposit rule your setup pack brought.', 'zorderz' ); ?></p>
				<?php endif; ?>
				<p class="description" style="max-width:700px;"><?php esc_html_e( 'Two to six payments. The last one is always the rest of the price. What you ask before the work (on approval, on signing, and when it begins, taken together) never goes over the deposit limit of the law or of your own: what that takes off moves to the last payment. "Payment schedule in estimate notes", on this page, decides whether it is written on estimates.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/** The tax, for reading: where it is set, which one is usual, and the items whose own cannot be found. */
	private static function tax_row(): void {
		$say = array();
		foreach ( ZEST_Tax::rates() as $r ) {
			$one   = $r['name'] . ' ' . ZDZ_Business_Profile::typed_number( ZDZ_Business_Profile_Paper::percent( $r['percent'] ) ) . '%';
			/* translators: %s: a tax, "VAT 19%" */
			$say[] = $r['usual'] ? sprintf( __( '%s (on everything that names no other)', 'zorderz' ), $one ) : $one;
		}
		$lost = ZEST_Tax::unknown();
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Tax', 'zorderz' ); ?></th>
			<td>
				<p style="margin-top:0;"><?php echo esc_html( $say ? implode( ', ', $say ) . '. ' . ( ZEST_Tax::inside() ? __( 'Your prices have it inside.', 'zorderz' ) : __( 'It is added to your prices.', 'zorderz' ) ) : __( 'None: no tax is worked out.', 'zorderz' ) ); ?></p>
				<?php if ( $lost ) : ?>
				<p><strong><?php
					/* translators: %s: names of catalog items, parted by commas */
					echo esc_html( sprintf( __( 'These items name a tax that is not in the list, so they carry the usual one: %s.', 'zorderz' ), implode( ', ', array_slice( $lost, 0, 20 ) ) ) );
				?></strong></p>
				<?php endif; ?>
				<?php if ( '' !== ZEST_Tax::blocked() ) : ?>
				<p><strong><?php echo esc_html( ZEST_Tax::blocked() . ' ' . __( 'Until then nothing new goes there.', 'zorderz' ) ); ?></strong></p>
				<?php endif; ?>
				<p class="description" style="max-width:700px;"><?php esc_html_e( 'Set in the Business Profile, under "On your paper". Each tax is added up over its lines and rounded once, at the end. A document keeps the tax it was made with; one whose lines are changed takes the list of that day.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/** What the next invoice would be called, or '' when the table cannot be asked. */
	private static function next_words(): string {
		try {
			/* translators: %s: an invoice's number */
			return sprintf( __( 'The next one would be %s.', 'zorderz' ), ZEST_Invoice_Numbers::would_be() );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	public static function rows(): void {
		$no    = get_option( ZEST_Invoice_Numbers::OPTION, array() );
		$no    = is_array( $no ) ? $no : array();
		$name  = ZEST_Invoice_Numbers::OPTION;
		$start = (int) ( $no['start'] ?? 0 );
		$for   = get_option( ZEST_Doc_Renderer::TERMS_FOR_OPT, 'all' );
		$mine  = ZEST_Paper_Words::mine();
		$where = array( 'tax_on' => __( 'as in "VAT 19% on 840.34"', 'zorderz' ), 'tax_inside' => __( 'before a tax inside the prices', 'zorderz' ) );
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Invoice numbers', 'zorderz' ); ?></th>
			<td>
				<label><?php esc_html_e( 'Made like this', 'zorderz' ); ?> <input type="text" maxlength="40" name="<?php echo esc_attr( $name ); ?>[template]" value="<?php echo esc_attr( (string) ( $no['template'] ?? '' ) ); ?>" placeholder="{YYYY}-{NNNN}" style="max-width:16em;" /></label>
				<label><?php esc_html_e( 'starting at', 'zorderz' ); ?> <input type="number" min="0" step="1" name="<?php echo esc_attr( $name ); ?>[start]" value="<?php echo esc_attr( $start > 0 ? (string) $start : '' ); ?>" style="width:8em;" /></label>
				<p class="description" style="max-width:700px;"><?php echo esc_html( __( 'For invoices made from an estimate on this site. Leave both empty for plain numbers.', 'zorderz' ) . ' ' . self::number_help() . ' ' . __( 'With a year or a month in it, the count begins again with each new one. A number that is out is never changed.', 'zorderz' ) . ' ' . self::next_words() ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="zest-due-days"><?php esc_html_e( 'An invoice is due in', 'zorderz' ); ?></label></th>
			<td>
				<input type="number" id="zest-due-days" min="0" max="365" step="1" class="small-text" name="<?php echo esc_attr( ZEST_Doc_Renderer::DUE_DAYS_OPT ); ?>" value="<?php echo esc_attr( (string) get_option( ZEST_Doc_Renderer::DUE_DAYS_OPT, '' ) ); ?>" placeholder="30" /> <?php esc_html_e( 'days', 'zorderz' ); ?>
				<p class="description" style="max-width:700px;"><?php esc_html_e( 'From the day it is made; 0 is at once. The Document desk offers the same day once you typed a number here.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<?php self::schedule_row(); ?>
		<?php self::tax_row(); ?>
		<tr>
			<th scope="row"><label for="zest-default-terms"><?php esc_html_e( 'Usual terms', 'zorderz' ); ?></label></th>
			<td>
				<input type="text" id="zest-default-terms" class="regular-text" maxlength="300" name="<?php echo esc_attr( ZEST_Desk::DEFAULT_TERMS ); ?>" value="<?php echo esc_attr( (string) get_option( ZEST_Desk::DEFAULT_TERMS, '' ) ); ?>" placeholder="<?php esc_attr_e( 'Due upon completion', 'zorderz' ); ?>" />
				<p><select name="<?php echo esc_attr( ZEST_Doc_Renderer::TERMS_FOR_OPT ); ?>" aria-label="<?php esc_attr_e( 'Where the usual terms stand', 'zorderz' ); ?>">
					<option value="all" <?php selected( 'desk' !== $for ); ?>><?php esc_html_e( 'On every estimate and invoice', 'zorderz' ); ?></option>
					<option value="desk" <?php selected( 'desk' === $for ); ?>><?php esc_html_e( 'On the Document desk\'s only', 'zorderz' ); ?></option>
				</select></p>
				<p class="description" style="max-width:700px;"><?php esc_html_e( 'The terms of an estimate or invoice whose own terms are left empty. Left empty here, the Document desk prints "Due upon completion", and the others print none.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Words on your paper', 'zorderz' ); ?></th>
			<td>
				<details<?php echo $mine ? ' open' : ''; ?>>
					<summary><?php esc_html_e( 'What an estimate and an invoice call things', 'zorderz' ); ?></summary>
					<p class="description" style="max-width:700px;"><?php esc_html_e( 'Your own words in place of the greyed ones, on the printed page, the email, the customer\'s page, and the PDF. Empty a box for the app\'s word.', 'zorderz' ); ?></p>
					<div style="max-width:760px;"><div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(min(230px,100%),1fr));gap:8px 16px;">
						<label><?php esc_html_e( 'Language of these words', 'zorderz' ); ?><br><input type="text" maxlength="20" style="width:100%;" name="<?php echo esc_attr( ZEST_Paper_Words::OPTION ); ?>[lang]" value="<?php echo esc_attr( (string) ( $mine['lang'] ?? '' ) ); ?>" placeholder="es" /></label>
						<?php foreach ( ZEST_Paper_Words::all() as $k => $w ) : ?>
						<label><?php echo esc_html( $w . ( isset( $where[ $k ] ) ? ' (' . $where[ $k ] . ')' : '' ) ); ?><br><input type="text" maxlength="<?php echo esc_attr( (string) ZEST_Paper_Words::LONGEST ); ?>" style="width:100%;" name="<?php echo esc_attr( ZEST_Paper_Words::OPTION . '[' . $k . ']' ); ?>" value="<?php echo esc_attr( (string) ( $mine[ $k ] ?? '' ) ); ?>" placeholder="<?php echo esc_attr( $w ); ?>" /></label>
						<?php endforeach; ?>
					</div></div>
					<?php $cannot = self::not_in_pdf( $mine ); ?>
					<?php if ( '' !== $cannot ) : ?>
					<p class="description" style="max-width:700px;"><strong><?php
						/* translators: %s: words, parted by commas */
						echo esc_html( sprintf( __( 'The Document desk\'s PDF has no letters for these, so it uses the app\'s own words there: %s.', 'zorderz' ), $cannot ) );
					?></strong></p>
					<?php endif; ?>
				</details>
			</td>
		</tr>
		<?php
	}

	/** The business's words the PDF's fonts cannot print, parted by commas. */
	private static function not_in_pdf( array $mine ): string {
		unset( $mine['lang'] );
		return implode( ', ', array_filter( $mine, static function ( $w ) {
			return is_callable( array( 'ZEST_Desk_Pdf', 'cannot_print' ) ) && '' !== ZEST_Desk_Pdf::cannot_print( (string) $w );
		} ) );
	}

	/* ------------------------------------------------------------------ an Identity Pack */

	public static function pack( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['estimate-paper'] = ZDZ_Identity_Pack::option_consumer(
				__( 'Estimates and invoices on paper', 'zorderz' ), 'document-conventions',
				array( 'estimate.invoice_number', 'estimate.invoice_due_days', 'estimate.usual_terms_on', 'estimate.words' ), array( __CLASS__, 'plan' )
			);
		}
		return $consumers;
	}

	/** document-conventions.yml, the keys of the header. */
	public static function plan( array $data ): array {
		$plan   = ZDZ_Identity_Pack::plan();
		$refuse = static function ( string $path, string $why ) use ( &$plan ): void {
			$plan['refused'][] = array( 'path' => $path, 'why' => $why );
		};
		$path = 'estimate.invoice_number';
		if ( array_key_exists( $path, $data ) ) {
			$ok = is_array( $data[ $path ] ) && array_diff( array_keys( $data[ $path ] ), array( 'template', 'start' ) ) ? null : ZEST_Invoice_Numbers::clean( $data[ $path ] );
			if ( null === $ok ) {
				$refuse( $path, self::number_help() );
			} else {
				ZDZ_Identity_Pack::plan_option( $plan, $path, ZEST_Invoice_Numbers::OPTION, $ok );
			}
		}
		$path = 'estimate.invoice_due_days';
		if ( array_key_exists( $path, $data ) ) {
			$v = is_scalar( $data[ $path ] ) ? trim( (string) $data[ $path ] ) : '';
			if ( 1 !== preg_match( '/^\d{1,3}\z/', $v ) || (int) $v > 365 ) {
				$refuse( $path, __( 'a whole number of days from 0 to 365', 'zorderz' ) );
			} else {
				ZDZ_Identity_Pack::plan_option( $plan, $path, ZEST_Doc_Renderer::DUE_DAYS_OPT, (string) (int) $v );
			}
		}
		$path = 'estimate.usual_terms_on';
		if ( array_key_exists( $path, $data ) ) {
			if ( ! in_array( $data[ $path ], array( 'all', 'desk' ), true ) ) {
				$refuse( $path, __( 'all or desk', 'zorderz' ) );
			} else {
				ZDZ_Identity_Pack::plan_option( $plan, $path, ZEST_Doc_Renderer::TERMS_FOR_OPT, $data[ $path ] );
			}
		}
		$path = 'estimate.words';
		if ( array_key_exists( $path, $data ) ) {
			$got = ZEST_Paper_Words::check( $data[ $path ] );
			if ( '' !== $got['why'] || ! $got['words'] ) {
				$refuse( $path, '' !== $got['why'] ? $got['why'] : __( 'a word for each place on the paper that has its own', 'zorderz' ) );
			} else {
				ZDZ_Identity_Pack::plan_option( $plan, $path, ZEST_Paper_Words::OPTION, $got['words'] );
			}
		}
		return $plan;
	}
}
