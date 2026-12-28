<?php
/**
 * ZEST_Desk_Paper_Out - the Document desk's part that a customer sees: the company's header, the document as its page,
 * its email and its PDF draw it, what is said of an invoice's money, and the ways to pay.
 *
 * Every text a customer reads is cut of gate and lockbox codes here, and every value is escaped where it is printed.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Paper_Out {

	/* ------------------------------------------------------------------ the company */

	/** The company's name on every paper and email (Business Profile). */
	public static function business_name(): string {
		$n = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::name() ) : '';
		return '' !== $n ? $n : trim( (string) get_bloginfo( 'name' ) );
	}

	/** The company's phone (Business Profile), or ''. */
	public static function phone(): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::get( 'contact.phone', '' ) ) : '';
	}

	/** The company's header: { name, lines (its address, its phone, then the registration numbers its paper carries) }. */
	public static function business(): array {
		$block = class_exists( 'ZEST_Doc_Renderer' ) ? (array) ZEST_Doc_Renderer::company_block() : array();
		return array(
			'name'  => self::business_name(),
			'lines' => self::filled( array_merge( array_map( 'strval', (array) ( $block['addr_lines'] ?? array() ) ), array( self::phone() ), array_map( 'strval', (array) ( $block['numbers'] ?? array() ) ) ) ),
		);
	}

	/** The company's logo for a white page: an https address, or ''. */
	public static function logo_url(): string {
		$l = class_exists( 'ZDZ_Business_Profile' ) ? (string) ( ZDZ_Business_Profile::logo( 'wide', 'light' )['url'] ?? '' ) : '';
		return preg_match( '#^https://#i', $l ) ? $l : '';
	}

	/** What a screen reader says for the logo. */
	public static function logo_alt(): string {
		return self::business_name();
	}

	/** The same logo as a PNG or JPEG file on this server, for the PDF; '' when it is somewhere else or another kind of picture. */
	public static function logo_file(): string {
		$url = self::logo_url();
		$dir = '' !== $url ? wp_upload_dir( null, false ) : array();
		foreach ( array(
			array( (string) ( $dir['baseurl'] ?? '' ), (string) ( $dir['basedir'] ?? '' ) ),
			array( (string) get_template_directory_uri(), (string) get_template_directory() ),
		) as $place ) {
			$base = set_url_scheme( $place[0], 'https' );
			if ( '' === $url || '' === $place[0] || 0 !== strpos( $url, trailingslashit( $base ) ) ) {
				continue;
			}
			$file = realpath( $place[1] . substr( strtok( $url, '?' ), strlen( untrailingslashit( $base ) ) ) );
			$root = realpath( $place[1] );
			if ( false !== $file && false !== $root && 0 === strpos( $file, $root . DIRECTORY_SEPARATOR ) && preg_match( '/\.(?:png|jpe?g)\z/i', $file ) && is_readable( $file ) ) {
				return $file;
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------ ways to pay */

	/** The ways a payment can be recorded until the business sets its own. */
	private static function default_pay_methods(): array {
		return array(
			array( 'key' => 'card', 'label' => __( 'Card', 'zorderz' ), 'said' => __( 'Card', 'zorderz' ), 'number' => false, 'billing' => 'Credit Card' ),
			array( 'key' => 'check', 'label' => __( 'Check', 'zorderz' ), 'said' => __( 'Check', 'zorderz' ), 'number' => true, 'billing' => 'Check' ),
			array( 'key' => 'cash', 'label' => __( 'Cash', 'zorderz' ), 'said' => __( 'Cash', 'zorderz' ), 'number' => false, 'billing' => 'Cash' ),
			array( 'key' => 'transfer', 'label' => __( 'Bank transfer', 'zorderz' ), 'said' => __( 'Bank transfer', 'zorderz' ), 'number' => false, 'billing' => 'Bank Transfer' ),
		);
	}

	/**
	 * Rows of ways to pay as the settings screen and an Identity Pack give them, cleaned: key => { key, label, said, number,
	 * billing }, at most PAY_METHODS_MAX. A row without a label or with a key that is not a short lower-case word is left out.
	 */
	public static function clean_pay_methods( $rows ): array {
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $m ) {
			$key   = is_array( $m ) ? self::str_of( $m['key'] ?? '' ) : '';
			$label = is_array( $m ) ? self::line( $m['label'] ?? '', 40 ) : '';
			if ( ! preg_match( '/^[a-z][a-z0-9_]{0,23}\z/', $key ) || '' === $label || isset( $out[ $key ] ) || count( $out ) >= self::PAY_METHODS_MAX ) {
				continue;
			}
			$said        = self::line( $m['said'] ?? '', 40 );
			$billing     = self::line( $m['billing'] ?? '', 40 );
			$out[ $key ] = array(
				'key'     => $key,
				'label'   => $label,
				'said'    => '' !== $said ? $said : $label,
				'number'  => ! empty( $m['number'] ),
				'billing' => '' !== $billing ? $billing : $label,
			);
		}
		return $out;
	}

	/**
	 * The ways a payment can be recorded, in order, by key: `label` on the team's screens, `said` on the customer's paper,
	 * `number` whether it asks for a check number, `billing` the billing system's word for it. The business's own list
	 * (option zest_desk_pay_methods), else card, check, cash and bank transfer. Filter: zest_desk_pay_methods.
	 */
	public static function pay_methods(): array {
		$own = self::clean_pay_methods( get_option( self::PAY_METHODS, array() ) );
		$own = $own ? $own : self::clean_pay_methods( self::default_pay_methods() );
		$all = self::clean_pay_methods( apply_filters( 'zest_desk_pay_methods', array_values( $own ) ) );
		return $all ? $all : $own;
	}

	/** One way to pay by its key: as listed; for one no longer on the list, its default words, else the key's own; null when it is no key. */
	public static function pay_method( string $key ): ?array {
		foreach ( array( self::pay_methods(), self::clean_pay_methods( self::default_pay_methods() ) ) as $list ) {
			if ( isset( $list[ $key ] ) ) {
				return $list[ $key ];
			}
		}
		$words = ucfirst( str_replace( '_', ' ', $key ) );
		return self::clean_pay_methods( array( array( 'key' => $key, 'label' => $words ) ) )[ $key ] ?? null;
	}

	/** The rows of "How to pay" as they are kept: [ { label, text } ], `{phone}` not filled in. */
	private static function pay_lines(): array {
		return self::check_pay_lines( (array) get_option( self::HOW_TO_PAY, array() ) )['rows'];
	}

	/** What those rows are called: [ "Card", "Bank transfer" ]. */
	public static function pay_line_labels(): array {
		return array_values( array_filter( array_map( 'strval', array_column( self::pay_lines(), 'label' ) ), 'strlen' ) );
	}

	/**
	 * Rows of "How to pay" as typed or as an Identity Pack gives them, checked: { rows [ { label, text } ], why, char }. why is ''
	 * when every row is sound, else what the first unsound one is: 'empty' (a label without a text, or the other way round),
	 * 'long', or 'letters' (it holds `char`, which the PDF cannot print, so no invoice could be made one).
	 */
	public static function check_pay_lines( array $rows ): array {
		$out = array( 'rows' => array(), 'why' => '', 'char' => '' );
		foreach ( $rows as $r ) {
			$label = is_array( $r ) ? self::line( $r['label'] ?? '', 400 ) : '';
			$text  = is_array( $r ) && is_scalar( $r['text'] ?? null ) ? implode( "\n", self::filled( array_map( static function ( $l ) {
				return self::line( $l, 1200 );   // each line cleaned as any other: nothing unseen in it
			}, (array) preg_split( '/\R/u', self::mb_cut( (string) $r['text'], 1200 ) ) ) ) ) : '';
			if ( '' === $label . $text ) {
				continue;   // an empty row
			}
			$why = '';
			$bad = '';
			if ( '' === $label || '' === $text ) {
				$why = 'empty';
			} elseif ( self::mb_len( $label ) > 40 || self::mb_len( $text ) > 300 || count( $out['rows'] ) >= self::HOW_TO_PAY_MAX ) {
				$why = 'long';
			} else {
				$bad = is_callable( array( 'ZEST_Desk_Pdf', 'cannot_print' ) ) ? (string) ZEST_Desk_Pdf::cannot_print( $label . "\n" . $text ) : '';
				$why = '' !== $bad ? 'letters' : '';
			}
			if ( '' === $why ) {
				$out['rows'][] = array( 'label' => $label, 'text' => $text );
			} elseif ( '' === $out['why'] ) {
				$out['why']  = $why;
				$out['char'] = $bad;
			}
		}
		return $out;
	}

	/**
	 * What a customer reads under "How to pay": [ { label, text } ], the business's own rows (none by default). `{phone}` in a
	 * text is the company's phone; a row that needs it is left out when there is none.
	 */
	public static function how_to_pay(): array {
		$phone = self::phone();
		$out   = array();
		foreach ( self::pay_lines() as $r ) {
			if ( false !== strpos( $r['text'], '{phone}' ) ) {
				if ( '' === $phone ) {
					continue;
				}
				$r['text'] = str_replace( '{phone}', $phone, $r['text'] );
			}
			$out[] = $r;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ the document as its customer has it */

	/** Could every text shown in this request be checked for gate codes? false: show, send and print nothing to a customer. */
	public static function texts_checked(): bool {
		return ! self::$unchecked;
	}

	/**
	 * The document as its customer sees it: no team field, no gate code. An invoice with the payments that stand, each only
	 * its date, how and amount (a check number, a note or who took it is never opened for a customer), its balance by
	 * balance()'s one rule, and Amount Paid and Amount Due as that rule says.
	 */
	public static function customer_doc( array $row, array $body, array $pays = array() ): array {
		$inv = 'invoice' === ( $row['kind'] ?? '' );
		$few = array();
		foreach ( $inv ? self::live_pays( $pays ) : array() as $p ) {
			$few[] = array( 'amount_cents' => (int) $p['amount_cents'], 'paid_on' => (string) $p['paid_on'], 'method' => (string) $p['method'] );
		}
		$doc = self::shape( 0, $row, $body, $few, false )['print'];
		if ( $inv ) {
			$doc['pays']           = array();
			$doc['received']       = $few;
			$doc['balance']        = self::balance( $row, $body, $pays );
			$doc['totals']['paid'] = ZEST_Docs_Gate::money( $doc['balance']['paid'] );
			$doc['totals']['due']  = ZEST_Docs_Gate::money( $doc['balance']['due'] );
		}
		return $doc;
	}

	/** The payments that stand (not void), oldest first, in one order whichever way the store answered them. */
	private static function live_pays( array $pays ): array {
		$live = array();
		foreach ( $pays as $p ) {
			if ( is_array( $p ) && empty( $p['void'] ) ) {
				$live[] = $p + array( 'amount_cents' => 0, 'paid_on' => '', 'method' => '' );
			}
		}
		$key = static function ( array $p ): string {
			return (string) $p['paid_on'] . '|' . (string) ( $p['created_at'] ?? '' ) . '|' . (string) ( $p['id'] ?? '' );
		};
		usort( $live, static function ( $a, $b ) use ( $key ) {
			return strcmp( $key( $a ), $key( $b ) );
		} );
		return $live;
	}

	/**
	 * What an invoice's customer is told is paid and owed; the page, the PDF and the email all ask here, so they never
	 * disagree.
	 *
	 *   'desk'    the desk's own figures: while the desk is the only one that knows of the invoice; and for one that came from
	 *             the billing system, while a copy read within the last day still says what it said then
	 *   'fb'      the billing system's balance from this site's saved copy: only a whole and recent copy that agrees with every
	 *             payment the desk knows of
	 *   'unsure'  anything else: no figure is shown, and the customer is asked to call
	 *
	 * { state, paid, due, before, other, why? } in minor units. before: what the billing system had when the invoice came onto
	 * the desk; other: money it has beyond that and the desk's payments; why ('unsure' only, for the desk's screen): 'differs'
	 * (the copy does not have what the desk has) or 'cannot' (there was nothing sure to compare).
	 */
	public static function balance( array $row, array $body, array $pays ): array {
		$live = self::live_pays( $pays );
		$here = 0;
		$last = 0;       // when the last of them reached the billing system
		$in   = 0;       // how many are there
		$odd  = false;   // one that may or may not be there
		foreach ( $live as $p ) {
			$here += (int) $p['amount_cents'];
			$state = (string) ( $p['fb_state'] ?? 'waiting' );
			if ( 'done' === $state ) {
				$in++;
				$at   = strtotime( (string) ( $p['fb_at'] ?? '' ) );
				$last = max( $last, false === $at ? PHP_INT_MAX : $at );   // no time to compare with: never "read after it"
			} elseif ( 'waiting' !== $state || ! empty( $p['fb_checked'] ) ) {
				$odd = true;
			}
		}
		$old   = self::is_linked_row( $row ) && class_exists( 'ZEST_Desk_Old' ) ? ZEST_Desk_Old::old_of_body( $body ) : null;
		$owing = 0;
		if ( null !== $old ) {
			$total  = (int) ( $old['amount_cents'] ?? 0 );
			$before = max( 0, (int) ( $old['paid_before_cents'] ?? 0 ) );
			$owing  = max( 0, (int) ( $old['outstanding_cents'] ?? 0 ) );
			$due    = max( 0, $owing - $here );
			$fb_id  = 'invoice' === (string) ( $old['kind'] ?? '' ) ? (string) $old['id'] : '';
		} else {
			$total  = self::doc_total( (array) ( $body['lines'] ?? array() ) );
			$before = 0;
			$due    = max( 0, $total - $here );
			$fb_id  = self::fb_id_ok( $row['fb_id'] ?? '' ) ? (string) $row['fb_id'] : '';
		}
		$desk   = array( 'state' => 'desk', 'paid' => $before + $here, 'due' => $due, 'before' => $before, 'other' => 0 );
		$differ = array( 'state' => 'unsure', 'why' => 'differs' ) + $desk;
		$cannot = array( 'state' => 'unsure', 'why' => 'cannot' ) + $desk;
		$state  = (string) ( $row['fb_state'] ?? '' );
		if ( null === $old && in_array( $state, array( 'waiting', 'sending', 'void' ), true ) && empty( $row['fb_checked'] ) ) {
			return $desk;   // the billing system never had it (or gets it this very minute): the desk's figures are the record
		}
		if ( $odd || '' === $fb_id || ( null === $old && 'done' !== $state ) || ! method_exists( 'ZEST_Desk_Old', 'fb_balance' ) ) {
			return $cannot;
		}
		$unread = false;
		$fb     = ZEST_Desk_Old::fb_balance( $fb_id, $unread );
		if ( $unread ) {
			return $cannot;
		}
		if ( null === $fb ) {
			return $differ;   // no copy, deleted there, or the site's copies disagree
		}
		if ( null !== $old && 0 === $in && $fb['total'] === $total && $fb['paid'] === $before && $fb['owed'] === $owing ) {
			return ! isset( $fb['fresh'] ) || $fb['fresh'] ? $desk : $cannot;   // as it came onto the desk, less what was paid here since; an older copy cannot say so
		}
		if ( ! $fb['whole'] || $fb['read_at'] < time() - self::FB_MAX_AGE_S || $fb['read_at'] > time() + self::FB_AHEAD_S ) {
			return $cannot;   // read too long ago to be today's balance, by a wrong clock, or not the whole copy
		}
		if ( $fb['total'] !== $total || count( $live ) !== $in || abs( $fb['total'] - $fb['paid'] - $fb['owed'] ) > 1 || $fb['paid'] < $before + $here || ( $in > 0 && $fb['read_at'] < $last ) ) {
			return $differ;   // another total, a payment not there yet, or a copy read before the last of them got there
		}
		return array( 'state' => 'fb', 'paid' => $fb['paid'], 'due' => $fb['owed'], 'before' => $before, 'other' => $fb['paid'] - $before - $here );
	}

	/** An invoice whose balance the customer is asked to call for. */
	private static function unsure( array $doc ): bool {
		return 'invoice' === ( $doc['kind'] ?? '' ) && 'unsure' === (string) ( $doc['balance']['state'] ?? '' );
	}

	/**
	 * An invoice's money as its page and PDF say it (customer_doc()'s document): `rows` [ [date, how, amount] ] of what was
	 * received, `balance` the sentence, `unsure`, `how` [ [label:, text] ] and `note` (while something is owed).
	 */
	public static function money_words( array $doc ): array {
		$b     = (array) ( $doc['balance'] ?? array() ) + array( 'state' => 'unsure', 'paid' => 0, 'due' => 0, 'before' => 0, 'other' => 0 );
		$shown = static function ( int $c ): string {
			return self::dollars( ZEST_Docs_Gate::money( $c ) );
		};
		$rows  = array();
		if ( $b['before'] > 0 ) {
			$rows[] = array( '', ZEST_Desk_Words::say( 'PAID_BEFORE' ), $shown( $b['before'] ) );
		}
		foreach ( (array) ( $doc['received'] ?? array() ) as $p ) {
			$how    = self::pay_method( (string) $p['method'] );
			$rows[] = array( self::long_date( (string) $p['paid_on'] ), null === $how ? '' : $how['said'], $shown( (int) $p['amount_cents'] ) );
		}
		if ( 'fb' === $b['state'] && $b['other'] > 0 ) {
			$rows[] = array( '', ZEST_Desk_Words::say( 'PAID_OTHER' ), $shown( $b['other'] ) );
		}
		$unsure = 'unsure' === $b['state'];
		$total  = (int) ZEST_Docs_Gate::cents( (string) ( $doc['totals']['total'] ?? '0' ) );
		if ( $unsure ) {
			$says = ZEST_Desk_Words::phone( ZEST_Desk_Words::say( 'UNSURE' ), ZEST_Desk_Words::say( 'UNSURE_NO' ), self::phone() );
		} else {
			$says = $total > 0 && $b['due'] <= 0 ? ZEST_Desk_Words::say( 'PAID_FULL' ) : sprintf( ZEST_Desk_Words::say( 'BALANCE' ), $shown( $b['due'] ) );
		}
		$how = array();
		foreach ( ! $unsure && $b['due'] > 0 ? self::how_to_pay() : array() as $r ) {
			$how[] = array( rtrim( $r['label'], ': ' ) . ':', (string) preg_replace( '/\s*,?\s*\n\s*/', ', ', $r['text'] ) );
		}
		return array(
			'rows'    => $rows,
			'balance' => $says,
			'unsure'  => $unsure,
			'how'     => $how,
			'note'    => $how ? sprintf( ZEST_Desk_Words::say( 'PAY_NOTE' ), (string) $doc['number'] ) : '',
		);
	}

	/**
	 * Is this invoice held back from its customer (no "How to pay", no PDF): it surely asks for a deposit over the region's
	 * limit, by the check Email makes, or that could not be checked?
	 */
	public static function invoice_held( array $row, array $body ): bool {
		if ( 'invoice' !== ( $row['kind'] ?? '' ) || ! class_exists( 'ZEST_Desk_Paper' ) ) {
			return false;
		}
		$number = (string) ( $row['number'] ?? '' );
		try {
			if ( self::is_linked_row( $row ) ) {
				$old  = class_exists( 'ZEST_Desk_Old' ) ? ZEST_Desk_Old::old_of_body( $body ) : null;
				$copy = null !== $old ? ZEST_Desk_Old::inv_copy( (string) $old['id'] ) : null;
				if ( null === $copy ) {
					return true;
				}
				$number                          = (string) ( $old['number'] ?? '' );
				list( $job, $estimate, $unread ) = self::old_invoice_job( $copy );
			} else {
				list( $job, $estimate, $unread ) = self::job_of_stored( $row, $body );
			}
			return $unread || ! empty( ZEST_Desk_Paper::findings( 'invoice', $number, $body, $job, $estimate )['blocking'] );
		} catch ( \Throwable $e ) {
			self::log( 'the deposit wording of ' . self::safe_number( $number ) . ' could not be checked (' . get_class( $e ) . '); its customer sees no "How to pay" and no PDF.' );
			return true;
		}
	}

	/* ------------------------------------------------------------------ words and figures every drawing shares */

	/** "1234.5" as the business writes money: "$1,234.50". */
	public static function dollars( string $money ): string {
		return self::shown_money( (float) $money );
	}

	/** A quantity as the business writes it: "1.5", or "1,5" with a decimal comma. */
	private static function shown_qty( $qty ): string {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'typed_number' ) ? ZDZ_Business_Profile::typed_number( $qty ) : (string) $qty;
	}

	/** A date (YYYY-MM-DD) in the business's short form, two digits each, as printed paperwork writes it. */
	private static function short_date( string $ymd ): string {
		$d = self::real_date( $ymd );
		return $d ? $d->format( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format( true ) : 'm/d/Y' ) : $ymd;
	}

	/** "Due January 5, 2027", or '' for a document without a due date. */
	private static function due_on( array $doc ): string {
		$d = 'invoice' === $doc['kind'] ? self::long_date( (string) ( $doc['due_date'] ?? '' ) ) : '';
		/* translators: %s: a date */
		return '' !== $d ? sprintf( __( 'Due %s', 'zorderz' ), $d ) : '';
	}

	/** A PDF is being written: a word of the business's own that its fonts cannot print gives way to the app's. */
	private static $for_pdf = false;

	/** The business's own word for this place on its paper (ZEST_Paper_Words), else the words given. */
	private static function word( string $key, string $else ): string {
		$own = class_exists( 'ZEST_Paper_Words' ) ? ZEST_Paper_Words::own( $key, $else ) : $else;
		return $own !== $else && self::$for_pdf && '' !== ZEST_Desk_Pdf::cannot_print( $own ) ? $else : $own;
	}

	private static function noun( array $doc ): string {
		return 'invoice' === $doc['kind'] ? self::word( 'invoice', __( 'Invoice', 'zorderz' ) ) : self::word( 'estimate', __( 'Estimate', 'zorderz' ) );
	}

	/** "Invoice DESK-I-0105-ABCD from Example Co": an email's subject, a PDF's title. */
	private static function title( array $doc ): string {
		$biz = self::business_name();
		if ( '' === $biz ) {
			return self::noun( $doc ) . ' ' . $doc['number'];
		}
		$inv = 'invoice' === $doc['kind'];
		if ( self::noun( $doc ) !== ( $inv ? __( 'Invoice', 'zorderz' ) : __( 'Estimate', 'zorderz' ) ) ) {
			return self::noun( $doc ) . ' ' . $doc['number'] . ', ' . $biz;   // a noun of the business's own fits no sentence of the app's
		}
		if ( $inv ) {
			/* translators: 1: a number, 2: the company */
			return sprintf( __( 'Invoice %1$s from %2$s', 'zorderz' ), $doc['number'], $biz );
		}
		/* translators: 1: a number, 2: the company */
		return sprintf( __( 'Estimate %1$s from %2$s', 'zorderz' ), $doc['number'], $biz );
	}

	/** What stands above the number on a paper. */
	private static function number_label( array $doc ): string {
		$inv = 'invoice' === $doc['kind'];
		if ( ! empty( $doc['temporary'] ) ) {
			return $inv ? __( 'Temporary invoice number', 'zorderz' ) : __( 'Temporary estimate number', 'zorderz' );
		}
		return $inv ? self::word( 'invoice_number', __( 'Invoice number', 'zorderz' ) ) : self::word( 'estimate_number', __( 'Estimate number', 'zorderz' ) );
	}

	/** The sentence about a temporary number, while the document has one: '' otherwise. */
	public static function temp_note( array $doc ): string {
		if ( empty( $doc['temporary'] ) ) {
			return '';
		}
		return 'invoice' === ( $doc['kind'] ?? '' )
			? __( 'This invoice number is temporary and will change when our records update. The invoice is the same either way.', 'zorderz' )
			: __( 'This estimate number is temporary and will change when our records update. The estimate is the same either way.', 'zorderz' );
	}

	/** A total's label with a place for the currency code: the app's own, or the business's word for it and the code in brackets. */
	private static function with_currency( string $key, string $else ): string {
		$own = self::word( $key, '' );
		return '' === $own ? $else : str_replace( '%', '%%', $own ) . ' (%s)';
	}

	/** The totals as every drawing lists them: [ [ label, money, strong ] ]. */
	private static function totals_rows( array $doc ): array {
		$t    = $doc['totals'];
		$rows = array( array( self::word( 'subtotal', __( 'Subtotal', 'zorderz' ) ), self::dollars( $t['subtotal'] ), false ) );
		if ( ! empty( $t['taxes'] ) ) {   // the app's own: a line for each
			foreach ( $t['taxes'] as $tax ) {
				$rows[] = array( $tax['label'], self::dollars( $tax['amount'] ), false );
			}
		} elseif ( ! empty( $doc['linked'] ) ) {   // the billing system's own discount and tax, so its lines add up to its total
			if ( '0.00' !== $t['discount'] ) {
				$rows[] = array( self::word( 'discount', __( 'Discount', 'zorderz' ) ), self::dollars( '-' . $t['discount'] ), false );
			}
			if ( '0.00' !== $t['tax'] ) {
				$rows[] = array( '-' === $t['tax'][0] ? __( 'Adjustment', 'zorderz' ) : self::word( 'tax', __( 'Tax', 'zorderz' ) ), self::dollars( $t['tax'] ), false );
			}
		}
		$money = self::currency();
		if ( 'invoice' !== $doc['kind'] ) {
			/* translators: %s: a currency code */
			$rows[] = array( sprintf( self::with_currency( 'estimate_total', __( 'Estimate Total (%s)', 'zorderz' ) ), $money ), self::dollars( $t['total'] ), true );
			return $rows;
		}
		$unsure = self::unsure( $doc );
		$rows[] = array( self::word( 'total', __( 'Total', 'zorderz' ) ), self::dollars( $t['total'] ), $unsure );
		if ( ! $unsure ) {
			$rows[] = array( self::word( 'amount_paid', __( 'Amount Paid', 'zorderz' ) ), self::dollars( $t['paid'] ), false );
			/* translators: %s: a currency code */
			$rows[] = array( sprintf( self::with_currency( 'amount_due', __( 'Amount Due (%s)', 'zorderz' ) ), $money ), self::dollars( $t['due'] ), true );
		}
		return $rows;
	}

	/* ------------------------------------------------------------------ the PDF */

	/** Every word of a document as its PDF prints it (ZEST_Desk_Pdf::make()): the paper's own words and figures. */
	private static function pdf_sheet( array $doc ): array {
		self::$for_pdf = true;
		try {
			return self::pdf_words( $doc ) + ( class_exists( 'ZEST_Paper_Words' ) && ZEST_Paper_Words::mine() ? array( 'lang' => ZEST_Paper_Words::lang() ) : array() );
		} finally {
			self::$for_pdf = false;
		}
	}

	private static function pdf_words( array $doc ): array {
		$inv    = 'invoice' === $doc['kind'];
		$money  = $inv ? self::money_words( $doc ) : array( 'rows' => array(), 'balance' => '', 'unsure' => false, 'how' => array(), 'note' => '' );
		$totals = self::totals_rows( $doc );
		$last   = end( $totals );
		$due_on = self::due_on( $doc );
		$dates  = array( array( $inv ? self::word( 'date_of_issue', __( 'Date of Issue', 'zorderz' ) ) : self::word( 'estimate_date', __( 'Estimate Date', 'zorderz' ) ), self::short_date( $doc['issued'] ), false ) );
		$refs   = array( array( self::number_label( $doc ), (string) $doc['number'], true ) );
		$lines  = array();
		foreach ( $doc['lines'] as $l ) {
			$lines[] = array( $l['name'], $l['description'], self::dollars( $l['rate'] ), self::shown_qty( $l['qty'] ), self::dollars( $l['amount'] ) );
		}
		$at = $inv ? false : strtotime( (string) ( $doc['approved_at'] ?? '' ) );
		return array(
			'title'       => self::title( $doc ),
			'noun'        => self::noun( $doc ),
			'number'      => (string) $doc['number'],
			'logo'        => self::logo_file(),
			'biz'         => self::business(),
			'to_label'    => $inv ? self::word( 'billed_to', __( 'Billed To', 'zorderz' ) ) : self::word( 'prepared_for', __( 'Prepared For', 'zorderz' ) ),
			'to'          => self::billed_lines( $doc['customer'] ),
			'ship_label'  => self::word( 'ship_to', __( 'Ship To', 'zorderz' ) ),
			'ship'        => self::ship_lines( $doc['customer'] ),
			'dates'       => '' !== $due_on ? array_merge( $dates, array( array( '', $due_on, true ) ) ) : $dates,
			'refs'        => '' !== $doc['reference'] ? array_merge( $refs, array( array( self::word( 'reference', __( 'Reference', 'zorderz' ) ), $doc['reference'], false ) ) ) : $refs,
			'big'         => $money['unsure'] ? null : array( $last[0], $last[1] ),
			'small'       => self::temp_note( $doc ),
			'cols'        => array( self::word( 'description', __( 'Description', 'zorderz' ) ), self::word( 'rate', __( 'Rate', 'zorderz' ) ), self::word( 'qty', __( 'Qty', 'zorderz' ) ), self::word( 'line_total', __( 'Line Total', 'zorderz' ) ) ),
			'lines'       => $lines,
			'totals'      => $totals,
			'totals_note' => $money['unsure'] ? $money['balance'] : '',   // where the paper says it, once
			'approved'    => $at ? sprintf( ZEST_Desk_Words::say( 'APPROVED_ON' ), self::long_date( self::day( 'Y-m-d', $at ) ) ) : '',
			'pays_label'  => ZEST_Desk_Words::say( 'PAID_LIST' ),
			'pays'        => $money['rows'],
			'balance'     => $money['unsure'] ? '' : $money['balance'],
			'how_label'   => ZEST_Desk_Words::say( 'PAY_HEAD' ),
			'how'         => $money['how'],
			'how_note'    => $money['note'],
			'notes_label' => self::word( 'notes', __( 'Notes', 'zorderz' ) ),
			'notes'       => (string) $doc['notes'],
			'terms_label' => self::word( 'terms', __( 'Terms', 'zorderz' ) ),
			'terms'       => (string) $doc['terms'],
		);
	}

	/**
	 * The PDF of customer_doc()'s document: { ok, pdf, filename }, or { ok: false, why, char? }. The customer's page and the
	 * desk's button both ask here, so the two files are the same.
	 */
	public static function customer_pdf( array $doc ): array {
		if ( self::$unchecked || ! class_exists( 'ZEST_Desk_Pdf' ) ) {
			return array( 'ok' => false, 'why' => 'error' );
		}
		$r = ZEST_Desk_Pdf::make( self::pdf_sheet( $doc ) );
		if ( ! empty( $r['ok'] ) ) {
			$r['filename'] = sprintf( ZEST_Desk_Words::say( 'FILE' ), 'invoice' === $doc['kind'] ? 'Invoice' : 'Estimate', trim( (string) preg_replace( '/[^A-Za-z0-9]+/', '-', (string) $doc['number'] ), '-' ) );
		}
		return $r;
	}

	/* ------------------------------------------------------------------ the email */

	/** The words of the email's one button, and of its link in plain text ($plain). */
	private static function link_words( array $doc, bool $plain = false ): string {
		if ( 'invoice' === $doc['kind'] ) {
			return ZEST_Desk_Words::say( $plain ? 'EMAIL_LINK' : 'EMAIL_BUTTON' );
		}
		$approved = '' !== (string) ( $doc['approved_at'] ?? '' );
		if ( $plain ) {
			return $approved ? __( 'View your approved estimate:', 'zorderz' ) : __( 'View and approve your estimate:', 'zorderz' );
		}
		return $approved ? __( 'View your approved estimate', 'zorderz' ) : __( 'View and approve estimate', 'zorderz' );
	}

	private static function pay_sentence(): string {
		$phone = self::phone();
		/* translators: %s: the company phone */
		return '' !== $phone ? sprintf( __( 'To pay, reply to this email or call us at %s.', 'zorderz' ), $phone ) : __( 'To pay, reply to this email or call us.', 'zorderz' );
	}

	/** A sentence, escaped, whose company phone is never broken over two lines. */
	private static function phone_whole( string $sentence ): string {
		$say   = esc_html( $sentence );
		$phone = esc_html( self::phone() );
		return '' !== $phone ? str_replace( $phone, '<span style="white-space:nowrap;">' . $phone . '</span>', $say ) : $say;
	}

	/**
	 * The customer's email: the document as its paper has it, inline styles only (a mail program reads no theme colours).
	 * One link at most, the button to this site's own page for the document ($link, from customer_link()); no picture and no
	 * other address of the app's own, so nothing in it sends it to spam. A question is a reply, which reaches the person who
	 * sent it.
	 */
	public static function email_html( array $doc, string $message, string $sender, array $biz, string $link = '' ): string {
		$inv = 'invoice' === $doc['kind'];
		$h   = '<!DOCTYPE html><html><body style="margin:0;padding:24px;background:rgb(243,244,246);">';
		$h  .= '<div style="max-width:780px;margin:0 auto;background:rgb(255,255,255);padding:32px;border-radius:6px;font:14px/18px Arial,Helvetica,sans-serif;color:rgb(31,41,55);">';
		if ( '' !== trim( $message ) ) {
			$h .= '<p style="margin:0 0 24px;white-space:pre-line;">' . esc_html( $message ) . '</p>';
		}
		if ( self::link_shape_ok( $link, $inv ? 'invoice' : 'estimate' ) ) {
			$h .= '<p style="margin:0 0 24px;"><a href="' . esc_url( $link ) . '" style="' . self::BUTTON_STYLE . '">' . esc_html( self::link_words( $doc ) ) . '</a></p>';
		}
		if ( self::unsure( $doc ) ) {
			$doc['unsure_words'] = ZEST_Desk_Words::phone( ZEST_Desk_Words::say( 'EMAIL_UNSURE' ), ZEST_Desk_Words::say( 'EMAIL_UNSURE_NO' ), self::phone() );
		}
		$h .= self::paper_html( $doc, $biz );
		if ( $inv ) {
			$h .= '<p style="margin:24px 0 0;">' . self::phone_whole( self::pay_sentence() ) . '</p>';
		}
		if ( '' !== $sender ) {
			/* translators: %s: a person's name */
			$h .= '<p style="margin:24px 0 0;color:rgb(75,85,99);">' . esc_html( sprintf( __( 'Sent by %s. Reply to this email to reach them.', 'zorderz' ), $sender ) ) . '</p>';
		}
		return $h . '</div></body></html>';
	}

	/** The same email as plain text: the message, the number and the total, the link alone on its line, who sent it. */
	private static function email_text( array $doc, string $message, string $sender, string $link ): string {
		$inv = 'invoice' === $doc['kind'];
		$t   = '' !== trim( $message ) ? array( trim( $message ), '' ) : array();
		$t[] = self::title( $doc );
		if ( self::unsure( $doc ) ) {
			$t[] = ZEST_Desk_Words::phone( ZEST_Desk_Words::say( 'EMAIL_UNSURE' ), ZEST_Desk_Words::say( 'EMAIL_UNSURE_NO' ), self::phone() );
		} elseif ( $inv ) {
			/* translators: %s: an amount of money */
			$t[] = sprintf( __( 'Amount due: %s', 'zorderz' ), self::dollars( $doc['totals']['due'] ) );
		} else {
			/* translators: %s: an amount of money */
			$t[] = sprintf( __( 'Estimate total: %s', 'zorderz' ), self::dollars( $doc['totals']['total'] ) );
		}
		$t = array_merge( $t, self::filled( array( self::due_on( $doc ), self::temp_note( $doc ) ) ) );
		if ( '' !== $link ) {
			array_push( $t, '', self::link_words( $doc, true ), $link );
		}
		if ( $inv ) {
			array_push( $t, '', self::pay_sentence() );
		}
		if ( '' !== $sender ) {
			/* translators: %s: a person's name */
			array_push( $t, '', sprintf( __( 'Sent by %s.', 'zorderz' ), $sender ) );
		}
		return implode( "\n", $t );
	}

	/**
	 * The document itself, as the email and the customer's page draw it: the company, whom it is for, the dates, the number,
	 * the reference, the lines, the totals, notes and terms. Every value is escaped; $doc is already cut of codes. $logo: the
	 * logo's address, above the company's line (the customer's page only: an email carries no picture).
	 */
	public static function paper_html( array $doc, array $biz, string $logo = '' ): string {
		$inv   = 'invoice' === $doc['kind'];
		$font  = 'font:14px/18px Arial,Helvetica,sans-serif;color:rgb(31,41,55);';
		$td    = 'padding:8px 6px;border-bottom:1px solid rgb(229,231,235);vertical-align:top;' . $font;
		$th    = 'padding:8px 6px;border-bottom:2px solid rgb(17,24,39);text-align:left;font:bold 12px/16px Arial,Helvetica,sans-serif;color:rgb(55,65,81);';
		$tag   = static function ( string $words, string $more = '' ): string {
			return '<div style="color:rgb(107,114,128);font-size:12px;' . $more . '">' . esc_html( $words ) . '</div>';
		};
		$rows  = static function ( array $lines ): string {
			return implode( '', array_map( static function ( $l ) {
				return '<div>' . esc_html( (string) $l ) . '</div>';
			}, $lines ) );
		};
		$right = 'text-align:right;';

		$h = '';
		if ( '' !== $logo ) {
			$h .= '<img src="' . esc_url( $logo ) . '" alt="' . esc_attr( self::logo_alt() ) . '" style="display:block;max-width:300px;max-width:min(300px,100%);max-height:170px;width:auto;height:auto;border:0;margin:0 0 16px;">';
		}
		$h .= '<table role="presentation" width="100%" style="border-collapse:collapse;"><tr><td style="vertical-align:top;">';
		$h .= '<div style="font:bold 18px/22px Arial,Helvetica,sans-serif;">' . esc_html( (string) ( $biz['name'] ?? '' ) ) . '</div>';
		foreach ( (array) ( $biz['lines'] ?? array() ) as $l ) {
			$h .= '<div style="color:rgb(75,85,99);">' . esc_html( (string) $l ) . '</div>';
		}
		$h .= '</td><td style="vertical-align:top;text-align:right;"><div style="font:bold 22px/26px Arial,Helvetica,sans-serif;">' . esc_html( self::noun( $doc ) ) . '</div></td></tr></table>';

		$h   .= '<table role="presentation" width="100%" style="border-collapse:collapse;margin-top:24px;"><tr><td style="vertical-align:top;width:50%;">';
		$h   .= $tag( $inv ? self::word( 'billed_to', __( 'Billed To', 'zorderz' ) ) : self::word( 'prepared_for', __( 'Prepared For', 'zorderz' ) ) ) . $rows( self::billed_lines( $doc['customer'] ) );
		$ship = self::ship_lines( $doc['customer'] );
		if ( $ship ) {
			$h .= $tag( self::word( 'ship_to', __( 'Ship To', 'zorderz' ) ), 'margin-top:8px;' ) . $rows( $ship );
		}
		$h     .= '</td><td style="vertical-align:top;">';
		$h     .= $tag( $inv ? self::word( 'date_of_issue', __( 'Date of Issue', 'zorderz' ) ) : self::word( 'estimate_date', __( 'Estimate Date', 'zorderz' ) ) ) . $rows( array( self::short_date( (string) $doc['issued'] ) ) );
		$due_on = self::due_on( $doc );
		if ( '' !== $due_on ) {
			$h .= '<div style="font-weight:bold;margin-top:8px;">' . esc_html( $due_on ) . '</div>';
		}
		$h .= $tag( self::number_label( $doc ), 'margin-top:8px;' ) . '<div style="font-weight:bold;">' . esc_html( (string) $doc['number'] ) . '</div>';
		if ( '' !== $doc['reference'] ) {
			$h .= $tag( self::word( 'reference', __( 'Reference', 'zorderz' ) ), 'margin-top:8px;' ) . $rows( array( $doc['reference'] ) );
		}
		$h   .= '</td></tr></table>';
		$note = self::temp_note( $doc );
		if ( '' !== $note ) {
			$h .= '<p style="margin:12px 0 0;color:rgb(107,114,128);font-size:12px;">' . esc_html( $note ) . '</p>';
		}

		$h .= '<table role="presentation" width="100%" style="border-collapse:collapse;margin-top:24px;"><tr>'
			. '<th style="' . $th . '">' . esc_html( self::word( 'description', __( 'Description', 'zorderz' ) ) ) . '</th>'
			. '<th style="' . $th . $right . '">' . esc_html( self::word( 'rate', __( 'Rate', 'zorderz' ) ) ) . '</th>'
			. '<th style="' . $th . $right . '">' . esc_html( self::word( 'qty', __( 'Qty', 'zorderz' ) ) ) . '</th>'
			. '<th style="' . $th . $right . '">' . esc_html( self::word( 'line_total', __( 'Line Total', 'zorderz' ) ) ) . '</th></tr>';
		foreach ( $doc['lines'] as $l ) {
			$h .= '<tr><td style="' . $td . '"><div style="font-weight:bold;">' . esc_html( $l['name'] ) . '</div>'
				. ( '' !== $l['description'] ? '<div style="color:rgb(75,85,99);white-space:pre-line;">' . esc_html( $l['description'] ) . '</div>' : '' ) . '</td>';
			foreach ( array( self::dollars( $l['rate'] ), self::shown_qty( $l['qty'] ), self::dollars( $l['amount'] ) ) as $v ) {
				$h .= '<td style="' . $td . $right . '">' . esc_html( (string) $v ) . '</td>';
			}
			$h .= '</tr>';
		}
		$h .= '</table>';

		$h .= '<table role="presentation" width="100%" style="border-collapse:collapse;margin-top:12px;">';
		foreach ( self::totals_rows( $doc ) as $r ) {
			$h .= '<tr><td style="padding:4px 6px;text-align:right;' . ( $r[2] ? 'font-weight:bold;color:rgb(17,24,39);' : 'color:rgb(75,85,99);' ) . '">' . esc_html( $r[0] ) . '</td>'
				. '<td style="padding:4px 6px;text-align:right;width:140px;' . ( $r[2] ? 'font-weight:bold;' : '' ) . '">' . esc_html( $r[1] ) . '</td></tr>';
		}
		if ( self::unsure( $doc ) ) {   // the sentence where the balance would be
			$say = (string) ( $doc['unsure_words'] ?? ZEST_Desk_Words::phone( ZEST_Desk_Words::say( 'UNSURE' ), ZEST_Desk_Words::say( 'UNSURE_NO' ), self::phone() ) );
			$h  .= '<tr><td colspan="2" style="padding:8px 6px 4px;text-align:right;font-weight:bold;">' . self::phone_whole( $say ) . '</td></tr>';
		}
		$h .= '</table>';

		foreach ( array( array( self::word( 'notes', __( 'Notes', 'zorderz' ) ), $doc['notes'], '24px' ), array( self::word( 'terms', __( 'Terms', 'zorderz' ) ), $doc['terms'], '16px' ) ) as $part ) {
			if ( '' !== $part[1] ) {
				$h .= '<div style="margin-top:' . $part[2] . ';">' . $tag( $part[0] ) . '<div style="white-space:pre-line;">' . esc_html( $part[1] ) . '</div></div>';
			}
		}
		return $h;
	}
}
