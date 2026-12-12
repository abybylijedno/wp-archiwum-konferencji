/* Archiwum konferencji: strona "Wgraj nagrania" (wsadowy upload). Konwersja i wysyłka: ak-core.js. */
(function () {
	'use strict';

	var C = window.AKCore;
	var cfg = C.cfg;
	var el = C.el;
	var rows = [];
	var seq = 0;
	var running = false;
	// Ile przekonwertowanych plików może czekać w pamięci na wysyłkę (jeden wysyłany + jeden gotowy/konwertowany).
	var MAX_BUFFERED = 2;

	var $ = function (id) { return document.getElementById(id); };

	/* ---------- pomocnicze ---------- */

	function pad(n) { return ('0' + n).slice(-2); }

	function notice(msg, type) {
		var n = el('div', { className: 'notice notice-' + (type || 'warning') + ' is-dismissible' }, [el('p', { text: msg })]);
		$('ak-notices').appendChild(n);
	}

	function deferred() {
		var d = {};
		d.promise = new Promise(function (resolve, reject) { d.resolve = resolve; d.reject = reject; });
		return d;
	}

	/* ---------- parsowanie nazwy pliku ---------- */

	function parseName(filename) {
		var base = filename.replace(/\.[^.]+$/, '').replace(/_/g, ' ');
		var date = '';
		var m;

		if ((m = base.match(/^(\d{4})-(\d{2})-(\d{2})\b[\s-]*/))) {
			date = m[1] + '-' + m[2] + '-' + m[3];
			base = base.replace(m[0], '');
		} else if ((m = base.match(/\[?\b(\d{1,2})\.(\d{1,2})\.(\d{4}|\d{2})\b\]?/))) {
			date = (m[3].length === 2 ? '20' + m[3] : m[3]) + '-' + pad(m[2]) + '-' + pad(m[1]);
			base = base.replace(m[0], '');
		}

		// Data bez roku, np. "[18.01]": nie zgadujemy roku, tylko usuwamy ją z tytułu.
		base = base.replace(/\[\s*\d{1,2}\.\d{1,2}\s*\]/, ' ');

		var part = '';
		var re = /(^|[\s(\[-])(?:część|czesc|cz)\.?\s*(\d+)\)?/i;
		if ((m = base.match(re))) {
			part = m[2];
			base = base.replace(re, function (_, pre) { return /[(\[]/.test(pre) ? ' ' : pre; });
		}

		base = base.replace(/\(\s*\)/g, '').replace(/\s+/g, ' ').replace(/^[\s-–—]+|[\s-–—]+$/g, '');

		// "Wydarzenie - Tytuł - Prelegent": przy 3+ segmentach ostatni to prelegent.
		var title = base, speaker = '', segs = base.split(/\s+[-–—]\s+/);
		if (segs.length >= 3) {
			speaker = segs[segs.length - 1];
			title = segs.slice(1, -1).join(' - ');
		}
		return { title: title, speaker: speaker, date: date, part: part };
	}

	/* ---------- tabela ---------- */

	function normalizing() { return $('ak-normalize').checked; }

	function setStatus(row, text, cls) {
		row.statusEl.textContent = text;
		row.statusEl.className = 'ak-status' + (cls ? ' ' + cls : '');
	}

	function describe(row) {
		setStatus(row, C.describe(row.decision, normalizing(), row.kbps));
	}

	function input(type, value, list) {
		var i = el('input', { type: type, value: value || '' });
		if (list) { i.setAttribute('list', list); }
		return i;
	}

	function addFiles(fileList) {
		Array.prototype.forEach.call(fileList, function (file) {
			var ext = C.extOf(file.name);
			if (C.AUDIO_EXT.indexOf(ext) === -1) {
				notice('Pominięto „' + file.name + '”: nieobsługiwany format.');
				return;
			}
			var p = parseName(file.name);
			var row = { id: ++seq, file: file, ext: ext, state: 'new', decision: 'asis' };
			row.f = {
				title: input('text', p.title),
				event: input('text', $('ak-bulk-event').value, 'ak-events'),
				speaker: input('text', p.speaker, 'ak-speakers'),
				date: input('date', p.date),
				part: input('number', p.part)
			};
			row.f.part.min = '1';
			row.f.part.className = 'ak-part-input';
			row.statusEl = el('span', { className: 'ak-status', text: 'Analiza…' });
			var rm = el('button', { type: 'button', className: 'button-link', text: 'Usuń', title: 'Usuń z listy' });
			rm.onclick = function () {
				if (running) { return; }
				rows = rows.filter(function (r) { return r !== row; });
				row.tr.remove();
				refresh();
			};
			row.tr = el('tr', {}, [
				el('td', { className: 'ak-fname', text: file.name + ' (' + C.fmtMB(file.size) + ')' }),
				el('td', {}, [row.f.title]),
				el('td', {}, [row.f.event]),
				el('td', {}, [row.f.speaker]),
				el('td', {}, [row.f.date]),
				el('td', {}, [row.f.part]),
				el('td', {}, [row.statusEl]),
				el('td', {}, [rm])
			]);
			$('ak-table').querySelector('tbody').appendChild(row.tr);
			rows.push(row);

			C.analyze(file, ext).then(function (a) {
				row.decision = a.decision;
				row.kbps = a.kbps;
				row.analyzed = true;
				if (row.state !== 'done' && !running) { describe(row); }
			});
		});
		refresh();
	}

	function refresh() {
		var any = rows.length > 0;
		$('ak-table').hidden = !any;
		$('ak-bulk').hidden = !any;
		$('ak-actions').hidden = !any;
		$('ak-start').disabled = running || !rows.some(function (r) { return r.state !== 'done'; });
	}

	/* ---------- zbiorcze ustawienia ---------- */

	$('ak-bulk-apply').onclick = function () {
		var ev = $('ak-bulk-event').value.trim();
		var sp = $('ak-bulk-speaker').value.trim();
		var dt = $('ak-bulk-date').value;
		rows.forEach(function (r) {
			if (r.state === 'done') { return; }
			if (ev) { r.f.event.value = ev; }
			if (sp) { r.f.speaker.value = sp; }
			if (dt) { r.f.date.value = dt; }
		});
	};

	/* ---------- start ---------- */

	function norm(s) { return s.trim().toLowerCase().replace(/\s+/g, ' '); }

	function collectGroups() {
		var map = {}, order = [];
		rows.forEach(function (r) {
			if (r.state === 'done') { return; }
			var key = [norm(r.f.event.value), norm(r.f.title.value), norm(r.f.speaker.value)].join('|');
			if (!map[key]) { map[key] = []; order.push(key); }
			map[key].push(r);
		});
		return order.map(function (k) {
			var list = map[k].slice().sort(function (a, b) {
				var pa = parseInt(a.f.part.value, 10) || 9999, pb = parseInt(b.f.part.value, 10) || 9999;
				return pa - pb || a.file.name.localeCompare(b.file.name, 'pl', { numeric: true });
			});
			return { rows: list, failed: false };
		});
	}

	function validate() {
		var ok = true;
		rows.forEach(function (r) {
			if (r.state === 'done') { return; }
			['title', 'event', 'date'].forEach(function (k) {
				var bad = !r.f[k].value.trim();
				r.f[k].classList.toggle('ak-invalid', bad);
				if (bad) { ok = false; }
			});
		});
		return ok;
	}

	function setControls(disabled) {
		document.querySelectorAll('#ak-table input, #ak-table select, #ak-table button').forEach(function (e) { e.disabled = disabled; });
	}

	async function start() {
		$('ak-notices').innerHTML = '';
		if (!validate()) {
			notice('Uzupełnij zaznaczone pola (tytuł, wydarzenie, data).', 'error');
			return;
		}
		running = true;
		refresh();
		setControls(true);
		$('ak-normalize').disabled = true;

		var normalize = normalizing();
		var groups = collectGroups();
		var total = rows.filter(function (r) { return r.state !== 'done'; }).length;
		var finished = 0, failed = 0;
		var prog = $('ak-progress');
		prog.hidden = false; prog.max = total; prog.value = 0;

		/*
		 * Dwa etapy działają równolegle: "konwerter" przygotowuje kolejne pliki z wyprzedzeniem,
		 * a pętla poniżej wysyła już gotowe. Dzięki temu następny plik konwertuje się w trakcie wysyłki poprzedniego.
		 * Liczba plików czekających w pamięci jest ograniczona (MAX_BUFFERED).
		 */
		var buffered = 0, waiter = null;
		function freeSlot(row) {
			if (!row.holdsSlot) { return; }
			row.holdsSlot = false;
			buffered--;
			if (waiter) { var w = waiter; waiter = null; w(); }
		}
		function waitSlot() { return new Promise(function (resolve) { waiter = resolve; }); }

		var items = [];
		groups.forEach(function (g) {
			g.rows.forEach(function (r) {
				var d = deferred();
				d.promise.catch(function () { /* błąd obsłuży pętla wysyłki */ });
				r.ready = d.promise;
				items.push({ row: r, group: g, d: d });
				if (!r.uploadId) { setStatus(r, 'W kolejce…'); }
			});
		});

		var converter = (async function () {
			for (var k = 0; k < items.length; k++) {
				var it = items[k], r = it.row;
				if (r.uploadId) { it.d.resolve(null); continue; } // już wysłany we wcześniejszej próbie
				var mode = C.effectiveMode(r.decision, normalize);
				var needsSlot = mode !== 'asis';
				while (needsSlot && buffered >= MAX_BUFFERED && !it.group.failed) { await waitSlot(); }
				if (it.group.failed) { it.d.resolve(null); continue; }
				if (needsSlot) { buffered++; r.holdsSlot = true; }
				try {
					it.d.resolve(await C.prepare(r.file, r.ext, mode, normalize, function (t) { setStatus(r, t); }));
				} catch (e) {
					it.d.reject(e);
				}
			}
		})();

		for (var g = 0; g < groups.length; g++) {
			var group = groups[g], list = group.rows;
			try {
				for (var i = 0; i < list.length; i++) {
					var row = list[i];
					if (row.uploadId) { continue; }
					var out = await row.ready;
					if (!out) { throw new Error('plik pominięty po błędzie innej części'); }
					row.uploadId = await C.uploadBlob(out.blob, function (t) { setStatus(row, t); });
					row.outExt = out.ext;
					freeSlot(row);
					setStatus(row, 'Wysłano, czeka na zapis nagrania…');
				}
				var first = list[0];
				var dates = list.map(function (r) { return r.f.date.value; }).sort();
				var fd = new FormData();
				fd.append('action', 'ak_finish');
				fd.append('nonce', cfg.nonce);
				fd.append('title', first.f.title.value.trim());
				fd.append('event', first.f.event.value.trim());
				fd.append('speaker', first.f.speaker.value.trim());
				fd.append('date', dates[0]);
				fd.append('files', JSON.stringify(list.map(function (r) { return { upload_id: r.uploadId, ext: r.outExt }; })));
				var res = await C.post(fd, 1);
				list.forEach(function (r) {
					r.state = 'done';
					r.statusEl.textContent = '';
					r.statusEl.className = 'ak-status ak-ok';
					r.statusEl.appendChild(el('a', { href: res.edit_url, text: 'Gotowe ✓', target: '_blank' }));
				});
				finished += list.length;
			} catch (e) {
				group.failed = true;
				list.forEach(freeSlot);
				failed += list.length;
				console.error('Archiwum konferencji: błąd uploadu', e);
				list.forEach(function (r) { setStatus(r, 'Błąd: ' + C.errText(e), 'ak-err'); });
			}
			prog.value = finished + failed;
		}
		await converter;

		running = false;
		setControls(false);
		$('ak-normalize').disabled = false;
		rows.forEach(function (r) {
			r.ready = null;
			if (r.state === 'done') { r.tr.querySelectorAll('input, select, button').forEach(function (e) { e.disabled = true; }); }
		});
		$('ak-summary').textContent = 'Wgrano: ' + finished + (failed ? ', błędy: ' + failed + ' (popraw i kliknij „Wgraj” ponownie)' : '.');
		refresh();
	}

	/* ---------- start UI ---------- */

	cfg.events.forEach(function (n) { $('ak-events').appendChild(el('option', { value: n })); });
	cfg.speakers.forEach(function (n) { $('ak-speakers').appendChild(el('option', { value: n })); });

	$('ak-pick').onclick = function () { $('ak-file').click(); };
	$('ak-file').onchange = function (e) { addFiles(e.target.files); e.target.value = ''; };
	$('ak-start').onclick = start;
	$('ak-normalize').onchange = function () {
		rows.forEach(function (r) { if (r.analyzed && r.state !== 'done') { describe(r); } });
	};

	var drop = $('ak-drop');
	['dragenter', 'dragover'].forEach(function (ev) {
		drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('is-over'); });
	});
	['dragleave', 'drop'].forEach(function (ev) {
		drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('is-over'); });
	});
	drop.addEventListener('drop', function (e) { addFiles(e.dataTransfer.files); });

	window.addEventListener('beforeunload', function (e) {
		if (running) { e.preventDefault(); e.returnValue = ''; }
	});
})();
