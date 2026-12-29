<?php
/**
 * ZANA_Surface — the chat page's own settings, handed to chat.js on zanaChat.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Surface {

	/**
	 * The admin-ajax actions behind the optional features the page reaches through admin-ajax (Privacy View's road and the
	 * Send press). The page posts one only when config() found it registered (a feature whose server side is not
	 * installed draws nothing), so no button posts to nothing.
	 */
	const OPTIONAL_AJAX = array(
		'memory' => array( 'zana_list_memories' ),
		'dm'     => array( 'zana_confirm_zim_dm' ),
	);

	/**
	 * The services behind the features the page reaches through REST: the class and method that answer each.
	 */
	const OPTIONAL_SERVICES = array(
		'memory'       => array( 'ZANA_REST_More', 'memory_list' ),
		'memoryDelete' => array( 'ZANA_REST_More', 'memory_delete' ),
		'memoryAdd'    => array( 'ZANA_REST_More', 'memory_add' ),
		'chatList'     => array( 'ZANA_Chat_List', 'rest_delete' ),
		'favorites'    => array( 'ZANA_Favorites', 'rest_add' ),
		'files'        => array( 'ZANA_Attach', 'rest_add' ),
		'compose'      => array( 'ZANA_REST_More', 'compose' ),
		'emailSent'    => array( 'ZANA_REST_More', 'email_sent' ),
		'emailRest'    => array( 'ZANA_REST_More', 'email_check' ),
		'notify'       => array( 'ZANA_REST_More', 'turn_notify' ),
		'mail'         => array( 'ZIB_REST', 'get_message' ),
		'docs'         => array( 'ZANA_Invoice_Doc', 'open' ),
		'docLink'      => array( 'ZANA_Invoice_Doc', 'link' ),
		'starters'     => array( 'ZANA_Starters', 'for_user' ),
	);

	/** Features that write or open records: never on the shared device, never for a Privacy View account. */
	const WRITES = array( 'memoryDelete', 'memoryAdd', 'chatList', 'favorites', 'files', 'compose', 'emailSent', 'emailRest', 'notify', 'mail', 'docs', 'docLink' );

	/** @var callable|null tests: function( string $kind ('ajax'|'service'), string $name, string $method ): bool */
	public static $probe = null;

	private static function answers( string $kind, string $name, string $method = '' ): bool {
		if ( is_callable( self::$probe ) ) {
			return (bool) call_user_func( self::$probe, $kind, $name, $method );
		}
		if ( 'ajax' === $kind ) {
			return function_exists( 'has_action' ) && false !== has_action( 'wp_ajax_' . $name );
		}
		return class_exists( $name ) && method_exists( $name, $method );
	}

	/**
	 * What the chat page needs besides its routes: which of its features this server answers, the starter questions, the
	 * hold's life for a Confirm card, and the words. A feature whose server side is not installed is off, so the page
	 * draws no button for it (never one that fails); a filter may turn one off but never on; the shared device gets no
	 * feature at all and a Privacy View account none that writes or opens records (it keeps its own sentences, read only,
	 * and its one direct-message partner). Where the business lets the shared device ask, it has its own starter questions
	 * (ZANA_Shared_Device) and still no feature. While a customer looks on ($customer, ZANA_Customer_View) the page has no feature
	 * and no starter question. The routes behind each feature check the person again on every call.
	 *
	 * Filters: zana_chat_features (array of booleans, per person), zana_chat_starters (the starter questions: the chat's
	 * own list for the person's role when that service is installed, else none), zana_chat_prompt_weights (question =>
	 * 0..1; a question nothing records yet can weigh less).
	 *
	 * @return array{features:array<string,bool>,starters:string[],weights:array<string,float>,no_ai:bool,confirm_ttl:int,i18n:array<string,string>}
	 */
	public static function config( int $uid, bool $is_kiosk, bool $pv, bool $customer = false ): array {
		$features = array();
		foreach ( self::OPTIONAL_SERVICES as $feature => $svc ) {
			$features[ $feature ] = self::answers( 'service', $svc[0], $svc[1] );
		}
		foreach ( self::OPTIONAL_AJAX as $feature => $actions ) {
			$ok = array() !== $actions;
			foreach ( $actions as $a ) {
				$ok = $ok && self::answers( 'ajax', $a );
			}
			// the list's admin-ajax road is Privacy View's only one; the REST road serves everyone else
			$features[ $feature ] = 'memory' === $feature ? ( $pv ? $ok : ! empty( $features['memory'] ) ) : $ok;
		}
		if ( class_exists( 'ZANA_Email_Cooldown' ) && ZANA_Email_Cooldown::days() <= 0 ) {
			$features['emailRest'] = false;   // no rest period: a draft opens at once, and nothing is asked
		}
		$on  = (array) apply_filters( 'zana_chat_features', $features, $uid );
		$out = array();
		foreach ( array( 'memory', 'memoryDelete', 'memoryAdd', 'chatList', 'favorites', 'files', 'dm', 'compose', 'emailSent', 'emailRest', 'notify', 'mail', 'docs', 'docLink' ) as $k ) {
			// a filter may turn a feature off; never on when its server side does not answer
			$out[ $k ] = ! empty( $features[ $k ] ) && ! empty( $on[ $k ] );
		}
		if ( $is_kiosk || $customer ) {
			// the shared device keeps no memory, reads Messages only and opens no records
			$out = array_fill_keys( array_keys( $out ), false );
		}
		if ( $pv ) {
			foreach ( self::WRITES as $k ) {
				$out[ $k ] = false;
			}
		}

		$asks = $is_kiosk && ! $customer && class_exists( 'ZANA_Shared_Device' ) && ZANA_Shared_Device::serves( $uid );
		$none = ( ! $is_kiosk || $asks ) && ! $customer && self::no_ai();   // nothing could answer a question yet: say so, and suggest none
		$base = ( ! $none && ( ! $is_kiosk || $asks ) && ! $customer && ! empty( $features['starters'] ) && $uid > 0 ) ? (array) self::service_starters( $uid ) : array();
		$starters = array();
		foreach ( $asks ? $base : (array) apply_filters( 'zana_chat_starters', $base, $uid ) as $q ) {
			if ( is_string( $q ) && '' !== trim( $q ) && count( $starters ) < 50 ) {
				$starters[] = mb_substr( trim( preg_replace( '/\s+/', ' ', $q ) ), 0, 200 );
			}
		}
		$weights = array();
		foreach ( (array) apply_filters( 'zana_chat_prompt_weights', array(), $uid ) as $q => $w ) {
			if ( is_string( $q ) && is_numeric( $w ) ) {
				$weights[ $q ] = max( 0.0, min( 1.0, (float) $w ) );
			}
		}

		return array(
			'features'    => $out,
			'starters'    => ( $is_kiosk && ! $asks ) || $customer || $none ? array() : array_values( array_unique( $starters ) ),
			'weights'     => $weights,
			'no_ai'       => $none,
			'confirm_ttl' => class_exists( 'ZANA_Actions' ) && defined( 'ZANA_Actions::TTL' ) ? (int) ZANA_Actions::TTL : 600,
			'i18n'        => ( $none ? array( 'empty' => ZDZ_Core_LLM::no_model_words() ) : array() ) + ( class_exists( 'ZANA_Agg_Lane' ) ? ZANA_Agg_Lane::words( $uid ) : array() ) + self::words(),
		);
	}

	/** Is no Ai model chosen for the chat's answers? */
	private static function no_ai(): bool {
		return ! is_callable( self::$probe ) && class_exists( 'ZDZ_Core_LLM' ) && method_exists( 'ZDZ_Core_LLM', 'no_model_words' ) && '' === (string) ( ZDZ_Core_LLM::role( 'reason' )['model'] ?? '' );
	}

	/** The chat's own starter questions for the person's role, when that service is installed. */
	private static function service_starters( int $uid ): array {
		if ( is_callable( self::$probe ) || ! class_exists( 'ZANA_Starters' ) ) {
			return array();
		}
		try {
			return (array) ZANA_Starters::for_user( $uid );
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/** The chat surface's words (app.php's localize call adds the base set). */
	public static function words(): array {
		return array(
			'newChat'          => __( 'New chat', 'zorderz' ),
			'sharedNote'       => __( 'Everybody here can read this chat. It is deleted every day.', 'zorderz' ),
			'sharedNewAsk'     => __( 'Start a new chat? What was said here is deleted.', 'zorderz' ),
			'sharedNewYes'     => __( 'Delete and start new', 'zorderz' ),
			'customerView'     => __( 'Show this screen to a customer', 'zorderz' ),
			'customerOff'      => __( 'Turn off', 'zorderz' ),
			'whoTitle'         => __( 'Which customer looks on?', 'zorderz' ),
			'whoHelp'          => __( 'Their own estimates and invoices are read now. After that nothing is looked up until you turn customer view off. Without a name, no amount shows.', 'zorderz' ),
			'whoName'          => __( 'Customer\'s name', 'zorderz' ),
			'whoFind'          => __( 'Find', 'zorderz' ),
			'whoNone'          => __( 'No customer of that name. Check the spelling.', 'zorderz' ),
			'whoReading'       => __( 'Reading their estimates and invoices…', 'zorderz' ),
			'whoSkip'          => __( 'Go on without a name', 'zorderz' ),
			'cancel'           => __( 'Cancel', 'zorderz' ),
			'whileWait'        => __( 'While you wait', 'zorderz' ),
			'chats'            => __( 'Chats', 'zorderz' ),
			'noChats'          => __( 'No earlier chats yet.', 'zorderz' ),
			'untitled'         => __( 'Chat', 'zorderz' ),
			'loading'          => __( 'Loading…', 'zorderz' ),
			'close'            => __( 'Close', 'zorderz' ),
			'copy'             => __( 'Copy', 'zorderz' ),
			'copied'           => __( 'Copied', 'zorderz' ),
			'copyFailed'       => __( 'Copy did not work here.', 'zorderz' ),
			'answerReady'      => __( 'Answer ready', 'zorderz' ),
			'instant'          => __( '⚡ Instant · worked out from your records, no Ai step', 'zorderz' ),
			'verdict_refuse'   => __( 'No answer', 'zorderz' ),              // the mark under an answer that never came or was held back
			'verdict_partial'  => __( 'Check this answer', 'zorderz' ),      // ... and under one the checks added a note to
			/* translators: %s: the card's name, e.g. Charts — Revenue by year */
			'sharedCard'       => __( 'Shared with the question: %s', 'zorderz' ),
			'sharedApp'        => __( 'a card', 'zorderz' ),
			'done'             => __( 'Done.', 'zorderz' ),
			'notDone'          => __( 'That did not go through.', 'zorderz' ),
			'cancelled'        => __( 'Cancelled. Nothing was changed.', 'zorderz' ),
			'confirmNoWrite'   => __( 'Changes cannot be made from this account.', 'zorderz' ),
			'expiredCard'      => __( 'This confirmation has expired and nothing was run. Ask again and it will be set up fresh.', 'zorderz' ),
			/* translators: %s: an app's name */
			'openIn'           => __( 'Open in %s', 'zorderz' ),
			'messagesApp'      => __( 'Messages', 'zorderz' ),
			/* translators: %s: a teammate's handle, e.g. @alex */
			'draftTo'          => __( 'Draft message to %s', 'zorderz' ),
			/* translators: %s: a teammate's handle */
			'sendTo'           => __( 'Send to %s', 'zorderz' ),
			/* translators: %s: a team channel, e.g. #general */
			'postTo'           => __( 'Post in %s', 'zorderz' ),
			'sending'          => __( 'Sending…', 'zorderz' ),
			'dmSent'           => __( 'Sent.', 'zorderz' ),
			'draftCancelled'   => __( 'Draft cancelled.', 'zorderz' ),
			'readOnlyMessages' => __( 'Messages is read-only on this shared device.', 'zorderz' ),
			'copyToSend'       => __( 'Copy it to send it yourself.', 'zorderz' ),
			/* translators: %s: a teammate's name */
			'sentToIn'         => __( 'Sent to %s in Messages', 'zorderz' ),
			'teammate'         => __( 'your teammate', 'zorderz' ),
			'openInMessages'   => __( 'Open in Messages', 'zorderz' ),
			/* translators: %s: a teammate's name */
			'threadWith'       => __( 'Your messages with %s', 'zorderz' ),
			'emailDraft'       => __( 'Email draft', 'zorderz' ),
			'emailTo'          => __( 'To', 'zorderz' ),
			'emailSubject'     => __( 'Subject', 'zorderz' ),
			'openAnyway'       => __( 'Open anyway', 'zorderz' ),
			'notNow'           => __( 'Not now', 'zorderz' ),
			'openInMail'       => __( 'Open in Mail', 'zorderz' ),
			'openInMailAdd'    => __( 'Open in Mail (add recipient)', 'zorderz' ),
			'miniLabel'        => __( 'A small chart of the rows under this answer', 'zorderz' ),
			/* translators: %s: a page's title */
			'openPage'         => __( 'Open %s', 'zorderz' ),
			/* translators: %s: a document's number, e.g. #1001 */
			'opening'          => __( 'Opening %s…', 'zorderz' ),
			'docClosed'        => __( 'That one could not be opened.', 'zorderz' ),
			'noLink'           => __( 'No customer link came back just now. Try again in a minute.', 'zorderz' ),
			'estChange'        => __( 'Change', 'zorderz' ),
			'estSend'          => __( 'Send to customer', 'zorderz' ),
			'estWords'         => __( 'Change in words', 'zorderz' ),
			/* translators: %s: an estimate's number; the person goes on writing after it */
			'estWordsStart'    => __( 'Change estimate #%s: ', 'zorderz' ),
			'estQty'           => __( 'Quantity', 'zorderz' ),
			'estPrice'         => __( 'Price', 'zorderz' ),
			'invoice'          => __( 'Invoice', 'zorderz' ),
			'estimate'         => __( 'Estimate', 'zorderz' ),
			'stop'             => __( 'Stop', 'zorderz' ),
			'stopAnswer'       => __( 'Stop this answer', 'zorderz' ),
			'stopped'          => __( 'Stopped.', 'zorderz' ),
			'waiting'          => __( 'Waiting for the answer above', 'zorderz' ),
			'waitingBack'      => __( 'Take back', 'zorderz' ),
			'waitingKept'      => __( 'Your waiting message is back in the box.', 'zorderz' ),
			'waitingFull'      => __( 'Three messages are waiting already. Yours is still in the box.', 'zorderz' ),
			'justNow'          => __( 'Just now', 'zorderz' ),
			'today'            => __( 'Today', 'zorderz' ),
			'yesterday'        => __( 'Yesterday', 'zorderz' ),
			'favorites'        => __( 'Favorite questions', 'zorderz' ),
			'favoriteOn'       => __( 'Keep as a favorite question', 'zorderz' ),
			'favoriteOff'      => __( 'Remove from favorite questions', 'zorderz' ),
			/* translators: %d: how many favorite questions there are */
			'favoritesAll'     => __( 'Show all %d', 'zorderz' ),
			'favoritesFewer'   => __( 'Show fewer', 'zorderz' ),
			'favoritesNone'    => __( 'None yet. Press the star under a question of yours to keep it here.', 'zorderz' ),
			'addFiles'         => __( 'Add files', 'zorderz' ),
			'fileReading'      => __( 'Reading…', 'zorderz' ),
			'fileRemove'       => __( 'Take this file off', 'zorderz' ),
			'filesMax'         => __( 'Five files at most with one question.', 'zorderz' ),
			'fileTooBig'       => __( 'A file may have at most 5 MB.', 'zorderz' ),
			'filesWait'        => __( 'A file is still being read. Send again in a moment.', 'zorderz' ),
			'fileAsk'          => __( 'What does this file say?', 'zorderz' ),
			'filesAsk'         => __( 'What do these files say?', 'zorderz' ),
			'filesOf'          => __( 'Files with this question', 'zorderz' ),
			'findChats'        => __( 'Search your chats', 'zorderz' ),
			'noFound'          => __( 'No chat holds those words.', 'zorderz' ),
			'moreChats'        => __( 'Show more', 'zorderz' ),
			'select'           => __( 'Select', 'zorderz' ),
			'rename'           => __( 'Rename', 'zorderz' ),
			'chatName'         => __( 'The chat\'s name', 'zorderz' ),
			'save'             => __( 'Save', 'zorderz' ),
			'pin'              => __( 'Pin', 'zorderz' ),
			'unpin'            => __( 'Unpin', 'zorderz' ),
			'chatMenu'         => __( 'Rename, pin, or delete', 'zorderz' ),
			/* translators: %d: how many chats */
			'deleteChats'      => __( 'Delete %d', 'zorderz' ),
			'deleteAsk1'       => __( 'Delete this chat? This cannot be undone.', 'zorderz' ),
			/* translators: %d: how many chats */
			'deleteAskN'       => __( 'Delete these %d chats? This cannot be undone.', 'zorderz' ),
			'deleteSure'       => __( 'Yes, delete', 'zorderz' ),
			'deleted'          => __( 'Deleted.', 'zorderz' ),
			'aboutYou'         => __( 'About you', 'zorderz' ),
			'memAdd'           => __( 'Add a sentence about yourself', 'zorderz' ),
			'memAddHint'       => __( 'For example: likes short answers with a table', 'zorderz' ),
			'memAddButton'     => __( 'Add', 'zorderz' ),
			'memDeleteAll'     => __( 'Delete all', 'zorderz' ),
			'memDeleteAsk'     => __( 'Delete every sentence about you? This cannot be undone.', 'zorderz' ),
			'memIntro'         => __( 'Short sentences the assistant keeps about you, so its answers fit how you work. Each one is yours to delete. Your chats are not affected. Add one here, or tell the assistant "remember that I…".', 'zorderz' ),
			'memDelete'        => __( 'Delete', 'zorderz' ),
			'memEmpty'         => __( 'Nothing saved about you yet.', 'zorderz' ),
			'memOff'           => __( 'The assistant keeps no sentences about you on this site.', 'zorderz' ),
			/* translators: %s: a channel, e.g. #general */
			'draftFor'         => __( 'Draft for %s', 'zorderz' ),
			'openInEmail'      => __( 'Open in Email', 'zorderz' ),
			/* translators: %s: who sent the message */
			'mailFrom'         => __( 'from %s', 'zorderz' ),
			/* translators: %s: who the message went to */
			'mailTo'           => __( 'to %s', 'zorderz' ),
			'mailNoSubject'    => __( '(no subject)', 'zorderz' ),
			'mailNoText'       => __( 'No text of its own: a reply or a forwarded message.', 'zorderz' ),
			'mailFull'         => __( 'View full email', 'zorderz' ),
			'mailFullFailed'   => __( 'The full email could not be loaded. Try again.', 'zorderz' ),
			'mailFiles'        => __( 'View attachments', 'zorderz' ),
			'mailFilesFailed'  => __( 'The attachments could not be loaded. Try again.', 'zorderz' ),
			'mailNoFiles'      => __( 'No attachment can be shown here.', 'zorderz' ),
			/* translators: %s: a file's name */
			'mailFileOnly'     => __( '%s (open it in Email)', 'zorderz' ),
			'mailPicture'      => __( 'Picture', 'zorderz' ),
			'mailPictureLarge' => __( 'Show the picture large', 'zorderz' ),
			/* translators: %s: a file's name */
			'mailPictureGone'  => __( '%s could not be loaded.', 'zorderz' ),
			'bellOn'           => __( 'Notifications are on for this device (tap to turn off)', 'zorderz' ),
			'bellOff'          => __( 'Turn on notifications', 'zorderz' ),
		);
	}
}
