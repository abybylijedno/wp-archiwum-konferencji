/* Archiwum konferencji: ekran edycji nagrania (dodawanie części i materiałów). Konwersja i wysyłka: ak-core.js. */
(function () {
	'use strict';

	var C = window.AKCore;
	var cfg = C.cfg;
	var el = C.el;
	var root = document.getElementById('ak-edit');
	if (!root) { return; }

	var postId = root.getAttribute('data-post');
	var busy = 0;

	var $ = function (id) { return document.getElementById(id); };

	function logLine(listId, name) {
		var li = el('li', { text: name + ': …' });
		$(listId).appendChild(li);
		return function (text, cls) {
			li.textContent = name + ': ' + text;
			li.className = cls || '';
		};
	}

	function natural(a, b) { return a.name.localeCompare(b.name, 'pl', { numeric: true }); }

	function removePlaceholder(id) {
		var p = $(id);
		if (p) { p.remove(); }
	}

	/* ---------- dodatkowe części nagrania ---------- */

	function appendFileRow(d) {
		removePlaceholder('ak-files-none');
		var key = 'ak_files[' + d.file + ']';
		var partInput = el('input', { type: 'number', name: key + '[part]', value: String(d.part) });
		partInput.min = '1';
		partInput.style.width = '4em';
		var audio = el('audio', { controls: true, preload: 'none', src: d.url });
		var del = el('input', { type: 'checkbox', name: key + '[delete]', value: '1' });
		$('ak-files-body').appendChild(el('tr', {}, [
			el('td', {}, [partInput]),
			el('td', { text: d.file + ' (' + d.size_h + ')' }),
			el('td', {}, [audio]),
			el('td', {}, [del])
		]));
	}

	async function addPart(file) {
		var set = logLine('ak-part-log', file.name);
		var ext = C.extOf(file.name);
		if (C.AUDIO_EXT.indexOf(ext) === -1) { set('nieobsługiwany format', 'ak-err'); return; }
		busy++;
		try {
			set('analiza…');
			var a = await C.analyze(file, ext);
			var normalize = $('ak-normalize').checked;
			var mode = C.effectiveMode(a.decision, normalize);
			var out = await C.prepare(file, ext, mode, normalize, set);
			var uid = await C.uploadBlob(out.blob, set);
			set('zapisywanie…');
			var fd = new FormData();
			fd.append('action', 'ak_add_part');
			fd.append('nonce', cfg.nonce);
			fd.append('post_id', postId);
			fd.append('upload_id', uid);
			fd.append('ext', out.ext);
			appendFileRow(await C.post(fd, 1));
			set('dodano ✓ (zapisane od razu; numery części możesz zmienić i kliknąć „Aktualizuj”)', 'ak-ok');
		} catch (e) {
			console.error('Archiwum konferencji: błąd dodawania części', e);
			set('błąd: ' + C.errText(e), 'ak-err');
		} finally {
			busy--;
		}
	}

	$('ak-part-file').onchange = async function (e) {
		var files = Array.prototype.slice.call(e.target.files).sort(natural);
		e.target.value = '';
		for (var i = 0; i < files.length; i++) { await addPart(files[i]); }
	};

	/* ---------- materiały dodatkowe (PDF itp.) ---------- */

	function appendDocRow(d) {
		removePlaceholder('ak-docs-none');
		var del = el('input', { type: 'checkbox', name: 'ak_docs[' + d.file + '][delete]', value: '1' });
		var link = el('a', { href: d.url, text: d.name, target: '_blank', rel: 'noopener' });
		$('ak-docs-body').appendChild(el('tr', {}, [
			el('td', {}, [link]),
			el('td', { text: d.size_h }),
			el('td', {}, [del])
		]));
	}

	async function addDoc(file) {
		var set = logLine('ak-doc-log', file.name);
		var ext = C.extOf(file.name);
		if (cfg.docExts.indexOf(ext) === -1) { set('niedozwolony typ pliku', 'ak-err'); return; }
		busy++;
		try {
			var uid = await C.uploadBlob(file, set);
			set('zapisywanie…');
			var fd = new FormData();
			fd.append('action', 'ak_add_doc');
			fd.append('nonce', cfg.nonce);
			fd.append('post_id', postId);
			fd.append('upload_id', uid);
			fd.append('name', file.name);
			appendDocRow(await C.post(fd, 1));
			set('dodano ✓', 'ak-ok');
		} catch (e) {
			console.error('Archiwum konferencji: błąd dodawania materiału', e);
			set('błąd: ' + C.errText(e), 'ak-err');
		} finally {
			busy--;
		}
	}

	$('ak-doc-file').onchange = async function (e) {
		var files = Array.prototype.slice.call(e.target.files).sort(natural);
		e.target.value = '';
		for (var i = 0; i < files.length; i++) { await addDoc(files[i]); }
	};

	window.addEventListener('beforeunload', function (e) {
		if (busy > 0) { e.preventDefault(); e.returnValue = ''; }
	});
})();
