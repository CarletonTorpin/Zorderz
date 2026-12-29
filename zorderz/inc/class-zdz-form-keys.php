<?php
/**
 * ZDZ_Form_Keys — a form somebody fills in before they are signed in works whatever a page cache does.
 *
 * WordPress puts a key (a nonce) in a form and checks it when the form comes back. The key counts half-days, and how long a
 * half-day is comes from the filter nonce_life. A page cache can come between in three ways:
 *
 * 1. IT CHANGES THE CLOCK. Some page caches lengthen nonce_life, but only on some requests: on AJAX, when the browser holds
 *    a cookie the cache wrote on an earlier page. The form was made with one count and is checked with another, and
 *    whoever fills it in reads "This page is out of date" on every press, however often they reload. So the keys named
 *    here always go by WordPress' own day, on the page and on the check.
 * 2. IT KEEPS THE PAGE. A sign-in page that is a week old holds a week-old key. So the pages with such a form say that they
 *    are not to be kept (not_kept()), and the browser is not told by the cache's cookie that it saw a kept page.
 * 3. IT KEEPS AN ANSWER. The sign-in page asks this site again and again whether the link in the email was opened. WordPress
 *    tells caches to keep nothing only for somebody signed in, so a kept "not yet" would hold the page there. The answers of
 *    this platform's own REST routes say it to everybody (answers()).
 *
 * This lets nobody in: a key must still be this site's own, for this action, for this account and session, and at most a
 * day old. Every other key goes by what the site and its plugins say, so a site that gives its keys a longer or a shorter
 * life keeps that. Nothing is stored.
 *
 * The other pages a customer fills in (an estimate, an agreement, a payment) carry keys of their own that count no days:
 * they are made from the link and the site's salt.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Form_Keys {

	/** The kernel's own: the page that waits for a passkey, an administrator's "Add a passkey", and the register page. "*" ends a family of names. */
	const NAMES = array( 'zdz_pk', 'zdz_pk_admin_*', 'zdz_register_action' );

	public static function boot(): void {
		add_filter( 'nonce_life', array( __CLASS__, 'life' ), PHP_INT_MAX, 2 );   // after whatever else has an opinion
		add_filter( 'rest_send_nocache_headers', array( __CLASS__, 'answers' ) );
	}

	/** WordPress asks how long a key lives, by the key's name: once when it makes one, once when it checks one. */
	public static function life( $life, $action = -1 ) {
		return self::is_steady( $action ) ? DAY_IN_SECONDS : $life;
	}

	/** Does this key always go by WordPress' own day? */
	public static function is_steady( $action ): bool {
		if ( ! is_string( $action ) || '' === $action ) {
			return false;
		}
		/**
		 * The names of the keys that go by WordPress' own day whatever a plugin says. An app adds the key of a page that
		 * somebody opens from an email, or before they are signed in. A name that ends in "*" is every name that begins so.
		 */
		$names = apply_filters( 'zdz_steady_form_keys', self::NAMES );
		foreach ( is_array( $names ) ? array_merge( self::NAMES, $names ) : self::NAMES as $name ) {
			if ( ! is_string( $name ) || strlen( $name ) < 4 ) {
				continue;   // "*" alone would be every key there is
			}
			if ( '*' === substr( $name, -1 ) ? 0 === strpos( $action, substr( $name, 0, -1 ) ) : $action === $name ) {
				return true;
			}
		}
		return false;
	}

	/** WordPress asks whether to tell caches to keep nothing of a REST answer: yes for this platform's own routes, whoever asks. */
	public static function answers( $no_cache ) {
		$route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';
		$ours  = '/' . strtok( defined( 'ZDZ_REST_NS' ) ? (string) ZDZ_REST_NS : 'zorderz/v1', '/' ) . '/';
		return $no_cache || ( is_string( $route ) && 0 === stripos( '/' . ltrim( $route, '/' ), $ours ) );
	}

	/** This page holds a form, or something meant for one person: no page cache, on this server or in front of it, keeps a copy. */
	public static function not_kept(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );   // page caches in WordPress ask for this
		}
		if ( ! headers_sent() ) {
			nocache_headers();                  // those in front of it go by the headers
		}
	}
}

ZDZ_Form_Keys::boot();
