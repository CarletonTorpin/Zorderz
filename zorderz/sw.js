/**
 * Zorderz Service Worker
 *
 * MINIMAL SERVICE WORKER — bridge token, self-healing shell, durable camera
 * uploads. It caches no assets of its own; a page cache or CDN does that.
 *
 *  1. Login bridge. The custom fetch handler serves the virtual
 *     /_zdz-bridge-token endpoint, which stores and retrieves bridge tokens in
 *     CacheStorage. CacheStorage is shared between Safari and standalone PWA
 *     mode on iOS, which is the key property that lets a login in Safari reach
 *     the installed app.
 *
 *  2. A current shell. A device may keep a cached dashboard page for DAYS, with
 *     its own nonces and script addresses, and a server's purge cannot reach
 *     the device's HTTP cache. So same-origin GET navigations are fetched
 *     NETWORK-FIRST past that cache (cache:'reload'), falling back to a normal
 *     fetch (which may serve from cache) only when the network fails. Every
 *     online launch gets the CURRENT shell; wp-admin is left untouched. The
 *     theme's no-cache headers for signed-in pages make the first load right
 *     before this worker controls the page.
 *
 *  3. Updates. activate() deletes EVERY CacheStorage bucket except the bridge
 *     cache, so a theme update can never leave a stale shell or asset behind.
 *     A `message` handler lets the page tell a waiting SW to skipWaiting: the
 *     page's "App update ready" pill invokes it mid-session, and updates found
 *     in the launch window apply on their own.
 *
 *  4. Durable camera uploads. The `sync` handler (tag 'zdz-upload-sync')
 *     drains the camera's IndexedDB store (zdz-camera → uploads) when
 *     connectivity returns, even if the tab/PWA has since closed
 *     (Android/Chromium). See the section below for the lease that stops the
 *     page and this SW uploading the same capture twice, and for why records
 *     carry bytes rather than a Blob. The form it posts is the whole form the
 *     camera's page posts, so a photo sent after the app was closed still finds
 *     its job and the log it was taken for.
 *
 * The page registers this file as /zdz-sw (extension-less, so hosts whose
 * nginx serves *.js statically still route it to WordPress).
 */

var BRIDGE_CACHE = 'zdz-bridge-v1';
var BRIDGE_KEY   = '/_zdz-bridge-token';

// ---- INSTALL ----
self.addEventListener('install', function () {
  self.skipWaiting();
});

// ---- ACTIVATE ----
self.addEventListener('activate', function (event) {
  event.waitUntil(
    // A new worker deletes EVERY CacheStorage bucket EXCEPT the bridge cache (the
    // sign-in token lives there), so a theme update never leaves an old shell or
    // asset behind on an installed app. Photos waiting to upload are in IndexedDB,
    // which this does not touch.
    caches.keys().then(function (names) {
      return Promise.all(
        names
          .filter(function (name) { return name !== BRIDGE_CACHE; })
          .map(function (name) { return caches.delete(name); })
      );
    }).then(function () {
      return self.clients.claim();
    })
  );
});

// ---- MESSAGE: let the page force an immediate update ----
// The page can postMessage({type:'zdz-skip-waiting'}) to tell a freshly
// installed (waiting) SW to take over now, so a stale shell doesn't linger until
// every tab closes. Harmless if no waiting worker exists.
self.addEventListener('message', function (event) {
  if (event.data && event.data.type === 'zdz-skip-waiting') {
    self.skipWaiting();
  }
});

// ---- FETCH ----
self.addEventListener('fetch', function (event) {
  var url = new URL(event.request.url);

  // ── The app's page, always current ──────────────────────────────────────
  // Same-origin GET navigations (opening the app, any page load) go to the
  // network first, past the HTTP cache, so a device never keeps an old shell with
  // its old nonces and script addresses. Offline or failed → a normal fetch, which
  // may serve the cached copy: an old shell offline beats no shell. wp-admin keeps
  // WordPress's own behaviour. The navigation Request keeps redirect:'manual', so
  // login redirects pass through as opaqueredirect and the browser follows them
  // itself, exactly like an uncontrolled navigation.
  if (event.request.mode === 'navigate' &&
      event.request.method === 'GET' &&
      url.origin === self.location.origin &&
      !/\/wp-admin(\/|$)/.test(url.pathname)) {
    event.respondWith((function () {
      try {
        return fetch(event.request, { cache: 'reload' })
          .catch(function () { return fetch(event.request); });
      } catch (e) {
        // an engine that refuses the cache override: a normal fetch
        return fetch(event.request);
      }
    })());
    return;
  }

  // Only handle the bridge token virtual endpoint
  if (url.pathname !== BRIDGE_KEY) return;

  var method = event.request.method;

  if (method === 'POST') {
    // Store the bridge token in CacheStorage
    event.respondWith(
      event.request.text().then(function (body) {
        return caches.open(BRIDGE_CACHE).then(function (cache) {
          var response = new Response(body, {
            status: 200,
            headers: { 'Content-Type': 'application/json' }
          });
          return cache.put(BRIDGE_KEY, response);
        }).then(function () {
          return new Response(JSON.stringify({ ok: true }), {
            status: 200,
            headers: { 'Content-Type': 'application/json' }
          });
        });
      }).catch(function () {
        return new Response(JSON.stringify({ ok: false }), {
          status: 500,
          headers: { 'Content-Type': 'application/json' }
        });
      })
    );
    return;
  }

  if (method === 'GET') {
    // Retrieve the bridge token from CacheStorage
    event.respondWith(
      caches.open(BRIDGE_CACHE).then(function (cache) {
        return cache.match(BRIDGE_KEY);
      }).then(function (cached) {
        if (cached) return cached.clone();
        return new Response(JSON.stringify({ bridge_token: null }), {
          status: 200,
          headers: { 'Content-Type': 'application/json' }
        });
      }).catch(function () {
        return new Response(JSON.stringify({ bridge_token: null }), {
          status: 200,
          headers: { 'Content-Type': 'application/json' }
        });
      })
    );
    return;
  }

  if (method === 'DELETE') {
    // Clear the bridge token
    event.respondWith(
      caches.open(BRIDGE_CACHE).then(function (cache) {
        return cache.delete(BRIDGE_KEY);
      }).then(function () {
        return new Response(JSON.stringify({ ok: true }), {
          status: 200,
          headers: { 'Content-Type': 'application/json' }
        });
      }).catch(function () {
        return new Response(JSON.stringify({ ok: false }), {
          status: 500,
          headers: { 'Content-Type': 'application/json' }
        });
      })
    );
    return;
  }

  // All other requests: don't intercept (let the browser handle normally)
});

/* ─────────────────────────────────────────────────────────────────────────
 * Zorderz Camera — Durable photo upload via Background Sync
 *
 * The camera plugin persists each capture (original file + EXIF args) to an
 * IndexedDB store the instant the shutter fires. When a foreground upload
 * can't complete (offline, or a weak signal), the page registers a sync with
 * tag 'zdz-upload-sync'. This handler drains that store when connectivity
 * returns — even if the tab/PWA has since been closed (Android/Chromium).
 *
 * iOS Safari has no Background Sync API; there the camera plugin drains the
 * same store in the foreground (on reopen / online / visibility). Nothing is
 * ever lost either way — the IndexedDB record is the source of truth.
 * ───────────────────────────────────────────────────────────────────────── */

var ZCAM_DB = 'zdz-camera', ZCAM_VER = 1, ZCAM_STORE = 'uploads', ZCAM_SYNC = 'zdz-upload-sync';

self.addEventListener('sync', function (event) {
  if (event.tag === ZCAM_SYNC) {
    event.waitUntil(zcamDrain());
  }
});

function zcamOpen() {
  return new Promise(function (resolve, reject) {
    // No onupgradeneeded: the page owns the schema. If the store doesn't
    // exist yet, there's nothing to drain.
    var req = indexedDB.open(ZCAM_DB, ZCAM_VER);
    req.onsuccess = function () { resolve(req.result); };
    req.onerror   = function () { reject(req.error); };
  });
}

function zcamGetAll(db) {
  return new Promise(function (resolve, reject) {
    if (!db.objectStoreNames.contains(ZCAM_STORE)) { resolve([]); return; }
    var os = db.transaction(ZCAM_STORE, 'readonly').objectStore(ZCAM_STORE);
    var r = os.getAll();
    r.onsuccess = function () { resolve(r.result || []); };
    r.onerror   = function () { reject(r.error); };
  });
}

function zcamDelete(db, id) {
  return new Promise(function (resolve) {
    var os = db.transaction(ZCAM_STORE, 'readwrite').objectStore(ZCAM_STORE);
    var r = os.delete(id);
    r.onsuccess = function () { resolve(true); };
    r.onerror   = function () { resolve(false); };
  });
}

/* ── Single-uploader lease (mirrors zcam-queue.js claim()/release()) ──────────
 * The page and this SW drain the SAME store. So that one capture is never sent
 * twice at once, a drain may upload a record only if it WINS a claim. The claim's
 * read-modify-write happens inside ONE readwrite transaction, which IndexedDB
 * serializes against other readwrite tx on the same store — so two drains can't
 * both think they won. The lease carries an owner ('sw' here) and an expiry, so a
 * drain that dies mid-upload can't wedge the record (the lease just expires).
 * Resolves the claimed record, or null if it's already actively leased by the
 * page ('fg'), missing, or done. */
var ZCAM_SW_OWNER   = 'sw';
var ZCAM_SW_LEASE_MS = 120000; // generous: Background Sync + a big upload can be slow
var ZCAM_SW_FETCH_MS = 90000;  // abort a hung SW fetch so it can't hold the lease forever

function zcamClaim(db, id) {
  return new Promise(function (resolve, reject) {
    var os = db.transaction(ZCAM_STORE, 'readwrite').objectStore(ZCAM_STORE);
    var g = os.get(id);
    g.onsuccess = function () {
      var rec = g.result;
      if (!rec || rec.status === 'done') { resolve(null); return; }
      var now = Date.now();
      var leased = rec.lease_until && rec.lease_until > now;
      // The page holds a live lease → leave it to the foreground drain.
      if (leased && rec.lease_owner !== ZCAM_SW_OWNER) { resolve(null); return; }
      rec.lease_owner = ZCAM_SW_OWNER;
      rec.lease_until = now + ZCAM_SW_LEASE_MS;
      rec.status = 'uploading';
      rec.updated_at = now;
      var p = os.put(rec);
      p.onsuccess = function () { resolve(rec); };
      p.onerror   = function () { reject(p.error); };
    };
    g.onerror = function () { reject(g.error); };
  });
}

// Clear our lease (and optionally patch status/tries) so a later sync — or the
// page on next foreground — can retry. No-op if the record is already gone.
function zcamRelease(db, id, patch) {
  return new Promise(function (resolve) {
    var os = db.transaction(ZCAM_STORE, 'readwrite').objectStore(ZCAM_STORE);
    var g = os.get(id);
    g.onsuccess = function () {
      var rec = g.result;
      if (!rec) { resolve(false); return; }
      rec.lease_owner = null;
      rec.lease_until = 0;
      if (patch) Object.keys(patch).forEach(function (k) { rec[k] = patch[k]; });
      rec.updated_at = Date.now();
      var p = os.put(rec);
      p.onsuccess = function () { resolve(true); };
      p.onerror   = function () { resolve(false); };
    };
    g.onerror = function () { resolve(false); };
  });
}

// The upload Blob for a record. The camera stores the ORIGINAL bytes as an
// ArrayBuffer (`buf`), because iOS Safari can't reliably store Blobs in
// IndexedDB; new Blob([buf]) is byte-identical, so EXIF/GPS is preserved. Null
// when the record holds no bytes.
function zcamBlob(rec) {
  if (!rec || !rec.buf) { return null; }
  try { return new Blob([rec.buf], { type: rec.type || 'application/octet-stream' }); }
  catch (e) { return null; }
}

// POST one record with an abort timeout, so a hung request rejects (and frees
// the lease) instead of holding the SW — and the record — open indefinitely.
function zcamPost(rec) {
  var blob = zcamBlob(rec);
  // Never send an EMPTY body or one of the wrong size (iOS can read a record back
  // before its bytes are there). Answering false marks the record failed; a later
  // drain tries again when the bytes can be read.
  if (!blob || !blob.size || (rec.size && blob.size !== rec.size)) {
    return Promise.resolve(false); // no usable bytes this attempt → leave for retry
  }
  var ctrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
  var timer = ctrl ? setTimeout(function () { ctrl.abort(); }, ZCAM_SW_FETCH_MS) : null;
  var fd = new FormData();
  fd.append('action', 'zcam_save_photo');
  fd.append('nonce', rec.nonce || '');
  fd.append('photo', blob, rec.filename);       // ORIGINAL bytes → EXIF preserved
  fd.append('capture_uid', rec.capture_uid || ''); // server-side dedupe
  if (rec.captured_at) fd.append('captured_at', rec.captured_at);
  if (rec.gps_lat != null) fd.append('gps_lat', rec.gps_lat);
  if (rec.gps_lng != null) fd.append('gps_lng', rec.gps_lng);
  if (rec.meta && rec.meta.geo_source) fd.append('geo_source', rec.meta.geo_source);
  if (rec.meta && rec.meta.time_source) fd.append('time_source', rec.meta.time_source);
  // The rest of what the camera's own form sends (its buildUploadForm()), by the same names, in the same order: the fix's
  // accuracy or why there is none, the job, what the photo was taken for, and what the camera's one line said at the
  // shutter. Both builders forward meta keys BY NAME, so a key the camera adds later must be added here too
  // (tests/js/sw-camera-form.test.mjs runs both and fails on any difference). The server keeps one photo per
  // capture_uid, so a record the page also sends is not counted twice.
  if (rec.meta && rec.meta.gps_accuracy != null) fd.append('gps_accuracy', rec.meta.gps_accuracy);
  if (rec.meta && rec.meta.geo_reason) fd.append('geo_reason', rec.meta.geo_reason);
  if (rec.meta && rec.meta.job_id) fd.append('job_id', rec.meta.job_id);
  if (rec.meta && rec.meta['for'] && typeof rec.meta['for'] === 'object') {
    fd.append('for_app', rec.meta['for'].app || ''); fd.append('for_kind', rec.meta['for'].kind || ''); fd.append('for_ref', rec.meta['for'].ref || '');
  }
  if (rec.meta && (rec.meta.see_shown === 'on' || rec.meta.see_shown === 'watch' || rec.meta.see_shown === 'none')) fd.append('see_shown', rec.meta.see_shown);
  if (rec.note) fd.append('note', rec.note); // photo purpose
  var opts = { method: 'POST', body: fd, credentials: 'same-origin' };
  // Signed with the wp_rest nonce taken at the shutter (rec.rest_nonce) in the
  // standard X-WP-Nonce header; the form's `nonce` field is the server's second way.
  if (rec.rest_nonce) opts.headers = { 'X-WP-Nonce': rec.rest_nonce };
  if (ctrl) opts.signal = ctrl.signal;
  return fetch(rec.ajaxurl, opts)
    .then(function (resp) { return resp.json(); })
    .then(function (j) { return !!(j && j.success); })
    .catch(function () { return false; })
    .then(function (ok) { if (timer) clearTimeout(timer); return ok; });
}

function zcamDrain() {
  return zcamOpen().then(function (db) {
    return zcamGetAll(db).then(function (items) {
      var now = Date.now();
      var pending = items
        // Don't even consider a record the PAGE is actively uploading (a live
        // lease it owns) — that's the foreground drain's; we'd only double-POST.
        .filter(function (r) {
          if (r.status === 'done') return false;
          if (r.lease_until && r.lease_until > now && r.lease_owner !== ZCAM_SW_OWNER) return false;
          return true;
        })
        .sort(function (a, b) { return a.created_at - b.created_at; });

      var hadFailure = false;

      // Sequential so we don't hammer a weak connection.
      return pending.reduce(function (chain, rec) {
        return chain.then(function () {
          if (!rec.ajaxurl) return; // can't post without the endpoint
          // CLAIM atomically. If we lost the race (page grabbed it just now),
          // skip — but count it as "still pending" so the sync is retried.
          return zcamClaim(db, rec.id).then(function (claimed) {
            if (!claimed) { hadFailure = true; return; }
            return zcamPost(claimed).then(function (ok) {
              if (ok) { return zcamDelete(db, claimed.id); }
              // Failed: drop our lease + mark failed so a retry can reclaim it.
              hadFailure = true;
              return zcamRelease(db, claimed.id, { status: 'failed' });
            });
          });
        });
      }, Promise.resolve()).then(function () {
        // Reject so the browser retries the sync later if anything remains.
        if (hadFailure) return Promise.reject(new Error('zdz-upload-incomplete'));
      });
    });
  });
}
