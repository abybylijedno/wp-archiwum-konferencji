// Test parsera nazw plików (assets/upload.js). Uruchomienie: node tests/js/parse-name.test.js
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const src = fs.readFileSync(path.join(__dirname, '../../assets/upload.js'), 'utf8');

// Wycina czyste funkcje (bez DOM) z IIFE, żeby nie uruchamiać reszty skryptu.
function extract(name) {
	const start = src.indexOf('function ' + name + '(');
	assert.ok(start >= 0, 'brak funkcji ' + name);
	const next = src.indexOf('\n\tfunction ', start + 1);
	const marker = src.indexOf('\n\t/* ----------', start + 1);
	const end = [next, marker].filter((i) => i > 0).reduce((a, b) => Math.min(a, b));
	return src.slice(start, end);
}
const parseName = new Function(extract('pad') + '\n' + extract('parseName') + '\nreturn parseName;')();

const cases = [
	// Nazwy z Dysku Google (screenshot od użytkownika)
	['Formacja charyzmatyczna - Konferencja Lachów (część 1) [21.01.24].m4a',
		{ title: 'Formacja charyzmatyczna - Konferencja Lachów', speaker: '', date: '2024-01-21', part: '1' }],
	['Formacja charyzmatyczna - Konferencja Lachów (część 2) [21.01.24].m4a',
		{ title: 'Formacja charyzmatyczna - Konferencja Lachów', speaker: '', date: '2024-01-21', part: '2' }],
	['Formacja ludzka - Komunikacja bez przemocy - Justyna Dymytruszyńska [18.01].mp3',
		{ title: 'Komunikacja bez przemocy', speaker: 'Justyna Dymytruszyńska', date: '', part: '' }],
	['Formacja ludzka w domu Paców - Chrześcijanin a pieniądze - Dariusz Olczyk (część 1) [16.11.24].mp3',
		{ title: 'Chrześcijanin a pieniądze', speaker: 'Dariusz Olczyk', date: '2024-11-16', part: '1' }],
	['O praktykowaniu Eucharystii - c.d..m4a',
		{ title: 'O praktykowaniu Eucharystii - c.d.', speaker: '', date: '', part: '' }],
	['Warsztat wstawienniczy cz.1 [12.04.2025].mp3',
		{ title: 'Warsztat wstawienniczy', speaker: '', date: '2025-04-12', part: '1' }],
	['Warsztat wstawienniczy cz.2 [12.04.2025].mp3',
		{ title: 'Warsztat wstawienniczy', speaker: '', date: '2025-04-12', part: '2' }],
	// Inne konwencje
	['2024-05-12 Msza czwartek.wav',
		{ title: 'Msza czwartek', speaker: '', date: '2024-05-12', part: '' }],
	['Konferencja_o_prorokach_cz_3.mp3',
		{ title: 'Konferencja o prorokach', speaker: '', date: '', part: '3' }],
	['bez-niczego.mp3',
		{ title: 'bez-niczego', speaker: '', date: '', part: '' }],
];

let failed = 0;
for (const [input, expected] of cases) {
	try {
		assert.deepEqual(parseName(input), expected);
		process.stdout.write('.');
	} catch (e) {
		failed++;
		console.error('\nNIEPOWODZENIE: ' + input + '\n' + e.message);
	}
}
console.log('\n' + (cases.length - failed) + ' przeszło, ' + failed + ' nie przeszło');
process.exit(failed ? 1 : 0);
