<?php
/**
 * ZEST_Own_Mail - an estimate emailed by this site itself, for a business that has nothing else to send it with.
 *
 *   offered( row )       no billing system is connected, the Document desk is off, and the estimate is only on this site:
 *                        where another way to send exists, that one sends
 *   letter( row, uid )   the email as it would go: to whom, from whom, the words, and what is attached. Shown before a press
 *   send( row, uid )     the same letter through the site's own mail (wp_mail)
 *   pdf( doc )           the paper as a PDF file (ZEST_Desk_Pdf), also at /?zest_doc=<id>&pdf=1
 *   compose(), deliver() the envelope and the sending, which the site's own invoices use too (ZEST_Own_Invoice)
 *   words()              a few words to a customer without a paper: the day of a visit (Jobs)
 *   again( sent )        did it go out a day ago or earlier? Then the next one asks, for somebody who works alone
 *
 * Who may send which copy is decided before it comes here, as for every other way (ZEST_Approve::send()): only the copy
 * that was approved, once in a minute, never by itself. The customer's address is the one on the estimate, never one from
 * the request. The PDF is attached; where its two fonts lack a letter of the paper, the printed page is the email instead.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Own_Mail {

	/** @var callable|null ( to, subject, body, headers, attachments: name => path ) => bool, in place of wp_mail() (tests) */
	public static $mailer = null;

	public static function init(): void {
		add_action( 'wp_ajax_zest_mail_preview', array( __CLASS__, 'ajax_preview' ) );
		add_filter( 'zest_mail_of', array( __CLASS__, 'mail_of' ), 10, 2 );
	}

	/** Filter zest_mail_of: the address of an estimate's customer, or ''. */
	public static function mail_of( $mail, $id = 0 ): string {
		$row = (int) $id > 0 ? ZEST_Access::row( (int) $id ) : null;
		return is_array( $row ) ? ZEST_FreshBooks::clean_email( $row['customer_email'] ?? '' ) : (string) $mail;
	}

	/** For somebody who works alone: the customer has had it for a day or more, so what goes now is a question, as in a text (ZEST_Own_Text). $sent as it is kept (UTC). */
	public static function again( string $sent ): bool {
		$at = '' !== $sent && ZEST_Sheet::alone() ? strtotime( $sent . ' UTC' ) : false;
		return $at && time() - $at >= DAY_IN_SECONDS;
	}

	public static function offered( array $row ): bool {
		return 'estimate' === (string) ( $row['doc_type'] ?? 'estimate' ) && '' === (string) ( $row['billing_doc_id'] ?? '' ) && ! ZEST_Access::is_pv_test( $row )
			&& ! ZEST_FreshBooks::is_configured() && ! ( class_exists( 'ZEST_Desk' ) && ZEST_Desk::on() );
	}

	/** The paper as a PDF: { ok, pdf, name } or { ok: false }. $doc as ZEST_Doc_Renderer takes it. */
	public static function pdf( array $doc ): array {
		$r = class_exists( 'ZEST_Desk_Pdf' ) ? ZEST_Desk_Pdf::make( ZEST_Doc_Renderer::sheet( $doc ) ) : array( 'ok' => false );
		if ( empty( $r['ok'] ) ) {
			return array( 'ok' => false );
		}
		return array( 'ok' => true, 'pdf' => (string) $r['pdf'], 'name' => self::file_name( $doc ) );
	}

	/** What a paper's file is called: "Estimate-EST-0001.pdf". Letters, digits, and hyphens alone. */
	public static function file_name( array $doc ): string {
		$no = trim( (string) preg_replace( '/[^A-Za-z0-9]+/', '-', (string) ( $doc['number'] ?? '' ) ), '-' );
		return ( 'invoice' === ( $doc['kind'] ?? '' ) ? 'Invoice-' : 'Estimate-' ) . $no . '.pdf';
	}

	/** One line of a header: nothing that could begin another one, or an address. */
	private static function bare( string $s ): string {
		return trim( (string) preg_replace( '/[\x00-\x1F\x7F"<>,;]+/', ' ', $s ) );
	}

	/**
	 * The email as it would go.
	 *
	 * @return array{to:string, from_name:string, from:string, reply:string, subject:string, text:string, html:string, file:string, bytes:string}
	 *         file: the attached PDF's name, '' when the page itself is the email (html).
	 */
	public static function letter( array $row, int $uid ): array {
		$asks = self::again( (string) ( $row['sent_at'] ?? '' ) ) && empty( $row['accepted_at'] );
		return self::compose( ZEST_Doc_Renderer::from_estimate_row( $row ), $row['customer_email'] ?? '', (string) ( $row['customer_name'] ?? '' ), $uid, ( $asks ? array(
			/* translators: 1: an estimate's number, 2: the business's name */
			'attached' => __( 'Did you have a chance to look at your estimate #%1$s from %2$s? It is attached once more.', 'zorderz' ),
			/* translators: 1: an estimate's number, 2: the business's name */
			'inside'   => __( 'Did you have a chance to look at your estimate #%1$s from %2$s? Here it is once more.', 'zorderz' ),
		) : array() ) + array(
			/* translators: 1: an estimate's number, 2: the business's name */
			'subject'  => __( 'Estimate #%1$s from %2$s', 'zorderz' ),
			/* translators: 1: an estimate's number, 2: the business's name */
			'attached' => __( 'Your estimate #%1$s from %2$s is attached.', 'zorderz' ),
			/* translators: 1: an estimate's number, 2: the business's name */
			'inside'   => __( 'Here is your estimate #%1$s from %2$s.', 'zorderz' ),
			/* translators: %s: a phone number */
			'call'     => __( 'To go ahead, or if you have a question, answer this email or call %s.', 'zorderz' ),
			'answer'   => __( 'To go ahead, or if you have a question, answer this email.', 'zorderz' ),
		) );
	}

	/**
	 * One paper in one email. $say: { subject, attached, inside: with the number and the business's name in them; call: with the
	 * phone number; answer: without one; more: a sentence of its own, or none }.
	 *
	 * @param mixed $email the customer's address, as it is kept
	 */
	public static function compose( array $doc, $email, string $to, int $uid, array $say ): array {
		$pdf   = self::pdf( $doc );
		$from  = self::from( $uid );
		$name  = $from['from_name'];
		$phone = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::get( 'contact.phone', '' ) ) : '';
		$no    = (string) $doc['number'];
		$to    = class_exists( 'ZEST_Sheet' ) && ZEST_Sheet::alone() && class_exists( 'ZEST_Greeting' ) && '' === ZEST_Greeting::name( $to ) ? '' : trim( $to );   // "The Millers", "Blue house": nobody is greeted so
		$text  = array(
			/* translators: %s: a customer's name */
			'' !== $to ? sprintf( __( 'Hello %s,', 'zorderz' ), $to ) : __( 'Hello,', 'zorderz' ),
			trim( sprintf( $pdf['ok'] ? $say['attached'] : $say['inside'], $no, $name ) . ' ' . ( $say['more'] ?? '' ) ),
			'' !== $phone ? sprintf( $say['call'], $phone ) : $say['answer'],
			$name,
		);
		$text  = implode( "\n\n", array_filter( $text, 'strlen' ) );
		$html  = '';
		if ( ! $pdf['ok'] ) {
			$page = (string) preg_replace( '#<button class="printbtn".*?</button>#s', '', ZEST_Doc_Renderer::render_html( $doc ) );
			$html = (string) preg_replace_callback( '#<body>#', static function () use ( $text ) {
				return '<body><div style="max-width:820px;margin:24px auto 0;padding:0 40px;font-family:Helvetica,Arial,sans-serif;white-space:pre-line">' . esc_html( $text ) . '</div>';
			}, $page, 1 );
		}
		return $from + array(
			'to'        => class_exists( 'ZEST_FreshBooks' ) ? ZEST_FreshBooks::clean_email( $email ) : sanitize_email( (string) $email ),
			'subject'   => self::bare( sprintf( $say['subject'], $no, $name ) ),
			'text'      => $text,
			'html'      => $html,
			'file'      => $pdf['ok'] ? $pdf['name'] : '',
			'bytes'     => $pdf['ok'] ? $pdf['pdf'] : '',
		);
	}

	/** Whom it is from, and where an answer goes: { from_name, from, reply }. */
	private static function from( int $uid ): array {
		$from = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sender( 'documents' ) : array( 'name' => (string) get_bloginfo( 'name' ), 'email' => (string) get_option( 'admin_email' ) );
		$own  = class_exists( 'ZDZ_Business_Profile' ) ? sanitize_email( (string) ZDZ_Business_Profile::get( 'contact.email', '' ) ) : '';
		$who  = get_userdata( $uid );
		return array(
			'from_name' => self::bare( (string) $from['name'] ),
			'from'      => is_email( (string) $from['email'] ) ? (string) $from['email'] : '',
			'reply'     => ZDZ_Mail_Address::ok( $own ) ? $own : ( $who && ZDZ_Mail_Address::ok( $who->user_email ) ? (string) $who->user_email : '' ),
		);
	}

	/** A few words to a customer, without a paper: { ok, error }. The caller has checked who sends it and that the address is the customer's. */
	public static function words( string $to, string $subject, string $text, int $uid ): array {
		return self::deliver( self::from( $uid ) + array( 'to' => sanitize_email( $to ), 'subject' => sanitize_text_field( $subject ), 'text' => trim( $text ), 'html' => '', 'file' => '', 'bytes' => '' ) );
	}

	/** Emails it: { ok, error }. The caller has checked the person, the copy, and the last send. */
	public static function send( array $row, int $uid ): array {
		return self::deliver( self::letter( $row, $uid ) );
	}

	/** Sends one letter as letter() and compose() make it: { ok, error }. */
	public static function deliver( array $l ): array {
		if ( ! is_email( $l['to'] ) ) {
			return array( 'ok' => false, 'error' => __( 'There is no email address for the customer. Add it first.', 'zorderz' ) );
		}
		$head = array( 'Content-Type: ' . ( '' !== $l['html'] ? 'text/html' : 'text/plain' ) . '; charset=UTF-8' );
		if ( '' !== $l['from'] ) {
			$head[] = 'From: ' . ( '' !== $l['from_name'] ? $l['from_name'] . ' ' : '' ) . '<' . $l['from'] . '>';
		}
		$dir  = '';
		$file = '';
		$with = array();
		try {
			if ( '' !== $l['file'] ) {   // a mailer takes a file with its name: in a folder of its own, for the length of this send
				$dir  = rtrim( get_temp_dir(), '/' ) . '/zest-' . wp_generate_password( 20, false );
				$file = $dir . '/' . $l['file'];
				if ( ! mkdir( $dir, 0700 ) || false === file_put_contents( $file, $l['bytes'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- a file of this request alone, outside the uploads, gone below
					return array( 'ok' => false, 'error' => __( 'The PDF could not be put together just now, so nothing was sent. Try again in a minute.', 'zorderz' ) );
				}
				$with = array( $l['file'] => $file );
			}
			$body = '' !== $l['html'] ? $l['html'] : $l['text'];
			$ok   = ZDZ_Mail_Address::send( static function ( $reply ) use ( $l, $body, $head, $with ) {
				if ( '' !== $reply ) {
					$head[] = 'Reply-To: ' . $reply;
				}
				return null !== self::$mailer ? (bool) call_user_func( self::$mailer, $l['to'], $l['subject'], $body, $head, $with ) : (bool) wp_mail( $l['to'], $l['subject'], $body, $head, $with );
			}, $l['reply'] )['sent'];
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: a paper was not emailed (' . get_class( $e ) . ').' );   // never an address
			$ok = false;
		} finally {
			if ( '' !== $file && is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- the file made above
			}
			if ( '' !== $dir && is_dir( $dir ) ) {
				rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- the folder made above
			}
		}
		return array( 'ok' => $ok, 'error' => $ok ? '' : __( 'This website could not send the email. Its mail may not be set up: ask your web host, or print it and send it yourself. Nothing was marked as sent.', 'zorderz' ) );
	}

	/** zest_mail_preview { id }: the email before it goes. Nothing is sent or kept. */
	public static function ajax_preview(): void {
		list( $uid, $row ) = ZEST_Access::load_owned( 'id', true );
		if ( ! self::offered( $row ) ) {
			wp_send_json_error( array( 'message' => __( 'This estimate is sent another way.', 'zorderz' ) ) );
		}
		$l = self::letter( $row, $uid );
		wp_send_json_success( self::shown( $l, ! empty( ZEST_Access::field_permissions( $uid )['view_pricing'] ) ? home_url( '/?zest_doc=' . (int) $row['id'] . ( '' !== $l['file'] ? '&pdf=1' : '' ) ) : '' ) );
	}

	/** A letter as the page shows it before the press. $paper: where the paper itself can be looked at, or ''. */
	public static function shown( array $l, string $paper ): array {
		return array(
			'to'      => $l['to'],
			'from'    => trim( $l['from_name'] . ( '' !== $l['from'] ? ' <' . $l['from'] . '>' : '' ) ),
			'reply'   => $l['reply'],
			'subject' => $l['subject'],
			'text'    => $l['text'],
			'file'    => $l['file'],
			'paper'   => $paper,
		);
	}
}
