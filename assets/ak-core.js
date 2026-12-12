/*
 * Archiwum konferencji: wspólny moduł (analiza pliku, konwersja ffmpeg.wasm, wysyłka fragmentami).
 * ffmpeg.wasm 0.12, rdzeń jednowątkowy: nie wymaga SharedArrayBuffer.
 * Używany przez stronę "Wgraj nagrania" i ekran edycji nagrania.
 */
(function () {
	'use strict';

	var cfg = window.AK_UPLOAD;
	var AUDIO_EXT = ['mp3', 'm4a', 'aac', 'mp4', 'wav', 'flac', 'ogg', 'opus', 'wma'];
	var TARGET_KBPS = 48;
	// Pliki powyżej tego bitrate'u są przekodowywane. 50 = 48 + zapas na narzut kontenera,
	// bo bitrate liczymy z rozmiaru i długości pliku.
	var MAX_KBPS = 50;
	// EBU R128: docelowa głośność całkowita, szczyt i zakres dynamiki.
	var LOUDNORM = 'I=-16:TP=-1.5:LRA=11';

	/* ---------- pomocnicze ---------- */

	function el(tag, props, kids) {
		var e = document.createElement(tag);
		Object.keys(props || {}).forEach(function (k) {
			if (k === 'text') { e.textContent = props[k]; } else { e[k] = props[k]; }
		});
		(kids || []).forEach(function (c) { e.appendChild(c); });
		return e;
	}

	function randomId() {
		var b = new Uint8Array(8);
		crypto.getRandomValues(b);
		return Array.prototype.map.call(b, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
	}

	// Błędy z workera ffmpeg przychodzą jako zwykły tekst, a nie obiekt Error.
	function errText(e) {
		if (e && e.message) { return e.message; }
		return e ? String(e) : 'nieznany błąd';
	}

	function fmtMB(bytes) { return (bytes / 1048576).toFixed(1) + ' MB'; }

	function extOf(name) { return (name.split('.').pop() || '').toLowerCase(); }

	/* ---------- analiza pliku: czy trzeba konwertować ---------- */

	function getDuration(file) {
		return new Promise(function (resolve) {
			var a = new Audio(), url = URL.createObjectURL(file), done = false;
			function fin(v) { if (done) { return; } done = true; URL.revokeObjectURL(url); resolve(v); }
			a.preload = 'metadata';
			a.onloadedmetadata = function () { fin(isFinite(a.duration) ? a.duration : 0); };
			a.onerror = function () { fin(0); };
			setTimeout(function () { fin(0); }, 8000);
			a.src = url;
		});
	}

	// M4A ze znacznikiem moov na końcu pliku nie startuje odtwarzania przed pobraniem całości.
	async function hasFaststart(file) {
		try {
			var pos = 0, guard = 0;
			while (pos < file.size && guard++ < 64) {
				var buf = await file.slice(pos, pos + 16).arrayBuffer();
				if (buf.byteLength < 8) { return true; }
				var dv = new DataView(buf);
				var size = dv.getUint32(0);
				var type = String.fromCharCode(dv.getUint8(4), dv.getUint8(5), dv.getUint8(6), dv.getUint8(7));
				if (type === 'moov') { return true; }
				if (type === 'mdat') { return false; }
				if (size === 1) {
					if (buf.byteLength < 16) { return true; }
					size = dv.getUint32(8) * 4294967296 + dv.getUint32(12);
				} else if (size === 0) { return true; }
				if (size < 8) { return true; }
				pos += size;
			}
		} catch (e) { /* w razie wątpliwości nie ruszaj */ }
		return true;
	}

	/** @return {{decision: 'asis'|'remux'|'convert', kbps: number}} */
	async function analyze(file, ext) {
		var dur = await getDuration(file);
		var kbps = dur ? file.size * 8 / dur / 1000 : 0;
		var decision = 'convert';
		if (ext === 'mp3' || ext === 'm4a') {
			if (kbps > MAX_KBPS) { decision = 'convert'; }
			else if (ext === 'm4a' && !(await hasFaststart(file))) { decision = 'remux'; }
			else { decision = 'asis'; }
		}
		return { decision: decision, kbps: kbps };
	}

	var DECISION_LABEL = {
		asis: 'bez konwersji',
		remux: 'poprawa M4A (szybka)',
		convert: 'konwersja do M4A ' + TARGET_KBPS + ' kbps'
	};

	// Normalizacja wymaga ponownego kodowania, więc wymusza pełną konwersję.
	function effectiveMode(decision, normalize) { return normalize ? 'convert' : decision; }

	function describe(decision, normalize, kbps) {
		var mode = effectiveMode(decision, normalize);
		var label = DECISION_LABEL[mode] + (mode === 'convert' && normalize ? ' + normalizacja głośności' : '');
		return label + (kbps ? ' (obecnie ≈' + Math.round(kbps) + ' kbps)' : '');
	}

	/* ---------- ffmpeg.wasm ---------- */

	var ffmpegPromise = null;

	function loadScript(src) {
		return new Promise(function (resolve, reject) {
			var s = document.createElement('script');
			s.src = src;
			s.onload = resolve;
			s.onerror = function () { reject(new Error('Nie udało się pobrać biblioteki konwersji (' + src + ').')); };
			document.head.appendChild(s);
		});
	}

	function getFFmpeg() {
		if (!ffmpegPromise) {
			ffmpegPromise = (async function () {
				await loadScript(cfg.ffmpegUrl);
				await loadScript(cfg.utilUrl);
				var util = window.FFmpegUtil;
				var ff = new window.FFmpegWASM.FFmpeg();
				// Pliki z CDN (inna domena) muszą przejść przez blob:, inaczej przeglądarka zablokuje worker.
				await ff.load({
					classWorkerURL: await util.toBlobURL(cfg.workerUrl, 'text/javascript'),
					coreURL: await util.toBlobURL(cfg.coreUrl, 'text/javascript'),
					wasmURL: await util.toBlobURL(cfg.wasmUrl, 'application/wasm')
				});
				return ff;
			})();
			ffmpegPromise.catch(function () { ffmpegPromise = null; });
		}
		return ffmpegPromise;
	}

	// Jedna instancja ffmpeg, więc konwersje muszą iść pojedynczo.
	var convertChain = Promise.resolve();
	function serial(fn) {
		var run = convertChain.then(fn, fn);
		convertChain = run.catch(function () { /* błąd obsługuje wywołujący */ });
		return run;
	}

	async function transcode(file, ext, mode, normalize, onStatus) {
		onStatus('Ładowanie konwertera…');
		var ff = await getFFmpeg();
		var inName = 'in.' + ext, outName = 'out.m4a';
		var onProgress = function (e) {
			var pct = Math.round(Math.min(1, Math.max(0, e.progress || 0)) * 100);
			onStatus('Konwersja… ' + pct + '%');
		};
		onStatus('Wczytywanie pliku…');
		await ff.writeFile(inName, await window.FFmpegUtil.fetchFile(file));
		ff.on('progress', onProgress);
		var args = mode === 'remux'
			? ['-i', inName, '-vn', '-c:a', 'copy', '-movflags', '+faststart', outName]
			: ['-i', inName, '-vn']
				.concat(normalize ? ['-af', 'aformat=channel_layouts=mono,loudnorm=' + LOUDNORM] : [])
				.concat(['-ac', '1', '-ar', '32000', '-c:a', 'aac', '-b:a', TARGET_KBPS + 'k', '-movflags', '+faststart', outName]);
		try {
			var code = await ff.exec(args);
			if (code !== 0) { throw new Error('konwersja nie powiodła się (ffmpeg, kod ' + code + ')'); }
			var data = await ff.readFile(outName);
			return new Blob([data], { type: 'audio/mp4' });
		} finally {
			ff.off('progress', onProgress);
			try { await ff.deleteFile(inName); } catch (e) { /* ignore */ }
			try { await ff.deleteFile(outName); } catch (e) { /* ignore */ }
		}
	}

	/** Zwraca gotowy do wysłania plik: oryginał (asis) albo wynik konwersji. */
	async function prepare(file, ext, mode, normalize, onStatus) {
		if (mode === 'asis') { return { blob: file, ext: ext }; }
		var blob = await serial(function () { return transcode(file, ext, mode, normalize, onStatus); });
		return { blob: blob, ext: 'm4a' };
	}

	/* ---------- wysyłanie ---------- */

	async function post(fd, retries) {
		var lastErr;
		for (var i = 0; i <= retries; i++) {
			try {
				var res = await fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' });
				var json = await res.json();
				if (!json.success) { throw new Error((json.data && json.data.message) || 'Błąd serwera.'); }
				return json.data;
			} catch (e) {
				lastErr = e;
				await new Promise(function (r) { setTimeout(r, 800 * (i + 1)); });
			}
		}
		throw lastErr;
	}

	/** Wysyła plik fragmentami do katalogu tymczasowego, zwraca upload_id. */
	async function uploadBlob(blob, onStatus) {
		var id = randomId();
		for (var off = 0; off < blob.size; off += cfg.chunk) {
			var fd = new FormData();
			fd.append('action', 'ak_chunk');
			fd.append('nonce', cfg.nonce);
			fd.append('upload_id', id);
			fd.append('offset', String(off));
			fd.append('chunk', blob.slice(off, Math.min(off + cfg.chunk, blob.size)), 'chunk');
			await post(fd, 3);
			onStatus('Wysyłanie… ' + Math.round(Math.min(off + cfg.chunk, blob.size) / blob.size * 100) + '%');
		}
		return id;
	}

	window.AKCore = {
		cfg: cfg,
		AUDIO_EXT: AUDIO_EXT,
		el: el,
		extOf: extOf,
		fmtMB: fmtMB,
		errText: errText,
		post: post,
		analyze: analyze,
		effectiveMode: effectiveMode,
		describe: describe,
		prepare: prepare,
		uploadBlob: uploadBlob
	};
})();
