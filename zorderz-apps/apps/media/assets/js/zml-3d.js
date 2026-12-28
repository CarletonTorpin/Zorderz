/**
 * Add 3D: spatial photos, spatial videos and 3D scans.
 *
 *   pick ───► each file is read here (both views? how far apart? depth? how many points?) and the list says so
 *   Upload ─► a preview picture drawn here ─► zml_3d_begin (a ticket) ─► the media gateway: /up/begin, 8 MiB parts (two
 *             at a time, each tried up to 6 times), /up/finish ─► zml_3d_done (the row, with the preview)
 *
 * The file goes untouched from this device to the gateway: nothing is converted, and nothing of it is sent to the site.
 * Loaded only for someone who may add 3D files (ZML_3D::enqueue()); the server decides again on every call.
 *
 * window.ZML3D = { open(surface), inspect(file), poster(file, info) }.
 */
(function () {
  'use strict';
  var cfg = function () { return window.zmlApp || {}; };
  var d3 = function () { return cfg().d3 || {}; };
  var kit = function () { return window.ZDZ && window.ZDZ.ui; };
  var $ = function (id) { return document.getElementById(id); };
  var esc = function (s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };   // safe in an attribute too
  var toast = function (m, k) { if (kit() && kit().toast) kit().toast(m, k ? { kind: k } : undefined); };
  var wait = function (ms) { return new Promise(function (r) { setTimeout(r, ms); }); };

  /** A number as this business writes one (the separators of the Business Profile). */
  function num(n, places) {
    var l = (window.zdzData && window.zdzData.l10n) || {}, p = Number(n).toFixed(places || 0).split('.');
    p[0] = p[0].replace(/\B(?=(\d{3})+(?!\d))/g, l.thousands == null ? ',' : l.thousands);
    return p.join(l.decimal || '.');
  }
  function size(n) { return n < 1048576 ? num(Math.max(1, Math.round(n / 1024))) + ' KB' : num(n / 1048576, n < 10485760 ? 2 : (n < 104857600 ? 1 : 0)) + ' MB'; }

  /* ── the reader ─────────────────────────────────────────────────────────────────────────────────
   * HEIC photos and QuickTime / MP4 videos are both made of boxes: a size, four letters, then what is inside. The boxes
   * say whether a file still holds two views, which is what gets lost when a phone converts it on the way. */

  var fcc = function (dv, p) { return String.fromCharCode(dv.getUint8(p), dv.getUint8(p + 1), dv.getUint8(p + 2), dv.getUint8(p + 3)); };
  function bytes(file, off, len) { return file.slice(off, Math.min(file.size, off + len)).arrayBuffer().then(function (b) { return new DataView(b); }); }
  function boxes(dv, start, end) {
    var out = [], p = start;
    while (p + 8 <= end) {
      var len = dv.getUint32(p), h = 8, type = fcc(dv, p + 4);
      if (len === 1) { if (p + 16 > end) break; len = Number(dv.getBigUint64(p + 8)); h = 16; }
      else if (len === 0) len = end - p;
      if (len < h || p + len > end) break;
      out.push({ type: type, start: p, h: h, end: p + len }); p += len;
    }
    return out;
  }
  function kids(dv, b, skip) { return boxes(dv, b.start + b.h + (skip || 0), b.end); }
  function first(list, t) { return list.filter(function (x) { return x.type === t; })[0]; }
  function child(dv, b, t, skip) { return first(kids(dv, b, skip), t); }
  /** The boxes of the file itself: read one header at a time, never the whole file. */
  function top(file) {
    var out = [];
    function step(off) {
      if (off + 8 > file.size || out.length >= 500) return Promise.resolve(out);
      return bytes(file, off, 16).then(function (dv) {
        var len = dv.getUint32(0), h = 8, type = fcc(dv, 4);
        if (len === 1) { len = Number(dv.getBigUint64(8)); h = 16; } else if (len === 0) len = file.size - off;
        if (len < h) return out;
        out.push({ type: type, off: off, size: len, h: h });
        return step(off + len);
      });
    }
    return step(0);
  }
  /** A video's own notes (QuickTime metadata): the camera, the place, the time. */
  function videoNotes(dv, moov) {
    var out = {}, udta = child(dv, moov, 'udta');
    var meta = child(dv, moov, 'meta') || (udta && child(dv, udta, 'meta'));
    if (!meta) return out;
    var list = kids(dv, meta);
    if (!first(list, 'hdlr') && !first(list, 'keys')) list = kids(dv, meta, 4);
    var keys = first(list, 'keys'), ilst = first(list, 'ilst');
    if (!keys || !ilst) return out;
    var names = [], p = keys.start + keys.h + 8;
    while (p + 8 <= keys.end) {
      var s = dv.getUint32(p); if (s < 8) break;
      var k = ''; for (var i = p + 8; i < p + s; i++) k += String.fromCharCode(dv.getUint8(i));
      names.push(k); p += s;
    }
    boxes(dv, ilst.start + ilst.h, ilst.end).forEach(function (it) {
      var name = names[dv.getUint32(it.start + 4) - 1], d = first(boxes(dv, it.start + it.h, it.end), 'data');
      if (d && name && (dv.getUint32(d.start + 8) & 0xffffff) === 1) out[name] = new TextDecoder().decode(new Uint8Array(dv.buffer, dv.byteOffset + d.start + 16, d.end - d.start - 16));
    });
    return out;
  }
  function place(s) {
    var m = /^([+-]\d{1,2}(?:\.\d+)?)([+-]\d{1,3}(?:\.\d+)?)/.exec(String(s || ''));
    var lat = m ? parseFloat(m[1]) : 0, lng = m ? parseFloat(m[2]) : 0;
    return m && Math.abs(lat) <= 90 && Math.abs(lng) <= 180 && (lat || lng) ? { lat: lat, lng: lng } : null;
  }
  /** The camera's name as the file gives it, when it is a plain name. */
  function camera(s) { s = String(s || '').trim(); return /^[A-Za-z0-9][A-Za-z0-9 ()+.,_\/-]{0,39}$/.test(s) ? s : undefined; }

  var KEEP = 'Pick it again and keep the original (Options → Current).';

  function readVideo(file) {
    var info = { kind: 'spatial_video', what: 'Video' };
    return top(file).then(function (tops) {
      var m = first(tops, 'moov');
      if (!m || m.size > 64 * 1048576) { info.verdict = ['info', 'Could not read this video', '']; return info; }
      return bytes(file, m.off, m.size).then(function (dv) {
        var moov = { type: 'moov', start: 0, h: m.h, end: m.size }, vid = null, mvhd = child(dv, moov, 'mvhd');
        if (mvhd) {
          var o = mvhd.start + mvhd.h + 4, wide = dv.getUint8(mvhd.start + mvhd.h) === 1;
          var scale = dv.getUint32(o + (wide ? 16 : 8)), len = wide ? Number(dv.getBigUint64(o + 20)) : dv.getUint32(o + 12);
          if (scale > 0) info.duration_ms = Math.round(len * 1000 / scale);
        }
        boxes(dv, moov.h, moov.end).filter(function (b) { return b.type === 'trak'; }).forEach(function (trak) {
          var mdia = child(dv, trak, 'mdia'), hdlr = mdia && child(dv, mdia, 'hdlr');
          if (!hdlr) return;
          var is = fcc(dv, hdlr.start + hdlr.h + 8);
          if (is === 'soun') info.sound = true;
          if (is !== 'vide' || vid) return;
          var minf = child(dv, mdia, 'minf'), stbl = minf && child(dv, minf, 'stbl'), stsd = stbl && child(dv, stbl, 'stsd');
          if (stsd) vid = boxes(dv, stsd.start + stsd.h + 8, stsd.end)[0] || null;
        });
        var notes = videoNotes(dv, moov), at = place(notes['com.apple.quicktime.location.ISO6709']);
        info.model = camera(notes['com.apple.quicktime.model']);
        info.location = !!at;
        if (at) info._at = at;
        // the clock time where it was filmed, as the file has it: never moved to this device's own time zone
        var t = /^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})/.exec(notes['com.apple.quicktime.creationdate'] || '');
        if (t) info._when = t[1] + ' ' + t[2];
        if (!vid) { info.verdict = ['info', 'No picture in this video', '']; return info; }
        info.codec = vid.type;
        info.frame = dv.getUint16(vid.start + vid.h + 24) + 'x' + dv.getUint16(vid.start + vid.h + 26);
        var sub = boxes(dv, vid.start + vid.h + 78, vid.end), vexu = first(sub, 'vexu'), hfov = first(sub, 'hfov'), both = false;
        if (hfov) info.fov_deg = dv.getUint32(hfov.start + hfov.h) / 1000;
        var eyes = vexu && child(dv, vexu, 'eyes');
        if (eyes) {
          var ek = kids(dv, eyes), stri = first(ek, 'stri'), cams = first(ek, 'cams'), cmfy = first(ek, 'cmfy');
          var blin = cams && child(dv, cams, 'blin'), dadj = cmfy && child(dv, cmfy, 'dadj');
          if (stri) both = (dv.getUint8(stri.start + stri.h + 4) & 3) === 3;
          if (blin) info.baseline_mm = dv.getUint32(blin.start + blin.h + 4) / 1000;
          if (dadj) info.disparity = dv.getInt32(dadj.start + dadj.h + 4) / 100;
        }
        var two = !!first(sub, 'lhvC');
        info.views = two || (vexu && both) ? 2 : 1;   // both eyes may lie in one track
        if (vexu && both) info.verdict = ['kept', '3D kept: both eyes', info.baseline_mm ? 'Lenses ' + num(info.baseline_mm, 1) + ' mm apart' : 'How far apart the lenses are was not found.'];
        else if (two) info.verdict = ['info', 'Two views, with nothing that says it is 3D', 'It can still be added.'];
        else if (vid.type === 'avc1' || vid.type === 'avc3') info.verdict = ['lost', 'Flat: this copy was converted', 'Only one view came through. ' + KEEP];
        else info.verdict = ['lost', 'Flat video (one view)', 'Not filmed in a spatial mode, or converted on the way.'];
        return info;
      });
    });
  }

  function readHeic(file) {
    var info = { kind: 'spatial_photo', what: 'Photo (HEIC)' };
    return top(file).then(function (tops) {
      var m = first(tops, 'meta');
      if (!m || m.size > 32 * 1048576) { info.verdict = ['info', 'Could not read this photo', '']; return info; }
      return bytes(file, m.off, m.size).then(function (dv) {
        var list = kids(dv, { type: 'meta', start: 0, h: m.h, end: m.size }, 4);
        var pair = 0, grpl = first(list, 'grpl'), iprp = first(list, 'iprp'), ipco = iprp && child(dv, iprp, 'ipco'), lens = false, depth = false;
        if (grpl) kids(dv, grpl).forEach(function (g) { if (g.type === 'ster') pair = dv.getUint32(g.start + g.h + 8); });
        if (ipco) kids(dv, ipco).forEach(function (p) {
          if (p.type === 'cmin' || p.type === 'cmex') lens = true;
          if (p.type === 'auxC') {
            var s = ''; for (var i = p.start + p.h + 4; i < p.end && dv.getUint8(i); i++) s += String.fromCharCode(dv.getUint8(i));
            if (/depth|disparity|auxid:2/i.test(s)) depth = true;
          }
        });
        info.views = pair >= 2 ? 2 : 1; info.lens = lens; info.depth = depth;
        if (pair >= 2) info.verdict = ['kept', '3D kept: both pictures', lens ? 'With the lens measurements.' : 'The lens measurements were not found.'];
        else if (depth) info.verdict = ['kept', 'Depth kept: one picture with depth', 'Not a pair, but its depth came through.'];
        else info.verdict = ['lost', 'Flat photo: no 3D in this file', 'Not taken in a spatial or portrait mode, or converted on the way.'];
        return info;
      });
    });
  }

  function readScan(file, head) {
    var s = new TextDecoder('latin1').decode(new Uint8Array(head.buffer)), name = file.name.toLowerCase(), info = { kind: 'scan', what: '3D scan' }, m;
    var CLOUD = 'A point cloud that can be measured.', MESH = 'A surface, not the raw points.';
    if (head.byteLength >= 2 && head.getUint16(0) === 0xffd8) return { kind: '', what: 'Photo (JPEG)', verdict: ['lost', 'Flat: converted to JPEG', 'A JPEG holds one picture. ' + KEEP] };
    if (s.slice(0, 3) === 'ply') {
      m = /element vertex (\d+)/.exec(s); info.points = m ? Number(m[1]) : 0;
      m = /format (\S+)/.exec(s); info.format = 'PLY' + (m ? ' (' + m[1].replace(/_endian/, '') + ')' : '');
      info.verdict = ['kept', '3D scan: ' + (info.points ? num(info.points) + ' points' : 'point cloud'), CLOUD];
    } else if (s.slice(0, 4) === 'LASF' && head.byteLength >= 255) {
      info.points = head.getUint32(107, true) || Number(head.getBigUint64(247, true)); info.format = 'LAS';
      info.verdict = ['kept', '3D scan: ' + num(info.points) + ' points', CLOUD];
    } else if (s.slice(0, 8) === 'ASTM-E57') {
      info.format = 'E57'; info.verdict = ['kept', '3D scan (E57)', CLOUD];
    } else if (s.slice(0, 4) === 'PK\x03\x04') {
      var usd = /\.usd[ca]/.test(s);
      info.format = usd ? 'USDZ' : 'ZIP'; info.verdict = ['info', usd ? '3D model (USDZ)' : 'A zip file', usd ? MESH : 'Often a scan app\'s export.'];
    } else if (/\.obj$/.test(name)) {
      info.format = 'OBJ'; info.verdict = ['info', '3D model (OBJ)', MESH];
    } else if (/\.(xyz|pts|pcd|laz)$/.test(name)) {
      info.format = name.split('.').pop().toUpperCase(); info.verdict = ['kept', '3D scan (' + info.format + ')', CLOUD];
    } else {
      return { kind: '', what: 'Unknown', verdict: ['lost', 'Not a 3D file this can add', ''] };
    }
    return info;
  }

  /** Is the file's extension one the server takes? (The two lists are its own: ZML_3D::page_config().) */
  function takes(name) {
    var m = /\.([a-z0-9]{1,5})$/i.exec(name || '');
    return !!m && (',' + (d3().accept || '') + ',' + (d3().scans || '') + ',').indexOf(',.' + m[1].toLowerCase() + ',') !== -1;
  }
  function inspect(file) {
    return bytes(file, 0, 4096).then(function (head) {
      var four = head.byteLength >= 12 ? fcc(head, 4) : '', brand = four === 'ftyp' ? fcc(head, 8) : '', p;
      if (/^(?:hei[cxms]|m[is]f1)$/.test(brand)) p = readHeic(file);
      else if (brand || /^(wide|moov|mdat)$/.test(four)) p = readVideo(file);
      else p = Promise.resolve(readScan(file, head));
      return p.then(function (info) {
        if (info.kind && !takes(file.name)) { info.kind = ''; info.verdict = ['lost', 'Not a 3D file this can add', 'Its name must end in .heic, .mov, .ply or another 3D kind.']; }
        info.size = file.size;
        return info;
      });
    }).catch(function () { return { kind: '', size: file.size, verdict: ['info', 'Could not read this file', ''] }; });
  }

  /** What the server is told: the fields ZML_3D::clean_inspect() keeps. */
  function forServer(info) {
    var o = {};
    ['views', 'baseline_mm', 'fov_deg', 'disparity', 'points', 'duration_ms', 'depth', 'lens', 'location', 'model', 'codec', 'frame', 'format', 'sound'].forEach(function (k) {
      if (info[k] !== undefined && info[k] !== null) o[k] = info[k];
    });
    if (info.kind !== 'spatial_video') o.sound = false;   // a photo never carries sound
    if (/^spatial_/.test(info.kind) && /^(kept|lost)$/.test(info.verdict[0])) o.flat = isFlat(info);
    return o;
  }
  /** A photo or a video the store would take, read here and found with no 3D in it. One that could not be read is not called flat. */
  function isFlat(info) { return !!(info && /^spatial_/.test(info.kind || '') && info.verdict[0] === 'lost'); }

  function flatName(info) { return info && info.kind === 'spatial_photo' ? 'a flat photo' : 'a flat video'; }
  /** "Added 2 3D files and 1 flat file. 1 file left out." */
  function addedWords(n3, flat, out) {
    function files(n, kind) { return n + ' ' + (kind ? kind + ' ' : '') + (n === 1 ? 'file' : 'files'); }
    var got = []; if (n3) got.push(files(n3, '3D')); if (flat) got.push(files(flat, 'flat'));
    return 'Added ' + got.join(' and ') + '.' + (out ? ' ' + files(out) + ' left out.' : '');
  }

  /* ── the preview picture: drawn here, and all that WordPress keeps ─────────────────────────────── */

  var NO_PREVIEW = 'The preview could not be drawn. Try again.';
  function drawn(draw, w, h) {
    return new Promise(function (res) {
      var c = document.createElement('canvas'); c.width = w; c.height = h;
      draw(c.getContext('2d'), w, h);
      c.toBlob(res, 'image/jpeg', 0.82);
    });
  }
  function fit(w, h) { var s = Math.min(1, 1280 / Math.max(w, h)); return [Math.max(16, Math.round(w * s)), Math.max(16, Math.round(h * s))]; }
  /** A theme colour for a canvas, which takes no var(): read through a hidden element. */
  function color(token) {
    var el = document.createElement('span'); el.style.display = 'none'; el.style.color = 'var(' + token + ')';
    document.body.appendChild(el);
    var c = getComputedStyle(el).color; el.parentNode.removeChild(el);
    return c || 'gray';
  }
  /** For a scan, or a picture this browser cannot open: a plain card that says what the file is. */
  function card(info, file) {
    return drawn(function (ctx, w, h) {
      ctx.fillStyle = color('--sys-brand-dark'); ctx.fillRect(0, 0, w, h);
      ctx.fillStyle = color('--sys-text-inv'); ctx.font = '600 72px system-ui, sans-serif'; ctx.fillText(isFlat(info) ? 'Flat' : '3D', 64, 140);
      ctx.font = '40px system-ui, sans-serif';
      ctx.fillText(String((info.verdict && info.verdict[1]) || info.what || '3D file').slice(0, 40), 64, 230);
      ctx.fillText(String(file.name || '').slice(0, 40), 64, 300);
    }, 960, 720);
  }
  /** One frame of a photo or video, as this browser shows it. Fails after 15 seconds. */
  function frame(file, el, start, ready) {
    return new Promise(function (res, rej) {
      var url = URL.createObjectURL(file), over = false;
      function end(e, blob) {
        if (over) return;
        over = true; clearTimeout(t); URL.revokeObjectURL(url);
        if (el.pause) { try { el.pause(); el.removeAttribute('src'); el.load(); } catch (x) { /* nothing to stop */ } }
        if (e) rej(e); else res(blob);
      }
      var t = setTimeout(function () { end(new Error('timeout')); }, 15000);
      el.onerror = function () { end(new Error('decode')); };
      start(el, function () {
        if (over) return;
        var wh = ready(el);
        if (!wh[0]) { end(new Error('no frame')); return; }
        var s = fit(wh[0], wh[1]);
        drawn(function (ctx, w, h) { ctx.drawImage(el, 0, 0, w, h); }, s[0], s[1]).then(function (b) { end(null, b); }, end);
      });
      el.src = url;
    });
  }
  function fromImage(file) {
    return frame(file, new Image(), function (img, go) { img.onload = go; }, function (img) { return [img.naturalWidth, img.naturalHeight]; });
  }
  function fromVideo(file) {
    return frame(file, document.createElement('video'), function (v, go) {
      v.muted = true; v.playsInline = true; v.setAttribute('playsinline', ''); v.preload = 'auto';
      v.onloadeddata = function () { try { v.currentTime = Math.min(0.5, (v.duration || 1) / 2); } catch (e) { v.onerror(); } };
      v.onseeked = go;
    }, function (v) { return [v.videoWidth, v.videoHeight]; });
  }
  function poster(file, info) {
    var p = info.kind === 'spatial_photo' ? fromImage(file) : info.kind === 'spatial_video' ? fromVideo(file) : Promise.resolve(null);
    return p.catch(function () { return null; }).then(function (b) { return b && b.size ? b : card(info, file); })
      .catch(function () { throw new Error(NO_PREVIEW); });
  }

  /* ── when and where, from the file: never from this device's own clock or place ────────────────── */

  function sqlTime(d) {
    var p = function (n) { return (n < 10 ? '0' : '') + n; };
    return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds());
  }
  function whenWhere(file, info) {
    var out = {}, date = function (d) { return d instanceof Date && !isNaN(d) ? d : null; };
    if (info.kind === 'spatial_video') {
      if (info._when) out.captured_at = info._when;
      if (info._at) { out.gps_lat = info._at.lat.toFixed(7); out.gps_lng = info._at.lng.toFixed(7); }
      return Promise.resolve(out);
    }
    if (info.kind !== 'spatial_photo' || !window.exifr || typeof window.exifr.parse !== 'function') return Promise.resolve(out);
    return window.exifr.parse(file, { tiff: true, ifd0: true, exif: true, gps: true, pick: ['Model', 'DateTimeOriginal', 'CreateDate', 'GPSLatitude', 'GPSLongitude', 'GPSLatitudeRef', 'GPSLongitudeRef'] }).then(function (d) {
      var t = d && (date(d.DateTimeOriginal) || date(d.CreateDate));
      if (t) out.captured_at = sqlTime(t);
      if (d) info.model = camera(d.Model);
      if (d && typeof d.latitude === 'number' && typeof d.longitude === 'number') { out.gps_lat = d.latitude.toFixed(7); out.gps_lng = d.longitude.toFixed(7); info.location = true; }
      return out;
    }).catch(function () { return out; });
  }

  /* ── talking to the site and to the gateway ────────────────────────────────────────────────────── */

  // The gateway answers in code words; a row says what happened in plain ones.
  var LOST = 'Part of the file went missing on the way. Try again.', PASS = 'The 3D store did not accept this upload\u2019s pass. Try again.';
  var WORDS = {
    not_configured: 'The 3D store is switched off or not set up yet.',
    unauthorized: PASS, bad_ticket: PASS,
    exists: 'This one is already stored.',
    bad_length: 'The file changed while it was being sent. Pick it again.',
    bad_key: 'The 3D store refused the file\u2019s name. Tell an administrator.',
    bad_part: LOST, bad_parts: LOST, size_mismatch: LOST,
    gone: 'The 3D store no longer has this upload. Try again to send it afresh.',
    too_large: 'The 3D store refused a request as too big. Tell an administrator.'
  };
  function gateError(code, status) {
    var e = new Error(WORDS[code] || (status >= 500 || status === 429 ? 'The 3D store did not answer. Try again.' : 'The 3D store refused it (' + (code || status) + '). Try again.'));
    e.status = status;
    return e;
  }
  var passing = function (e) { return !e.status || e.status >= 500 || e.status === 429; };   // the signal, or a busy moment: worth another try
  function site(action, fields, blob) {
    var fd = new FormData();
    fd.append('nonce', cfg().nonce || '');
    Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
    if (blob) fd.append('poster', blob, 'preview.jpg');
    return kit().ajax(action, fd, { timeout: 120000, retry: 0 }).catch(function (e) {
      throw new Error(e && (e.kind === 'offline' || e.kind === 'timeout') ? 'Could not reach the site. Check the connection and try again.' : (e && e.message) || 'That did not go through.');
    });
  }
  /** One request to the gateway: its answer, or an Error in plain words (with .status when the gateway gave one). */
  function gate(url, init, timeout) {
    return kit().request(url, { method: init.method || 'POST', headers: init.headers || { 'Content-Type': 'application/json' }, body: init.body, raw: true, retry: 0, timeout: timeout || 60000 }).then(function (j) {
      if (!j || !j.ok) throw gateError(j && j.error, 400);
      return j;
    }, function (e) {
      if (e && (e.kind === 'offline' || e.kind === 'timeout')) throw new Error('Could not reach the 3D store. Check the connection and try again.');
      var b = e && e.body, code = '';
      if (typeof b === 'string') { try { b = JSON.parse(b); } catch (x) { b = null; } }
      if (b && typeof b === 'object') code = b.error || '';
      throw gateError(code, (e && e.status) || 502);
    });
  }

  /**
   * One file: begin, the parts, finish, done. onPct( 0 to 1 ). Resolves to the saved item.
   *
   * What the store already holds stays on the row (row.up) for Try again: a file it has whole is never sent again (only
   * the site's "done" is), and parts already sent are not sent again while the upload's state lasts, a day. Only Cancel,
   * or an answer that this upload cannot go on, lets it go.
   */
  function sendOne(row, note, batch, onPct) {
    var file = row.file, info = row.info, cancelled = function () { return row.cancel; };
    var late = function () { return wait(30000).then(function () { throw new Error(NO_PREVIEW); }); };
    var ready = row.poster ? Promise.resolve() : Promise.race([
      Promise.all([poster(file, info), Promise.race([whenWhere(file, info), wait(10000).then(function () { return {}; })])]), late()
    ]).then(function (pp) { row.poster = pp[0]; row.from = pp[1]; });
    function start() {
      return site('zml_3d_begin', { name: file.name, size: String(file.size) }).then(function (b) {
        return gate(b.gate + '/up/begin', { body: JSON.stringify({ t: b.ticket }) }).then(function (g) {
          row.up = { key: b.key, base: b.gate, st: g.st, total: g.parts, part: g.part, parts: {}, finished: false, size: file.size, mod: file.lastModified || 0 };
        });
      });
    }
    function abandon() {
      var up = row.up; row.up = null;
      if (up && !up.finished) gate(up.base + '/up/abort', { body: JSON.stringify({ st: up.st }) }).catch(function () { /* the store lets it go by itself in time */ });
    }
    /** ask(), and again a few times when it was only a passing trouble. */
    function insist(ask, tries, stopped) {
      if (stopped()) return Promise.reject(new Error('Cancelled.'));
      return ask().catch(function (e) {
        if (stopped() || !passing(e) || tries <= 0) throw e;
        return wait(Math.min(30000, 1500 * Math.pow(2, 5 - tries))).then(function () { return insist(ask, tries - 1, stopped); });
      });
    }
    function sendParts() {
      var up = row.up, todo = [], k = 0, stop = false, n;
      for (n = 1; n <= up.total; n++) if (!up.parts[n]) todo.push(n);
      var sent = up.total - todo.length;
      onPct(sent / up.total);
      function lane() {   // two at a time; one that fails stops the other
        if (stop || cancelled() || k >= todo.length) return Promise.resolve();
        var pn = todo[k++], piece = file.slice((pn - 1) * up.part, Math.min(file.size, pn * up.part));
        // a slow line still gets there: at least 5 minutes, and whatever the part needs at 8 KB a second
        var ask = function () { return gate(up.base + '/up/part?n=' + pn, { method: 'PUT', headers: { 'X-Zdz-State': up.st }, body: piece }, Math.max(300000, Math.ceil(piece.size / 8000) * 1000)); };
        return insist(ask, 5, function () { return cancelled() || stop; }).then(function (j) { up.parts[pn] = j.etag; sent++; onPct(sent / up.total); return lane(); }, function (e) { stop = true; throw e; });
      }
      return Promise.all([lane(), lane()]).then(function () {
        if (cancelled()) throw new Error('Cancelled.');
        var list = Object.keys(up.parts).map(function (x) { return { n: +x, etag: up.parts[x] }; }).sort(function (a, b) { return a.n - b.n; });
        var body = JSON.stringify({ st: up.st, parts: list });
        return insist(function () { return gate(up.base + '/up/finish', { body: body }, 120000); }, 3, cancelled).then(function () { up.finished = true; });   // the same finish again is safe: the gateway answers the same
      });
    }
    return ready.then(function () {
      if (row.up && !row.up.finished && (row.up.size !== file.size || row.up.mod !== (file.lastModified || 0))) abandon();   // the file changed: all of it again
      if (!row.up) return start().then(sendParts);
      if (row.up.finished) return null;
      return sendParts().catch(function (e) {   // the kept upload cannot go on (its day is over, or the store lost it): start again
        if (cancelled() || passing(e)) throw e;
        abandon();
        return start().then(sendParts);
      });
    }).then(function () {
      var at = row.from || {};
      return site('zml_3d_done', { key: row.up.key, inspect: JSON.stringify(forServer(info)), note: note, batch_id: batch.id, batch_seq: String(batch.seq), batch_count: String(batch.count),
        captured_at: at.captured_at || '', gps_lat: at.gps_lat || '', gps_lng: at.gps_lng || '' }, row.poster);
    }).then(function (res) { row.up = null; return res; }, function (e) {
      if (cancelled() || (row.up && !row.up.finished && !passing(e))) abandon();
      throw e;
    });
  }

  /* ── the sheet ──────────────────────────────────────────────────────────────────────────────────── */

  var Sheet = {
    el: null, rows: [], busy: false, surface: null,

    open: function (surface) {
      if (!d3().on || d3().on === '0' || !kit()) return;
      this.surface = surface; this.build();
      var idle = !this.busy;
      if (idle) this.reset();
      this.el.style.display = 'flex'; document.body.classList.add('zml-no-scroll');
      if (idle) { $('zml3d-in-media').click(); return; }
      this.draw();   // an upload still going, or stopping: this one is shown, never a second beside it
      toast('The last upload is still going or stopping. A moment.');
    },

    build: function () {
      if (this.el) return;
      var ov = document.createElement('div');
      ov.className = 'zml-up zml3d'; ov.id = 'zml3d'; ov.style.display = 'none';
      ov.setAttribute('role', 'dialog'); ov.setAttribute('aria-modal', 'true'); ov.setAttribute('aria-label', 'Add 3D files');
      ov.innerHTML =
        '<div class="zml-up-backdrop" data-d3="close"></div>' +
        '<div class="zml-up-sheet" role="document">' +
          '<div class="zml-up-head">' +
            '<button type="button" class="zml-up-back" data-d3="close"><span>Cancel</span></button>' +
            '<div class="zml-up-title">Add 3D</div>' +
            '<button type="button" class="zml-up-go" data-d3="start" id="zml3d-go" disabled>Upload</button>' +
          '</div>' +
          '<div class="zml-up-body">' +
            '<p class="zml3d-lede">Spatial photos and videos from the camera app, and 3D scans. Each file goes up untouched. It is read here first: one with no 3D in it is left out, unless you add it anyway.</p>' +
            '<div class="zml-up-pickrow">' +
              '<button type="button" class="zml-up-pick" data-d3="media">Photos and videos…</button>' +
              '<button type="button" class="zml-up-pick" data-d3="scans">Scan files…</button>' +
            '</div>' +
            '<input type="file" id="zml3d-in-media" class="zml-up-input" tabindex="-1" aria-hidden="true" multiple accept="' + esc(d3().accept || '') + '">' +
            '<input type="file" id="zml3d-in-scans" class="zml-up-input" tabindex="-1" aria-hidden="true" multiple>' +   // no accept: some phones grey out every scan otherwise
            '<label class="zml-up-note-label" for="zml3d-note">Note for these files <span class="zml-up-note-opt">(optional)</span></label>' +
            '<textarea id="zml3d-note" class="zml-up-note" rows="2" maxlength="2000"></textarea>' +
            '<div class="zml3d-list" id="zml3d-list" aria-live="polite"></div>' +
            '<p class="zml3d-tip">A big video takes a few minutes. Keep this screen open, on Wi-Fi if you can; the upload carries on after a short loss of signal.</p>' +
          '</div>' +
        '</div>';
      document.body.appendChild(ov);
      this.el = ov;
      var self = this;
      ov.addEventListener('click', function (e) {
        var t = e.target.closest('[data-d3]'); if (!t) return;
        var a = t.getAttribute('data-d3'), i = Number(t.getAttribute('data-i'));
        if (a === 'close') self.close();
        else if (a === 'media' || a === 'scans') $('zml3d-in-' + a).click();
        else if (a === 'start') self.start();
        else if (self.busy) return;
        else if (a === 'remove') { self.rows.splice(i, 1); self.draw(); }
        else if (a === 'retry' && self.rows[i]) self.start([self.rows[i]]);
        else if (a === 'anyway' && self.rows[i] && self.rows[i].state === 'flat') { self.rows[i].state = 'ready'; self.draw(); }
      });
      ov.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !self.busy) { e.preventDefault(); self.close(); } });
      ['zml3d-in-media', 'zml3d-in-scans'].forEach(function (id) {
        $(id).addEventListener('change', function (e) { self.add(e.target.files); e.target.value = ''; });
      });
      window.addEventListener('beforeunload', function (e) { if (self.busy) { e.preventDefault(); e.returnValue = ''; } });
    },

    reset: function () { this.rows = []; $('zml3d-note').value = ''; this.draw(); },

    add: function (list) {
      var self = this, max = d3().max || 4294967296;
      Array.prototype.forEach.call(list || [], function (f) {
        var row = { file: f, info: null, state: 'reading', pct: 0, err: '' };
        self.rows.push(row);
        inspect(f).then(function (info) {
          row.info = info;
          row.state = info.kind && f.size > 0 && f.size <= max ? (isFlat(info) ? 'flat' : 'ready') : 'skip';
          if (f.size > max) row.err = 'over 4 GB';
          self.draw();
        });
      });
      this.draw();
    },

    draw: function () {
      var says = {
        sending: function (r) { return 'Uploading ' + Math.round(r.pct * 100) + '%'; },
        done: function () { return 'Added'; },
        failed: function (r) { return 'Not added: ' + r.err; },
        skip: function (r) { return 'Left out' + (r.err ? ': ' + r.err : ''); },
        flat: function () { return 'Left out: there is no 3D in it.'; },
        ready: function (r) { return isFlat(r.info) ? 'Will be added as ' + flatName(r.info) + '.' : ''; }
      };
      $('zml3d-list').innerHTML = this.rows.map(function (r, i) {
        var v = (r.info && r.info.verdict) || ['info', 'Reading…', ''], pct = Math.round(r.pct * 100);
        return '<div class="zml3d-row zml3d-' + esc(r.state) + '">' +
          '<div class="zml3d-row-top"><span class="zml3d-name">' + esc(r.file.name) + '</span><span class="zml3d-size">' + esc(size(r.file.size)) + '</span></div>' +
          '<div class="zml3d-verdict zml3d-' + esc(v[0]) + '">' + esc(v[1]) + (v[2] ? '<span class="zml3d-why"> ' + esc(v[2]) + '</span>' : '') + '</div>' +
          (says[r.state] && says[r.state](r) ? '<div class="zml3d-state">' + esc(says[r.state](r)) + '</div>' : '') +
          (r.state === 'sending' ? '<div class="zml3d-bar"><span style="width:' + pct + '%"></span></div>' : '') +
          (r.state === 'failed' ? '<button type="button" class="zml3d-mini" data-d3="retry" data-i="' + i + '">Try again</button>' : '') +
          (r.state === 'flat' ? '<button type="button" class="zml3d-mini" data-d3="anyway" data-i="' + i + '" aria-label="Add ' + esc(r.file.name) + ' anyway, as ' + flatName(r.info) + '">Add anyway</button> ' : '') +
          (r.state === 'ready' || r.state === 'skip' || r.state === 'flat' || r.state === 'reading' ? '<button type="button" class="zml3d-mini" data-d3="remove" data-i="' + i + '" aria-label="Remove ' + esc(r.file.name) + '">Remove</button>' : '') +
        '</div>';
      }).join('') || '<p class="zml3d-empty">No files chosen yet.</p>';
      var ready = this.rows.filter(function (r) { return r.state === 'ready'; }).length;
      $('zml3d-go').disabled = this.busy || !ready || this.rows.some(function (r) { return r.state === 'reading'; });
      $('zml3d-go').textContent = this.busy ? 'Uploading…' : (ready ? 'Upload ' + ready : 'Upload');
    },

    start: function (only) {
      if (this.busy) return;
      var self = this, todo = only || this.rows.filter(function (r) { return r.state === 'ready'; }), added = 0, flat = 0, i = 0, lock = null;
      if (!todo.length) return;
      this.busy = true;
      var note = $('zml3d-note').value || '', batch = 'batch_3d_' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
      try { if (navigator.wakeLock) navigator.wakeLock.request('screen').then(function (l) { lock = l; }).catch(function () { /* the screen may sleep */ }); } catch (e) { /* the same */ }
      todo.forEach(function (r) { r.cancel = false; });
      function next() {
        if (i >= todo.length || todo[i].cancel) return Promise.resolve();   // after Cancel no more files are begun
        var r = todo[i];
        r.batch = r.batch || { id: batch, seq: i, count: todo.length };   // tried again, it is still of the upload it was picked in
        i++;
        r.state = 'sending'; r.pct = 0; r.err = ''; self.draw();
        return sendOne(r, note, r.batch, function (p) { r.pct = p; self.draw(); })
          .then(function () { r.state = 'done'; added++; flat += isFlat(r.info) ? 1 : 0; }, function (e) { r.state = 'failed'; r.err = (e && e.message) || 'Try again.'; })
          .then(function () { self.draw(); return next(); });
      }
      next().then(function () {
        self.busy = false; self.draw();
        try { if (lock) lock.release(); } catch (e) { /* released already */ }
        if (added) {
          toast(addedWords(added - flat, flat, self.rows.filter(function (r) { return r.state === 'flat' || r.state === 'skip'; }).length));
          if (self.surface && typeof self.surface.resetAndLoad === 'function') self.surface.resetAndLoad();
        }
        if (self.rows.every(function (r) { return r.state === 'done' || r.state === 'skip' || r.state === 'flat'; })) self.close();
      });
    },

    close: function () {
      if (this.busy && !this.sure) {
        this.sure = true;
        toast('Uploading. Press Cancel again to stop it.');
        var self = this; setTimeout(function () { self.sure = false; }, 4000);
        return;
      }
      if (this.busy) this.rows.forEach(function (r) { r.cancel = true; });
      this.sure = false;
      this.el.style.display = 'none'; document.body.classList.remove('zml-no-scroll');
    }
  };

  window.ZML3D = { open: function (s) { Sheet.open(s); }, inspect: inspect, poster: poster };
})();
