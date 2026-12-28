/**
 * The page "Waiting for the passkey" (ZDZ_Passkey::page()).
 *
 * An account in Privacy View whose passkey is required is held after its sign-in link or code until a passkey confirms
 * the session. This page's one button asks the browser for that passkey and sends its answer to the site's two requests,
 * each by POST with exactly its own fields beside "action" and "nonce", every value as hex:
 *   zdz_pk_options  (no field)                                   -> a one-time challenge, and the account's passkey ids
 *   zdz_pk_verify   pk_id, pk_client, pk_auth, pk_sig, pk_user   -> passes this session (then the app opens)
 * It cannot add a passkey: an administrator does that in their own browser (passkey-admin.js). User verification is
 * required, and that prompt belongs to the computer's operating system, so a person at the computer has to answer it.
 * Nothing here keeps or decides anything: the site does. The words come from the page (data-words).
 */
( function () {
	'use strict';
	var root = document.getElementById( 'zdz-pk' );
	if ( ! root ) {
		return;
	}
	var ajax    = root.getAttribute( 'data-ajax' ) || '/wp-admin/admin-ajax.php';
	var home    = root.getAttribute( 'data-home' ) || '/';
	var nonce   = root.getAttribute( 'data-nonce' ) || '';
	var status  = root.querySelector( '.zdz-pk-status' );
	var buttons = root.querySelectorAll( 'button[data-pk]' );
	var busy    = false;
	var words   = {};
	try {
		words = JSON.parse( root.getAttribute( 'data-words' ) || '{}' ) || {};
	} catch ( e ) {
		words = {};
	}

	function word( key ) {
		return 'string' === typeof words[ key ] ? words[ key ] : '';
	}
	function say( text ) {
		if ( status ) {
			status.textContent = text;
		}
	}
	function lock( on ) {
		busy = on;
		for ( var i = 0; i < buttons.length; i++ ) {
			buttons[ i ].disabled = on;
		}
	}
	function toHex( buf ) {
		if ( ! buf ) {
			return '';
		}
		var b = new Uint8Array( buf instanceof ArrayBuffer ? buf : ( buf.buffer ? buf.buffer.slice( buf.byteOffset, buf.byteOffset + buf.byteLength ) : buf ) );
		var s = '';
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
	/** One of the two requests: its fields in this order, as a form (the gate reads the body whole). */
	function post( action, fields ) {
		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( 'nonce', nonce );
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
	function refused( data, key ) {
		say( ( data && 'string' === typeof data.message && data.message ) || word( key ) );
	}
	function browserSaid( err ) {
		var n = err && err.name;
		if ( 'NotAllowedError' === n ) {
			return word( 'cancelled' );
		}
		if ( 'SecurityError' === n ) {
			return word( 'wrong_place' );
		}
		return word( 'trouble' );
	}

	function confirmIt() {
		say( word( 'asking' ) );
		return post( 'zdz_pk_options', {} ).then( function ( r ) {
			if ( ! r.ok || 'get' !== r.data.step ) {
				refused( r.data, 'not_started' );
				return null;
			}
			var ids = Array.isArray( r.data.ids ) ? r.data.ids : [];
			return navigator.credentials.get( { publicKey: {
				challenge: fromHex( r.data.challenge_token ),
				allowCredentials: ids.map( function ( id ) {
					return { type: 'public-key', id: fromHex( id ) };
				} ),
				userVerification: 'required',
				timeout: r.data.wait_ms || 90000,
			} } ).then( function ( cred ) {
				var a = cred.response;
				say( word( 'checking' ) );
				return post( 'zdz_pk_verify', {
					pk_id: toHex( cred.rawId ),
					pk_client: toHex( a.clientDataJSON ),
					pk_auth: toHex( a.authenticatorData ),
					pk_sig: toHex( a.signature ),
					pk_user: toHex( a.userHandle ),
				} ).then( function ( v ) {
					if ( ! v.ok ) {
						refused( v.data, 'not_passed' );
						return null;
					}
					say( word( 'confirmed' ) );
					window.location.replace( home );
					return true;
				} );
			}, function ( err ) {
				say( browserSaid( err ) );
				return null;
			} );
		} );
	}

	if ( ! window.PublicKeyCredential || ! navigator.credentials || 'function' !== typeof navigator.credentials.get ) {
		if ( buttons.length ) {
			say( word( 'unsupported' ) );
			lock( true );
		}
		return;
	}
	for ( var i = 0; i < buttons.length; i++ ) {
		buttons[ i ].addEventListener( 'click', function ( ev ) {
			if ( busy || 'get' !== ev.currentTarget.getAttribute( 'data-pk' ) ) {
				return;
			}
			lock( true );
			confirmIt().then( function ( went ) {
				if ( true !== went ) {
					lock( false );
				}
			}, function ( err ) {
				say( err && 'Offline' === err.name ? word( 'offline' ) : word( 'trouble' ) );
				lock( false );
			} );
		} );
	}
}() );
