/**
 * A map small enough to test the Route Planner's scripts on: the few calls of Leaflet they make, each one kept to look at. Its
 * top left corner is 40, -90, and a pixel is 0.0001 of a degree each way.
 */
const M_LAT = 110540, M_LNG = 111320 * Math.cos( 40 * Math.PI / 180 );
const pair = ( p ) => ( Array.isArray( p ) ? p : [ p.lat, p.lng ] );

export function leaflet() {
	const maps = [];
	const layer = ( kind, at, o = {} ) => {
		const l = {
			kind, at, o, on( type, fn ) { l.press = fn; return l; }, bindTooltip( words, how ) { l.tip = words; l.how = how; return l; },
			addTo( to ) { l.to = to; ( to.layers || to.m.layers ).push( l ); return l; }, remove() { l.to.layers = l.to.layers.filter( ( x ) => x !== l ); }, setLatLngs( p ) { l.at = p.slice(); },
		};
		return l;
	};
	const still = ( m, k ) => ( { enable() { m.moves[ k ] = true; }, disable() { m.moves[ k ] = false; } } );
	const L = {
		map( el ) {
			const m = { el, layers: [], moves: {}, gone: false, getContainer: () => el, setView( at, z ) { m.view = [ at, z ]; return m; }, fitBounds( b ) { m.bounds = b; }, remove() { m.gone = true; },
				containerPointToLatLng: ( [ x, y ] ) => ( { lat: 40 - y * 1e-4, lng: -90 + x * 1e-4 } ), getSize: () => ( { x: 400, y: 300 } ),
				distance( a, b ) { const p = pair( a ), q = pair( b ); return Math.hypot( ( p[ 0 ] - q[ 0 ] ) * M_LAT, ( p[ 1 ] - q[ 1 ] ) * M_LNG ); } };
			for ( const k of [ 'dragging', 'touchZoom', 'doubleClickZoom', 'scrollWheelZoom', 'boxZoom' ] ) { m[ k ] = still( m, k ); }
			maps.push( m );
			return m;
		},
		tileLayer: ( url, o ) => ( { addTo( m ) { m.tiles = [ url, o.attribution ]; } } ),
		layerGroup: () => { const g = { layers: [], addTo: () => g, clearLayers() { g.layers = []; } }; return g; },
		divIcon: ( o ) => o,
		marker: ( at, o ) => layer( 'marker', at, o ), circleMarker: ( at, o ) => layer( 'dot', at, o ), polygon: ( at, o ) => layer( 'polygon', at, o ), polyline: ( at, o ) => layer( 'line', at.slice(), o ),
	};
	return { L, maps };
}

/** What a person's text becomes in a page, as the app writes it. */
export const esc = ( s ) => String( null == s ? '' : s ).replace( /[&<>"']/g, ( c ) => ( { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', '\'': '&#39;' }[ c ] ) );
export const plain = ( x ) => ( undefined === x ? undefined : JSON.parse( JSON.stringify( x ) ) );
/** A refusal as the app hands it on: { status, code }, or { net: true } for a line that broke, or { bare: true } for a host that answered in the site's place. */
export const refusal = ( message, more = {} ) => Object.assign( new Error( message ), more );

/** The names and kinds of everything in an answer, so that two answers can be told apart by their shape alone. */
export function shape( x ) {
	if ( Array.isArray( x ) ) { return x.length ? [ shape( x[ 0 ] ) ] : []; }
	if ( null !== x && 'object' === typeof x ) { return Object.fromEntries( Object.keys( x ).sort().map( ( k ) => [ k, shape( x[ k ] ) ] ) ); }
	return null === x ? 'null' : typeof x;
}
