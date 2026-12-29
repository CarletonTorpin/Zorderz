/**
 * Zorderz Prep - a photo somebody takes of what was written by hand, for the Ai (or the business's own hub) to read.
 *
 * Used by the internal-order form (shop-orders.js) and by a long run's field measurements (sections.js). A photo is made
 * small in this page and lives in this page only, while its form is open; the server keeps none. It stays in sight above
 * what was read from it, because a number read from a photo is not used until a person has compared the two.
 *
 * window.ZPREPPhoto = {
 *   button( text, onFiles )   a file button for pictures (a phone offers its camera); onFiles gets the files picked
 *   shelf( host, urls )       shows the photos in host; a press makes one as wide as the form, another press small again
 *   small( file )             -> Promise of the picture as a data: address, upright, its long side at most MAX_PX
 *   read( o )                 one reading, from files to the server's answer:
 *        o.files, o.most      what was picked, and how many are read at once
 *        o.alive()            is the form that asked still there? A reply that lands after it is gone is dropped
 *        o.show( urls )       the photos are ready to be shown
 *        o.post, o.action, o.data   how it is sent, and what goes with the photos
 *        o.say( text, kind )  what is told on the way; o.instead: what the person can do when it cannot be read
 *        o.done( answer )     the server's answer
 * }
 *
 * @package Zorderz\Prep
 */
(function (root) {
	'use strict';

	var doc = root.document;
	var MAX_PX = 1600;

	function el(tag, cls, text) {
		var e = doc.createElement(tag);
		if (cls) { e.className = cls; }
		if (text != null) { e.textContent = text; }
		return e;
	}

	function isPicture(f) {
		return !!f && (/^image\//.test(f.type || '') || /\.(jpe?g|png|webp|gif|heic|heif)$/i.test(f.name || ''));
	}

	function button(text, onFiles) {
		var label = el('label', 'zprep-w-btn zprep-w-btn-secondary zprep-ph-pick', text);
		var input = el('input', 'zprep-ph-file');
		input.type = 'file';
		input.accept = 'image/*';
		input.multiple = true;
		input.addEventListener('change', function () {
			var files = Array.prototype.slice.call(input.files || []);
			input.value = ''; // so the same photo can be picked again
			if (files.length) { onFiles(files); }
		});
		label.appendChild(input);
		return label;
	}

	function small(file) {
		return new Promise(function (resolve, reject) {
			var img = new root.Image(), url = root.URL.createObjectURL(file);
			img.onload = function () {
				try {
					var k = Math.min(1, MAX_PX / Math.max(img.width, img.height, 1));
					var c = el('canvas');
					c.width = Math.max(1, Math.round(img.width * k));
					c.height = Math.max(1, Math.round(img.height * k));
					var g = c.getContext('2d');
					g.fillStyle = '#fff'; // a see-through picture is read as on white paper
					g.fillRect(0, 0, c.width, c.height);
					g.drawImage(img, 0, 0, c.width, c.height);
					resolve(c.toDataURL('image/jpeg', 0.82));
				} catch (e) { reject(e); }
				root.URL.revokeObjectURL(url);
			};
			img.onerror = function () { root.URL.revokeObjectURL(url); reject(new Error('not a picture')); };
			img.src = url;
		});
	}

	function shelf(host, urls) {
		if (!host) { return; }
		host.textContent = '';
		host.className = 'zprep-ph-shelf';
		host.hidden = !(urls && urls.length);
		(urls || []).forEach(function (u, i) {
			var b = el('button', 'zprep-ph-one'), img = el('img'), big = false;
			var paint = function () {
				b.className = 'zprep-ph-one' + (big ? ' is-big' : '');
				b.setAttribute('aria-label', (big ? 'Show photo %d small' : 'Show photo %d larger').replace('%d', String(i + 1)));
				b.setAttribute('aria-pressed', big ? 'true' : 'false');
			};
			b.type = 'button';
			img.src = u;
			img.alt = 'The page, photo ' + (i + 1);
			b.addEventListener('click', function () { big = !big; paint(); });
			paint();
			b.appendChild(img);
			host.appendChild(b);
		});
	}

	function read(o) {
		var files = Array.prototype.slice.call(o.files || []).filter(isPicture);
		if (!files.length) {
			o.say('That file is not a photo. Take a photo of the page, or pick one.', 'err');
			return Promise.resolve();
		}
		o.say(files.length > o.most ? 'Getting the first ' + o.most + ' photos ready…' : (files.length === 1 ? 'Getting the photo ready…' : 'Getting the photos ready…'));
		return Promise.all(files.slice(0, o.most).map(function (f) { return api.small(f); })).then(function (urls) {
			if (!o.alive()) { return; }
			o.show(urls);
			o.say('Reading the page. It can take up to a minute…');
			var data = { images: urls };
			Object.keys(o.data || {}).forEach(function (k) { data[k] = o.data[k]; });
			return o.post(o.action, data).then(function (res) {
				if (!o.alive()) { return; }
				if (!res || !res.success) {
					o.say((res && res.data && res.data.message) || 'The photo could not be read. ' + o.instead, 'err');
					return;
				}
				o.done(res.data || {});
			});
		}).catch(function () {
			if (o.alive()) { o.say('The photo could not be read: the connection dropped, or the picture would not open. Try again. ' + o.instead, 'err'); }
		});
	}

	var api = { button: button, shelf: shelf, small: small, read: read, MAX_PX: MAX_PX };
	root.ZPREPPhoto = api;
})(window);
