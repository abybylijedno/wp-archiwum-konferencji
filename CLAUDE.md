# Archiwum konferencji — wskazówki dla Claude

Wtyczka WordPress (PHP 8.3 na serwerze) do archiwum nagrań audio z konferencji wspólnoty: wsadowy upload z konwersją
w przeglądarce, grupowanie Wydarzenie → Nagranie → Części, materiały dodatkowe (PDF itp.), jedno wspólne hasło do
całego archiwum. Nie jest publikowana w oficjalnym katalogu WP: dystrybucja to plik `.zip` w GitHub Releases.

Użytkownicy i interfejs są polscy. Teksty w UI, komentarze w kodzie i komunikaty testów piszemy **po polsku**
(bez gettext/i18n — świadoma decyzja, wtyczka jest tylko dla jednej wspólnoty).

## Układ repozytorium

```
archiwum-konferencji.php   główny plik: nagłówek wtyczki, stała AK_VERSION, ładowanie klas
includes/                  class-ak-*.php (po jednej klasie statycznej na obszar)
assets/                    ak-core.js (wspólny), upload.js, edit.js, frontend.js + CSS
tests/                     wp-stubs.php, harness.php, bootstrap.php, run.php, cases/*.php, js/*.test.js
scripts/                   version.py (spójność wersji), build.py (paczka .zip)
.github/workflows/         ci.yml, release.yml
```

Do paczki trafiają tylko `archiwum-konferencji.php`, `includes/`, `assets/` (allowlista w `scripts/build.py`).
Nowy plik uruchomieniowy poza tymi ścieżkami = dopisz go do `INCLUDE`.

## Komendy

```bash
php tests/run.php                       # testy PHP (opcjonalnie: fragment nazwy testu jako argument)
node tests/js/parse-name.test.js        # test parsera nazw plików
find . -name '*.php' -not -path './dist/*' -print0 | xargs -0 -n1 php -l   # lint
for f in assets/*.js tests/js/*.js; do node --check "$f"; done            # składnia JS
python3 scripts/version.py [--tag vX.Y.Z]   # spójność wersji
python3 scripts/build.py                    # -> dist/archiwum-konferencji-<wersja>.zip
```

Przed commitem uruchom lint i oba zestawy testów. CI robi dokładnie to samo na PHP 8.3.
W środowisku Claude może nie być PHP; statyczną binarkę CLI można pobrać z `dl.static-php.dev` (trzeba iść za
przekierowaniem, `curl -L`) do katalogu spoza repo. Nie dodajemy composera ani npm: brak kroku build, zero zależności.

## Testy

- Własny mini-framework (`tests/harness.php`), bez PHPUnit. Test to `test('opis', function () { … })` w `tests/cases/*.php`;
  stan WP jest resetowany przed każdym testem (`wp_reset()`).
- WordPress jest **atrapowany** (`tests/wp-stubs.php`). Gdy kod wtyczki zaczyna używać nowej funkcji WP, dopisz jej atrapę,
  inaczej testy zakończą się błędem „undefined function". Funkcje kończące żądanie (`wp_send_json_*`, `wp_safe_redirect`)
  rzucają wyjątek (`WPJsonResponse`, `WPRedirect`) — łap je przez `json_call()` / `expect_throw()`.
- Uprawnienia w testach: `wp_grant(['ak_upload', 'edit_post'])`. Dane: `make_recording([...])`, `put_tmp($bytes)`.
- Ostrzeżenia PHP są w testach zamieniane na wyjątki. Kod, który celowo wycisza błąd, używa `@`.
- Logikę, która woła `header()`/`exit`, wydzielaj do czystych funkcji (jak `AK_Stream::parse_range()`), żeby dało się ją testować.
- Atrapy testują logikę, nie integrację z prawdziwym WP. Zmiany w uploadzie, strumieniowaniu i hasłach sprawdź ręcznie
  na instancji WordPressa (lista kontrolna w sekcji „Ręczny test” poniżej).

## Wersjonowanie: Semantic Versioning 2.0.0

Wersja `MAJOR.MINOR.PATCH` jest zapisana w **dwóch** miejscach `archiwum-konferencji.php` (nagłówek `Version:` i
`define('AK_VERSION', …)`); muszą być identyczne — pilnuje tego `scripts/version.py` i test w `tests/cases/version.php`.
Wersję podbijamy **wyłącznie** w commicie wydania, nie przy zwykłych zmianach.

Co jest „publicznym API” tej wtyczki (zmiana łamiąca = MAJOR):
- format danych: klucze post meta `_ak_*`, nazwy opcji (`ak_password`, `ak_protect_all`, `ak_zone_version`), typ wpisu
  `ak_nagranie`, taksonomia `ak_wydarzenie`;
- układ plików: `wp-content/uploads/archiwum/{publiczne,prywatne,tmp}`;
- shortcode `[archiwum_konferencji]` i jego atrybuty, nazwa ciasteczka `ak_access`, role i uprawnienia (`ak_upload`).

Zmiana tych rzeczy wymaga **migracji** (patrz `AK_Access::maybe_migrate()` i `AK_Storage::reconcile()`) i podbicia MAJOR
(przed 1.0.0: MINOR). Nowa funkcja zgodna wstecz = MINOR, poprawka = PATCH. Do wersji 1.0.0 obowiązuje semver dla 0.y.z.

## Commity: Conventional Commits 1.0.0

Format: `<type>[(scope)][!]: <opis>`, opcjonalne ciało i stopki. Typ i scope po angielsku, opis w trybie rozkazującym,
po polsku, bez kropki na końcu, do ok. 72 znaków.

| typ | kiedy | wpływ na wersję |
|---|---|---|
| `feat` | nowa funkcja | MINOR |
| `fix` | poprawka błędu | PATCH |
| `perf` | zmiana wydajności | PATCH |
| `refactor`, `style` | bez zmiany zachowania | — |
| `docs`, `test`, `build`, `ci`, `chore` | reszta | — |
| `revert` | cofnięcie | zależnie od cofanego |

Zmiana łamiąca: `!` po typie/scope (`feat(storage)!: …`) **i/lub** stopka `BREAKING CHANGE: opis` → MAJOR.
Sugerowane scope: `upload`, `stream`, `access`, `storage`, `admin`, `frontend`, `core-js`, `tests`, `ci`, `release`.

Przykłady:
```
feat(upload): konwertuj kolejny plik w trakcie wysyłki poprzedniego
fix(stream): zwracaj 416 dla zakresu poza plikiem
feat(storage)!: przenieś pliki do katalogu prywatnego przy zmianie trybu

BREAKING CHANGE: opcja ak_protect_all domyślnie włączona; po aktualizacji pliki są przenoszone.
chore(release): v0.2.0
```

Jedna zmiana logiczna = jeden commit. Nie commituj ani nie pushuj bez prośby użytkownika.

## Wydanie

1. Upewnij się, że CI na `master` jest zielone.
2. Commit `chore(release): vX.Y.Z` zmieniający wersję w obu miejscach (`python3 scripts/version.py` ma przejść).
3. `git tag vX.Y.Z && git push origin master vX.Y.Z`.
4. `release.yml` sprawdza, że tag leży na `master` i zgadza się z wersją wtyczki, uruchamia lint i testy, buduje `.zip`
   i tworzy wydanie w GitHub Releases z automatycznymi notatkami. Wersje z przyrostkiem (`1.0.0-rc.1`) są pre-release.

Akcje w workflowach są przypięte do SHA commita (komentarz = wersja); aktualizuj je świadomie, nie przez ruchome tagi.

## Architektura i pułapki

**Magazyn plików.** Wszystko w `uploads/archiwum/`: `publiczne` (serwowane przez serwer WWW), `prywatne` (zablokowane przez
`.htaccess`, pliki wydaje PHP po sprawdzeniu hasła przez `AK_Stream`), `tmp` (fragmenty uploadu, sprzątane po 2 dniach).
Tryb jest **globalny** (`AK_Storage::mode()`), nie per nagranie; domyślnie `protected`, żeby brak ustawienia nigdy nie
otwierał plików. `AK_Storage::visibility()` zostało tylko dla zgodności wywołań. `reconcile()` jest idempotentne i
przenosi pliki do katalogu zgodnego z trybem; `AK_Stream` ma awaryjnie fallback na drugi katalog. Na nginx `.htaccess`
nie działa — strona Ustawienia ostrzega (`AK_Storage::private_dir_exposed()`).

**Nigdy** nie ufaj nazwie pliku z żądania: ścieżki budujemy z `basename()` lub z nazwy zapisanej w meta; materiały
mają białą listę rozszerzeń (`AK_Storage::DOC_MIMES`) **oraz** kontrolę nagłówka pliku (`doc_looks_valid`).

**Upload.** Przeglądarka wysyła fragmenty (`ak_chunk`, ponowienie jest bezpieczne dzięki `ftruncate` do offsetu), potem
`ak_finish` (nowe nagranie), `ak_add_part` albo `ak_add_doc`. Fragmenty omijają limit `upload_max_filesize`.
Na hostingu `shell_exec` jest wyłączony, więc **konwersji nie da się zrobić po stronie serwera**.

**Konwersja (ffmpeg.wasm).** Działa w przeglądarce, wspólny kod w `assets/ak-core.js`. Wersje i adresy CDN są przypięte w
`AK_Admin::assets()`. Wymagania, o które łatwo się potknąć:
- używamy rdzenia **jednowątkowego** (`@ffmpeg/core`), bo wielowątkowy i ffmpeg.wasm 0.11 wymagają `SharedArrayBuffer`
  (nagłówki COOP/COEP), których WordPress nie wysyła;
- przy `classWorkerURL` ffmpeg tworzy worker typu *module*, więc rdzeń musi być w wersji **ESM** (`dist/esm`), nie UMD;
- pliki z CDN przechodzą przez `toBlobURL`, inaczej przeglądarka zablokuje worker z innej domeny;
- błędy z workera przychodzą jako **tekst**, nie `Error` — używaj `AKCore.errText()`;
- jedna instancja ffmpeg: konwersje idą pojedynczo (`serial()`), a wysyłka może się nakładać na kolejną konwersję.

Format docelowy: AAC-LC w M4A, mono, 64 kbps (`TARGET_KBPS`), z `+faststart`; pliki ≤ 66 kbps (`MAX_KBPS`, zapas na narzut
kontenera) przechodzą bez zmian. Opus odrzucono: starsze iOS/Safari go nie odtwarzają. Normalizacja: `loudnorm` EBU R128.

**Cache przeglądarki.** Zasoby JS/CSS mają wersję z `ak_asset_ver()` (wersja wtyczki + data pliku), więc po aktualizacji
przeglądarka pobiera nowe. Nie ustawiaj stałego `ver` w `wp_enqueue_*`.

**Pliki w repo.** Nie commituj `dist/` ani binarek. Dane testowe są generowane w locie w katalogu tymczasowym.

## Ręczny test przed wydaniem

1. Instalacja z `dist/*.zip`, ustawienie hasła w Archiwum → Ustawienia (komunikat o katalogu prywatnym ma być zielony).
2. „Wgraj nagrania”: kilka plików naraz (w tym WAV i para `cz.1`/`cz.2`), z normalizacją i bez. Kolejny plik ma się
   konwertować w trakcie wysyłki poprzedniego.
3. Edycja nagrania: dodaj część i PDF, odśwież, usuń jedno i drugie.
4. Okno incognito: bez hasła tylko formularz; po haśle odtwarzanie, przewijanie, pobieranie, otwarcie PDF-a.
   Bezpośredni adres pliku z `prywatne/` ma dać 403/404.
5. Starszy iPhone: odtwarzanie M4A.
