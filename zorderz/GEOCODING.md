# Geocoding: privacy model & upgrade path

The EXIF inspector turns a photo's GPS coordinate into a human place name
("Uptown, Springfield, IL 62704"). This is the **only** part of the inspector
that *could* send data off your server, so it's built privacy-first.

## What ships today (zero data egress)

1. **Offline resolver (default, fully on-server).** A small, region-agnostic
   sample place list (`data/sample-places.tsv`, GeoNames-compatible) is searched
   for the nearest named place. No network call, nothing leaves the server. Returns
   neighborhood + city + state, and the ZIP **only when the coordinate is within
   ~4 km** of the place centroid (otherwise the ZIP is dropped: "show ZIP only
   when confident"). Beyond ~30 km from any known place it returns nothing and
   the UI shows raw coordinates only.

2. **User-initiated map link.** The panel shows an "Open in Maps" link. The
   user's browser contacts the map provider **only if they tap it**; the server
   never phones home.

3. **Resolve-once + cache.** The REST layer resolves lazily (only when a Details
   panel is first expanded) and caches the result into `meta_json.geo_place`,
   stamped with `provider` + `resolved_at`. A coordinate is never resolved twice,
   and a coordinate that resolves to nothing is cached as "tried, nothing" so it
   isn't retried.

### Coverage & overhead
- The bundled sample is a small national spread (the largest city of each state and a few more, two of
  them parts of a city) — enough to demonstrate the format and exercise the
  resolver, NOT real coverage. Swap in your region's dataset (below) for that.
- The dataset is parsed into memory **only when a resolution actually happens**,
  and statically cached for the rest of that request. If nobody opens a Details
  panel, the file is never read → zero overhead in the common path.

## Expanding coverage (still offline, still zero egress)

Drop in a larger GeoNames file: no code changes, same parser, same format.
Download e.g. `US.txt` (or `cities5000.txt`) from GeoNames (CC-BY licensed),
keep the tab-separated columns, and point the dataset filter at it:

```php
add_filter( 'zdz_media_geocode_dataset_path', function () {
    return WP_CONTENT_DIR . '/uploads/geo/US.txt';
} );
```

> The bundled file uses a GeoNames-compatible column subset:
> `name  lat  lng  feature_code  admin1  country  zip  parent_city`
> The parser reads the first three (name, lat, lng) as required and the rest as
> optional, so a raw GeoNames dump works as-is (extra trailing columns ignored).

## Upgrading to STREET-LEVEL (self-hosted Nominatim)

When you stand up your own OpenStreetMap Nominatim instance (on any machine you
control), you get street-level accuracy **with no public API and no third-party
data sharing**: the coordinate goes only to *your* server.
Wire it through the single filter seam; the inspector code doesn't change:

```php
/**
 * Street-level reverse geocoding via a SELF-HOSTED Nominatim instance.
 * Replace NOMINATIM_BASE with your instance URL. Coordinates go only to your
 * own server. Result is cached by the inspector, so each photo hits Nominatim
 * at most once.
 */
add_filter( 'zdz_media_reverse_geocode', function ( $pre, $lat, $lng ) {
    if ( is_array( $pre ) ) {
        return $pre; // someone earlier already resolved it
    }

    $base = 'https://geo.internal.example.com'; // <-- your self-hosted Nominatim
    $url  = add_query_arg(
        [
            'format'          => 'jsonv2',
            'lat'             => $lat,
            'lon'             => $lng,
            'zoom'            => 18,          // building/street level
            'addressdetails'  => 1,
        ],
        $base . '/reverse'
    );

    $resp = wp_remote_get(
        $url,
        [
            'timeout' => 4,
            // Nominatim asks for an identifying UA / referrer.
            'headers' => [ 'User-Agent' => 'Zorderz (self-hosted)' ],
        ]
    );
    if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
        return null; // fall through to the offline resolver
    }

    $data = json_decode( wp_remote_retrieve_body( $resp ), true );
    $a    = $data['address'] ?? [];
    if ( empty( $a ) ) {
        return null;
    }

    // Nominatim splits the locality across several keys depending on place type.
    $neighborhood = $a['neighbourhood'] ?? ( $a['suburb'] ?? ( $a['quarter'] ?? '' ) );
    $city         = $a['city'] ?? ( $a['town'] ?? ( $a['village'] ?? ( $a['hamlet'] ?? '' ) ) );
    $admin1       = $a['state'] ?? '';
    $postcode     = $a['postcode'] ?? '';
    $house        = trim( ( $a['house_number'] ?? '' ) . ' ' . ( $a['road'] ?? '' ) );

    // Prefer a street address line when available; else neighborhood/city.
    $primary = $house !== '' ? $house : trim( implode( ', ', array_filter( [ $neighborhood, $city ] ) ) );
    $label   = trim( implode( ', ', array_filter( [ $primary, trim( $admin1 . ' ' . $postcode ) ] ) ), ', ' );

    if ( '' === $label ) {
        return null;
    }

    return [
        'label'        => $label,
        'neighborhood' => $neighborhood,
        'city'         => $city,
        'admin1'       => $admin1,
        'postcode'     => $postcode,
        'country'      => strtoupper( $a['country_code'] ?? '' ),
        'provider'     => 'self-hosted-osm',
        'resolved_at'  => gmdate( 'Y-m-d H:i:s' ),
    ];
}, 10, 3 );
```

### Standing up Nominatim (outline)
- Use the official `mediagis/nominatim` Docker image.
- Import a region extract (e.g. `north-america-latest.osm.pbf` from Geofabrik);
  a single state's or province's extract is small and fast.
- A whole continent needs a machine with a lot of memory (tens of gigabytes); a
  state or province extract is comfortable on an ordinary one.
- For your **production website** to reach a Nominatim running on your own computer,
  the instance must be reachable from where the site runs (reverse proxy / tunnel
  + TLS, and the box must be up when photos are resolved). For local
  experimentation, point the filter at `http://localhost:8080` while testing.

## From an address to a map point (off by default)

The other direction, a typed address to a point, is `ZDZ_Geocoder`. It makes no
network call until an administrator turns it on under **Zorderz → Settings →
Addresses on the map**: the public service of the US Census Bureau (addresses in
the United States, no key), or a service of your own. The same can be set in code
(`zdz_media_networked_geocode_enabled`, `zdz_media_geocode_endpoint`, and a
`secret://` key if it needs one), or answer `zdz_media_forward_geocode` yourself. Each address is looked up once and kept in
the site's own table; one that fails waits an hour, then six, then a day, then is
given up.

**What a contact card does with it.** Someone asks the home screen's bar for a
customer's contact info and is shown the street address. With a provider set up,
the card's map link pins that house: a map app given only words looks them up
near wherever the *device* thinks it is, and a device without GPS can be wrong by
a country. So that street address (never a name, a phone or an e-mail) goes to
your provider the first time it is shown, at most 20 new addresses a minute, with
a ten-minute rest after a slow failure.

The point is used only when the provider's answer says the same house number and
the same postal code (or the same town and region, when the address has no postal
code). So your provider must say what it matched: `matchedAddress`,
`display_name`, a GeoJSON `label`, or `matched` from your own resolver. With
nothing to check, the link carries the words, and the business's country after
them (Business Profile, Contact, Address), as it does with no provider at all.

A card never carries a point in Privacy View, on the shared device, or beside a
name and a town alone.

## A note on public APIs (why they're not the default)

- **Public OSM Nominatim** (`nominatim.openstreetmap.org`) is **off the table** as
  a built-in: its usage policy forbids being wired into low/no-code platforms as a
  generic geocoder and forbids systematic queries. Use a **self-hosted** instance
  instead (above).
- **BigDataCloud's free tier** requires the coordinate to be the *device's current
  location sent from the browser*: a mismatch for looking up stored photo
  coordinates, and it sends data to them. Not used.
- A **keyed commercial provider** (Google, etc.) can be wired through the same
  `zdz_media_reverse_geocode` filter if you accept sending coordinates to them.

## Turning the offline resolver off

It's on by default because it's fully local (no privacy cost) and lazy+cached
(no real overhead). To disable it (show only coords + map link until you wire a
resolver you trust):

```php
add_filter( 'zdz_media_offline_geocode_enabled', '__return_false' );
```
