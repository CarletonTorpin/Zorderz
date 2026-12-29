/**
 * Zorderz Camera: the durable upload queue.
 *
 * IndexedDB-backed queue that is the SOURCE OF TRUTH for photo uploads.
 * The original camera file (Blob/File) is persisted the instant the shutter
 * fires, BEFORE any network call — so a capture survives reload, crash,
 * backgrounding, tab close, and offline. Both the page (foreground drain)
 * and the Service Worker (Background Sync) read and drain this same store.
 *
 * A record is "done" only when its row is deleted. That is what makes the
 * pipeline lossless.
 *
 * Record shape:
 *   {
 *     id:          autoincrement (key),
 *     capture_uid: string,          // idempotency key (dedupes server-side on retry)
 *     buf:         ArrayBuffer,     // the ORIGINAL bytes (EXIF kept)
 *     filename:    string,
 *     type:        string,          // mime (used to rebuild the Blob from `buf`)
 *     size:        number,          // the byte length at capture: an uploader refuses a
 *                                   // read-back that is empty or short
 *     captured_at: string|null,     // "YYYY-MM-DD HH:MM:SS" (client EXIF, HEIC-safe)
 *     gps_lat:     number|null,
 *     gps_lng:     number|null,
 *     meta:        object,          // e.g. { geo_source: 'exif' | 'device_fallback' }
 *     note:        string,          // optional photo purpose → server description
 *     ajaxurl:     string,          // persisted so the SW (no window.zcamWidget) can POST
 *     nonce:       string,          // the widget's own nonce (form field); the server takes either
 *     rest_nonce:  string,          // the theme's wp_rest nonce (zdzData.nonce) at the shutter,
 *                                   // sent as X-WP-Nonce by the page and the service worker
 *     status:      'pending' | 'uploading' | 'failed' | 'done',
 *     tries:       number,
 *     created_at:  number,         // epoch ms — when the capture was queued
 *     updated_at:  number,         // epoch ms — last status change (drives stuck-upload recovery)
 *     lease_owner: 'fg' | 'sw' | 'refused' | null,  // which drain currently owns this record
 *     lease_until: number,         // epoch ms — lease expiry (0/absent = unleased)
 *     refused:     true|absent,    // the photo check refused it: held under a lease no drain owns, so neither the
 *     refused_msg: string|absent   // page nor the service worker sends it again; only Discard removes it
 *   }
 *
 * `meta` also carries, when they apply: gps_accuracy, geo_reason, time_source, job_id, for ({ app, kind, ref }: what
 * another app opened the camera for) and see_shown ('on' | 'watch' | 'none': what the photo reader's line said at the
 * shutter). Both uploaders forward them by name.
 *
 * Why the bytes are an ArrayBuffer, and why `size` is kept: iOS Safari's IndexedDB does not store Blob or File values
 * reliably (one can come back empty or unreadable, and an upload streamed from it never completes), and it can return an
 * EMPTY ArrayBuffer when a large record is read straight back after it was written. So the original bytes are stored as
 * a plain ArrayBuffer, bufToBlob() makes a byte-identical Blob from it (nothing is re-encoded: EXIF and GPS stay), and
 * an uploader checks the read-back against `size` before it sends anything. widget.js also keeps the captured bytes in
 * memory for the session.
 *
 * DB_VER goes up only when a store or an index changes, not for a new property of a record: the service worker opens the
 * same database and has no upgrade step.
 */
(function (global) {
  'use strict';

  var DB_NAME  = 'zdz-camera';
  var DB_VER   = 1;
  var STORE    = 'uploads';
  var SYNC_TAG = 'zdz-upload-sync';

  function openDB() {
    return new Promise(function (resolve, reject) {
      if (!global.indexedDB) { reject(new Error('no-indexeddb')); return; }
      var req = indexedDB.open(DB_NAME, DB_VER);
      req.onupgradeneeded = function (e) {
        var db = e.target.result;
        if (!db.objectStoreNames.contains(STORE)) {
          var os = db.createObjectStore(STORE, { keyPath: 'id', autoIncrement: true });
          os.createIndex('status', 'status', { unique: false });
          os.createIndex('created_at', 'created_at', { unique: false });
        }
      };
      req.onsuccess = function () { resolve(req.result); };
      req.onerror   = function () { reject(req.error); };
    });
  }

  function store(db, mode) {
    return db.transaction(STORE, mode).objectStore(STORE);
  }

  function uid() {
    if (global.crypto && global.crypto.randomUUID) return global.crypto.randomUUID();
    return 'c' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
  }

  /* ── Bytes ↔ Blob (why: see the top of this file) ─────────────────────────── */

  // Read a File/Blob to an ArrayBuffer. Prefers the modern Blob.arrayBuffer();
  // falls back to FileReader for older Safari. Never re-encodes the bytes.
  function readToBuffer(file) {
    if (!file) return Promise.reject(new Error('no-file'));
    if (typeof file.arrayBuffer === 'function') {
      return file.arrayBuffer();
    }
    return new Promise(function (resolve, reject) {
      try {
        var fr = new FileReader();
        fr.onload = function () { resolve(fr.result); };
        fr.onerror = function () { reject(fr.error || new Error('read-failed')); };
        fr.readAsArrayBuffer(file);
      } catch (e) { reject(e); }
    });
  }

  // The upload Blob for a record, with its original mime so the server stores the
  // right type. Null when the record has no usable bytes.
  function bufToBlob(rec) {
    if (!rec || !rec.buf) return null;
    try { return new Blob([rec.buf], { type: rec.type || 'application/octet-stream' }); }
    catch (e) { return null; }
  }

  /**
   * Persist a capture. Resolves with the stored record (including its id)
   * once it is durably written — at that point the capture is SAFE.
   *
   * @param {Blob|File} file   Original device file (do NOT re-encode).
   * @param {Object}    prov   { captured_at, gps_lat, gps_lng } — any may be null.
   * @param {Object}    meta   Extra metadata (e.g. { geo_source }).
   * @param {Object}    auth   { ajaxurl, nonce, rest_nonce, note } captured at
   *                           shutter time (rest_nonce = zdzData's wp_rest nonce,
   *                           sent as X-WP-Nonce by page AND SW).
   */
  function add(file, prov, meta, auth) {
    // Read the bytes BEFORE opening the write tx (a FileReader/arrayBuffer read
    // can't run inside an IndexedDB transaction without it auto-closing).
    return readToBuffer(file).then(function (buf) {
      return openDB().then(function (db) {
        return new Promise(function (resolve, reject) {
          prov = prov || {}; meta = meta || {}; auth = auth || {};
          var rec = {
            capture_uid: uid(),
            buf: buf,                       // ORIGINAL bytes (iOS-safe) — EXIF intact
            filename: (file && file.name) || ('photo-' + Date.now() + '.jpg'),
            type: (file && file.type) || 'image/jpeg',
            size: (buf && buf.byteLength) || 0, // read-back integrity check
            captured_at: prov.captured_at || null,
            gps_lat: (prov.gps_lat != null) ? prov.gps_lat : null,
            gps_lng: (prov.gps_lng != null) ? prov.gps_lng : null,
            meta: meta,
            note: auth.note || '',         // photo purpose; travels with the record
            // Only the names written here are kept; anything else (gps_accuracy,
            // the job) rides inside `meta`, which is stored whole.
            ajaxurl: auth.ajaxurl || '',
            nonce: auth.nonce || '',
            rest_nonce: auth.rest_nonce || '',
            status: 'pending',
            tries: 0,
            created_at: Date.now(),
            updated_at: Date.now()
          };
          var r = store(db, 'readwrite').add(rec);
          r.onsuccess = function () { rec.id = r.result; resolve(rec); };
          r.onerror   = function () { reject(r.error); };
        });
      });
    });
  }

  function all() {
    return openDB().then(function (db) {
      return new Promise(function (resolve, reject) {
        var r = store(db, 'readonly').getAll();
        r.onsuccess = function () { resolve(r.result || []); };
        r.onerror   = function () { reject(r.error); };
      });
    });
  }

  function get(id) {
    return openDB().then(function (db) {
      return new Promise(function (resolve, reject) {
        var r = store(db, 'readonly').get(id);
        r.onsuccess = function () { resolve(r.result || null); };
        r.onerror   = function () { reject(r.error); };
      });
    });
  }

  function update(id, patch) {
    return openDB().then(function (db) {
      return new Promise(function (resolve, reject) {
        var os = store(db, 'readwrite');
        var g = os.get(id);
        g.onsuccess = function () {
          var rec = g.result;
          if (!rec) { resolve(null); return; }
          Object.keys(patch).forEach(function (k) { rec[k] = patch[k]; });
          var p = os.put(rec);
          p.onsuccess = function () { resolve(rec); };
          p.onerror   = function () { reject(p.error); };
        };
        g.onerror = function () { reject(g.error); };
      });
    });
  }

  function remove(id) {
    return openDB().then(function (db) {
      return new Promise(function (resolve, reject) {
        var r = store(db, 'readwrite').delete(id);
        r.onsuccess = function () { resolve(true); };
        r.onerror   = function () { reject(r.error); };
      });
    });
  }

  /* ── Upload lease (single-uploader coordination) ───────────────────────────
   * The page (foreground drain) and the Service Worker (Background-Sync drain)
   * both read and drain THIS SAME store. Without coordination each could pick up
   * the same record and POST the original file twice at once: two
   * media_handle_upload() calls then make thumbnails of one big HEIC at the same
   * time, and both stall.
   *
   * `claim()` is a cooperative lease: a drain may upload a record ONLY if it
   * wins the claim. The claim is atomic w.r.t. other claims because the
   * read-modify-write happens inside ONE readwrite transaction (IndexedDB
   * serializes overlapping readwrite tx on the same store). A lease has an
   * owner tag and an expiry, so a drain that dies mid-upload (tab closed, SW
   * killed) cannot wedge the record forever — the lease simply expires and the
   * next drain reclaims it. If both do send one, the server keeps one photo per
   * capture_uid.
   *
   * @param {number} id     record id
   * @param {string} owner  'fg' (page) | 'sw' (service worker) — for diagnostics
   * @param {number} ttlMs  lease duration; must exceed the uploader's own timeout
   * Resolves the claimed record on success, or null if it's already actively
   * leased by someone else, missing, or already done.
   */
  function claim(id, owner, ttlMs) {
    return openDB().then(function (db) {
      return new Promise(function (resolve, reject) {
        var os = store(db, 'readwrite');
        var g = os.get(id);
        g.onsuccess = function () {
          var rec = g.result;
          if (!rec || rec.status === 'done') { resolve(null); return; }
          var now = Date.now();
          var leased = rec.lease_until && rec.lease_until > now;
          // Someone else holds a live lease → don't touch it.
          if (leased && rec.lease_owner !== owner) { resolve(null); return; }
          rec.lease_owner = owner;
          rec.lease_until = now + (ttlMs || 60000);
          rec.status = 'uploading';
          rec.updated_at = now;
          var p = os.put(rec);
          p.onsuccess = function () { resolve(rec); };
          p.onerror   = function () { reject(p.error); };
        };
        g.onerror = function () { reject(g.error); };
      });
    });
  }

  /**
   * Release a lease (clear owner/expiry). Optionally fold in a status/`tries`
   * patch in the SAME write (e.g. set 'failed' and bump tries on a failed
   * attempt). Does nothing if the record is gone (already removed on success).
   */
  function release(id, patch) {
    return openDB().then(function (db) {
      return new Promise(function (resolve, reject) {
        var os = store(db, 'readwrite');
        var g = os.get(id);
        g.onsuccess = function () {
          var rec = g.result;
          if (!rec) { resolve(null); return; }
          rec.lease_owner = null;
          rec.lease_until = 0;
          if (patch) Object.keys(patch).forEach(function (k) { rec[k] = patch[k]; });
          rec.updated_at = Date.now();
          var p = os.put(rec);
          p.onsuccess = function () { resolve(rec); };
          p.onerror   = function () { reject(p.error); };
        };
        g.onerror = function () { reject(g.error); };
      });
    });
  }

  // True if a record currently has a live lease held by someone OTHER than
  // `owner`. Used by a drain to skip records another drain is actively working.
  function isLeasedByOther(rec, owner) {
    return !!(rec && rec.lease_until && rec.lease_until > Date.now() && rec.lease_owner !== owner);
  }

  global.ZCamQueue = {
    add: add, all: all, get: get, update: update, remove: remove,
    claim: claim, release: release, isLeasedByOther: isLeasedByOther,
    bufToBlob: bufToBlob, readToBuffer: readToBuffer,
    DB_NAME: DB_NAME, DB_VER: DB_VER, STORE: STORE, SYNC_TAG: SYNC_TAG
  };
})(window);


/**
 * Zorderz Camera: the durable queue for video.
 *
 * A database of its own ('zdz-camera-video'): the service worker opens the photo
 * database at a fixed version and must never meet a different one.
 *
 * It follows the photo queue's rules (original bytes in an ArrayBuffer, the size
 * recorded for the read-back check, one uploader at a time by lease, one saved
 * clip per capture_uid) and is shaped for streaming: one CLIP (a single
 * MediaRecorder session, 2 minutes at most) is an ordered set of CHUNKS emitted
 * by ondataavailable. Chunks upload while recording, so at Stop nearly
 * everything is on the server.
 *
 * Two stores:
 *   clips:  keyPath 'capture_uid'  — one row per clip; the manifest + status.
 *           { capture_uid, reel_id, seq, mime, width, height, duration_ms,
 *             captured_at, gps_lat, gps_lng, geo_source, gps_accuracy, job_id,
 *             note, status:'recording'|'complete'|'finalizing'|'done',
 *             total_chunks(null until complete), ajaxurl, rest_nonce, nonce,
 *             created_at, updated_at }
 *   chunks: keyPath 'id' autoinc — the bytes. Index 'uid' groups a clip's chunks.
 *           { id, capture_uid, idx, buf(ArrayBuffer), size, type,
 *             status:'pending'|'uploading'|'done', tries, lease_owner, lease_until,
 *             created_at, updated_at }
 *
 * A clip is "done" (row and chunks deleted) only after the server has answered
 * finalize, so a reload, a crash or no signal loses nothing, as with photos.
 */
(function (global) {
  'use strict';

  var VDB_NAME = 'zdz-camera-video';
  var VDB_VER  = 1;
  var CLIPS    = 'clips';
  var CHUNKS   = 'chunks';

  function vOpen() {
    return new Promise(function (resolve, reject) {
      if (!global.indexedDB) { reject(new Error('no-indexeddb')); return; }
      var req = indexedDB.open(VDB_NAME, VDB_VER);
      req.onupgradeneeded = function (e) {
        var db = e.target.result;
        if (!db.objectStoreNames.contains(CLIPS)) {
          db.createObjectStore(CLIPS, { keyPath: 'capture_uid' });
        }
        if (!db.objectStoreNames.contains(CHUNKS)) {
          var cs = db.createObjectStore(CHUNKS, { keyPath: 'id', autoIncrement: true });
          cs.createIndex('uid', 'capture_uid', { unique: false });
          cs.createIndex('status', 'status', { unique: false });
        }
      };
      req.onsuccess = function () { resolve(req.result); };
      req.onerror   = function () { reject(req.error); };
    });
  }

  function vuid() {
    if (global.crypto && global.crypto.randomUUID) return global.crypto.randomUUID();
    return 'v' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
  }

  // Reuse the photo module's byte helpers if present; fall back to local copies.
  function toBuffer(file) {
    if (global.ZCamQueue && ZCamQueue.readToBuffer) return ZCamQueue.readToBuffer(file);
    if (typeof file.arrayBuffer === 'function') return file.arrayBuffer();
    return new Promise(function (resolve, reject) {
      var fr = new FileReader();
      fr.onload = function () { resolve(fr.result); };
      fr.onerror = function () { reject(fr.error || new Error('read-failed')); };
      fr.readAsArrayBuffer(file);
    });
  }
  function chunkToBlob(rec) {
    if (rec && rec.buf) { try { return new Blob([rec.buf], { type: rec.type || 'application/octet-stream' }); } catch (e) {} }
    return null;
  }

  /** Create the clip manifest row (status 'recording'). Resolves the clip. */
  function startClip(manifest) {
    manifest = manifest || {};
    return vOpen().then(function (db) {
      return new Promise(function (resolve, reject) {
        var now = Date.now();
        var rec = {
          capture_uid: manifest.capture_uid || vuid(),
          reel_id: manifest.reel_id || '',
          seq: (manifest.seq != null) ? manifest.seq : 0,
          mime: manifest.mime || 'video/mp4',
          width: manifest.width || 0,
          height: manifest.height || 0,
          duration_ms: manifest.duration_ms || 0,
          captured_at: manifest.captured_at || null,
          gps_lat: (manifest.gps_lat != null) ? manifest.gps_lat : null,
          gps_lng: (manifest.gps_lng != null) ? manifest.gps_lng : null,
          geo_source: manifest.geo_source || null,
          gps_accuracy: (manifest.gps_accuracy != null) ? manifest.gps_accuracy : null,
          job_id: manifest.job_id || 0,
          note: manifest.note || '',
          status: 'recording',
          total_chunks: null,
          ajaxurl: manifest.ajaxurl || '',
          rest_nonce: manifest.rest_nonce || '',
          nonce: manifest.nonce || '',
          created_at: now,
          updated_at: now
        };
        var r = vStore(db, CLIPS, 'readwrite').put(rec);
        r.onsuccess = function () { resolve(rec); };
        r.onerror   = function () { reject(r.error); };
      });
    });
  }

  function vStore(db, name, mode) { return db.transaction(name, mode).objectStore(name); }

  /**
   * Persist one recorder chunk. Resolves once durably written (the chunk is SAFE
   * from that instant). Stores the ORIGINAL bytes as an ArrayBuffer (iOS-safe).
   */
  function addChunk(capture_uid, idx, blob) {
    return toBuffer(blob).then(function (buf) {
      return vOpen().then(function (db) {
        return new Promise(function (resolve, reject) {
          var rec = {
            capture_uid: capture_uid,
            idx: idx,
            buf: buf,
            size: (buf && buf.byteLength) || 0,
            type: (blob && blob.type) || 'video/mp4',
            status: 'pending',
            tries: 0,
            lease_owner: null,
            lease_until: 0,
            created_at: Date.now(),
            updated_at: Date.now()
          };
          var r = vStore(db, CHUNKS, 'readwrite').add(rec);
          r.onsuccess = function () { rec.id = r.result; resolve(rec); };
          r.onerror   = function () { reject(r.error); };
        });
      });
    });
  }

  function updateClip(capture_uid, patch) {
    return vOpen().then(function (db) {
      return new Promise(function (resolve, reject) {
        var os = vStore(db, CLIPS, 'readwrite');
        var g = os.get(capture_uid);
        g.onsuccess = function () {
          var rec = g.result;
          if (!rec) { resolve(null); return; }
          Object.keys(patch).forEach(function (k) { rec[k] = patch[k]; });
          rec.updated_at = Date.now();
          var p = os.put(rec);
          p.onsuccess = function () { resolve(rec); };
          p.onerror   = function () { reject(p.error); };
        };
        g.onerror = function () { reject(g.error); };
      });
    });
  }

  function allClips() {
    return vOpen().then(function (db) {
      return new Promise(function (resolve, reject) {
        var r = vStore(db, CLIPS, 'readonly').getAll();
        r.onsuccess = function () { resolve(r.result || []); };
        r.onerror   = function () { reject(r.error); };
      });
    });
  }

  /** Clips not yet fully uploaded — used on relaunch to resume. */
  function incompleteClips() {
    return allClips().then(function (cs) {
      return cs.filter(function (c) { return c.status !== 'done'; });
    });
  }

  /** A clip's chunks, sorted by idx. */
  function chunksFor(capture_uid) {
    return vOpen().then(function (db) {
      return new Promise(function (resolve, reject) {
        var idx = vStore(db, CHUNKS, 'readonly').index('uid');
        var r = idx.getAll(IDBKeyRange.only(capture_uid));
        r.onsuccess = function () {
          var arr = (r.result || []).sort(function (a, b) { return a.idx - b.idx; });
          resolve(arr);
        };
        r.onerror = function () { reject(r.error); };
      });
    });
  }

  /** Oldest pending, unleased chunk for a clip (drain order = idx order). */
  function nextChunk(capture_uid, owner) {
    return chunksFor(capture_uid).then(function (arr) {
      var now = Date.now();
      for (var i = 0; i < arr.length; i++) {
        var c = arr[i];
        if (c.status === 'done') continue;
        var leased = c.lease_until && c.lease_until > now && c.lease_owner !== owner;
        if (leased) continue;
        return c;
      }
      return null;
    });
  }

  function claimChunk(id, owner, ttlMs) {
    return vOpen().then(function (db) {
      return new Promise(function (resolve, reject) {
        var os = vStore(db, CHUNKS, 'readwrite');
        var g = os.get(id);
        g.onsuccess = function () {
          var rec = g.result;
          if (!rec || rec.status === 'done') { resolve(null); return; }
          var now = Date.now();
          if (rec.lease_until && rec.lease_until > now && rec.lease_owner !== owner) { resolve(null); return; }
          rec.lease_owner = owner; rec.lease_until = now + (ttlMs || 60000);
          rec.status = 'uploading'; rec.updated_at = now;
          var p = os.put(rec);
          p.onsuccess = function () { resolve(rec); };
          p.onerror   = function () { reject(p.error); };
        };
        g.onerror = function () { reject(g.error); };
      });
    });
  }

  function releaseChunk(id, patch) {
    return vOpen().then(function (db) {
      return new Promise(function (resolve, reject) {
        var os = vStore(db, CHUNKS, 'readwrite');
        var g = os.get(id);
        g.onsuccess = function () {
          var rec = g.result;
          if (!rec) { resolve(null); return; }
          rec.lease_owner = null; rec.lease_until = 0;
          if (patch) Object.keys(patch).forEach(function (k) { rec[k] = patch[k]; });
          rec.updated_at = Date.now();
          var p = os.put(rec);
          p.onsuccess = function () { resolve(rec); };
          p.onerror   = function () { reject(p.error); };
        };
        g.onerror = function () { reject(g.error); };
      });
    });
  }

  /** Delete a clip's manifest and all its chunks, once the server has answered finalize. */
  function removeClip(capture_uid) {
    return chunksFor(capture_uid).then(function (arr) {
      return vOpen().then(function (db) {
        return new Promise(function (resolve, reject) {
          var tx = db.transaction([CLIPS, CHUNKS], 'readwrite');
          tx.objectStore(CLIPS).delete(capture_uid);
          var cs = tx.objectStore(CHUNKS);
          arr.forEach(function (c) { cs.delete(c.id); });
          tx.oncomplete = function () { resolve(true); };
          tx.onerror    = function () { reject(tx.error); };
        });
      });
    });
  }

  global.ZCamVideoQueue = {
    startClip: startClip, addChunk: addChunk,
    updateClip: updateClip, incompleteClips: incompleteClips,
    chunksFor: chunksFor, nextChunk: nextChunk,
    claimChunk: claimChunk, releaseChunk: releaseChunk,
    removeClip: removeClip,
    chunkToBlob: chunkToBlob, uid: vuid
  };
})(window);
