/**
 * "Add a passkey" on Zorderz -> Privacy View (ZDZ_Passkey::render_admin()).
 *
 * An administrator, in their OWN browser, adds a passkey for an account in Privacy View: navigator.credentials.create on
 * this page, with the account's random user handle and login, user verification required, on this computer, attestation
 * not asked for. Two requests, each a form by POST to WordPress's own admin-ajax.php:
 *   zdz_pk_admin_options   zdz_pk_uid, nonce                      -> a one-time challenge (kept on THIS session), handle, ids
 *   zdz_pk_admin_register  zdz_pk_uid, nonce, pk_client, pk_att   -> the account's new passkey, checked and kept
 * The account's own browser never adds a passkey: with no attestation the site cannot tell a key the computer keeps from
 * one a script made, so whatever drives the page that adds one could add its own. That is also why the page asks for a
 * browser that nothing else controls. The site's name, the kinds of key it takes and the words come from the site.
 */
( function () {
	'use strict';
	var cfg     = window.zdzPkAdmin || {};
	var ajax    = cfg.ajax || '/wp-admin/admin-ajax.php';
	var site    = cfg.site || document.title || 'Zorderz';
	var words   = cfg.words || {};
	var buttons = document.querySelectorAll( 'button[data-pk-admin]' );

	function word( key ) {
		return 'string' === typeof words[ key ] ? words[ key ] : '';
	}
	function toHex( buf ) {
		var b = new Uint8Array( buf ), s = '';
		for ( var i = 0; i < b.length; i++ ) {
			s += ( b[ i ] < 16 ? '0' : '' ) + b[ i ].toString( 16 );
		}
		return s;
	}
	function fromHex( h ) {
		h = String( h || '' );
		if ( ! /^(?:[0-9a-f]{2})*$/.test( h ) ) {
			throw new Error( 'not hex' );
		}
		var b = new Uint8Array( h.length / 2 );
		for ( var i = 0; i < b.length; i++ ) {
			b[ i ] = parseInt( h.substr( i * 2, 2 ), 16 );
		}
		return b.buffer;
	}
	function post( fields ) {
		var body = new URLSearchParams();
		Object.keys( fields ).forEach( function ( k ) {
			body.append( k, fields[ k ] );
		} );
		return fetch( ajax, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString(),
		} ).then( function ( r ) {
			return r.text().then( function ( t ) {
				var j = null;
				try {
					j = JSON.parse( t );
				} catch ( e ) {
					j = null;   // the host's own error page is not JSON
				}
				return { ok: !! ( r.ok && j && true === j.success ), data: j && j.data ? j.data : {} };
			} );
		}, function () {
			throw { name: 'Offline' };
		} );
	}
	function browserSaid( err ) {
		var says = {
			NotAllowedError: 'cancelled',
			InvalidStateError: 'already',
			NotSupportedError: 'no_kind',
			SecurityError: 'wrong_place',
		};
		var n = err && err.name;
		return word( Object.prototype.hasOwnProperty.call( says, n ) ? says[ n ] : 'trouble' );
	}
	/** The page again, by GET: a reload would send the last button's form a second time. */
	function again() {
		window.location.replace( String( window.location.href ).split( '#' )[ 0 ] );
	}

	function add( button ) {
		var uid    = button.getAttribute( 'data-pk-admin' );
		var nonce  = button.getAttribute( 'data-nonce' ) || '';
		var status = button.parentNode ? button.parentNode.querySelector( '.zdz-pk-admin-status' ) : null;
		var say    = function ( t ) {
			if ( status ) {
				status.textContent = t;
			}
		};
		if ( ! window.PublicKeyCredential || ! navigator.credentials || 'function' !== typeof navigator.credentials.create ) {
			say( word( 'unsupported' ) );
			return Promise.resolve( null );
		}
		button.disabled = true;
		say( word( 'asking' ) );
		return post( { action: 'zdz_pk_admin_options', zdz_pk_uid: uid, nonce: nonce } ).then( function ( r ) {
			if ( ! r.ok || 'create' !== r.data.step ) {
				say( r.data.message || word( 'not_started' ) );
				return null;
			}
			var label = ( 'string' === typeof r.data.user_label && r.data.user_label ) || site;
			var ids   = Array.isArray( r.data.ids ) ? r.data.ids : [];
			var algs  = Array.isArray( r.data.algs ) && r.data.algs.length ? r.data.algs : [ -7 ];
			return navigator.credentials.create( { publicKey: {
				rp: { name: site },
				user: { id: fromHex( r.data.user_id ), name: label, displayName: label },
				challenge: fromHex( r.data.challenge_token ),
				pubKeyCredParams: algs.map( function ( alg ) {
					return { type: 'public-key', alg: alg };
				} ),
				authenticatorSelection: { authenticatorAttachment: 'platform', residentKey: 'preferred', userVerification: 'required' },
				excludeCredentials: ids.map( function ( id ) {
					return { type: 'public-key', id: fromHex( id ) };
				} ),
				attestation: 'none',
				timeout: r.data.wait_ms || 90000,
			} } ).then( function ( cred ) {
				say( word( 'saving' ) );
				return post( {
					action: 'zdz_pk_admin_register',
					zdz_pk_uid: uid,
					nonce: nonce,
					pk_client: toHex( cred.response.clientDataJSON ),
					pk_att: toHex( cred.response.attestationObject ),
				} ).then( function ( v ) {
					if ( ! v.ok ) {
						say( v.data.message || word( 'not_added' ) );
						return null;
					}
					say( v.data.message || word( 'added' ) );
					window.setTimeout( again, 1500 );
					return true;
				} );
			}, function ( err ) {
				say( browserSaid( err ) );
				return null;
			} );
		} ).then( function ( went ) {
			if ( true !== went ) {
				button.disabled = false;
			}
			return went;
		}, function ( err ) {
			say( err && 'Offline' === err.name ? word( 'offline' ) : word( 'trouble' ) );
			button.disabled = false;
			return null;
		} );
	}

	for ( var i = 0; i < buttons.length; i++ ) {
		buttons[ i ].addEventListener( 'click', function ( ev ) {
			var b = ev.currentTarget;
			if ( ! b.disabled ) {
				add( b );
			}
		} );
	}
}() );
