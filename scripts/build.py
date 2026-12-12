#!/usr/bin/env python3
"""Buduje paczkę wtyczki do instalacji w WordPressie: dist/archiwum-konferencji-<wersja>.zip.

W paczce są tylko pliki uruchomieniowe (z allowlisty poniżej), w katalogu "archiwum-konferencji/",
bez testów, skryptów i konfiguracji CI. Archiwum jest deterministyczne (stałe daty i kolejność).
"""
import pathlib
import sys
import zipfile

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
import version as ver  # noqa: E402

ROOT = ver.ROOT
SLUG = "archiwum-konferencji"
INCLUDE = ["archiwum-konferencji.php", "includes", "assets"]
FIXED_TIME = (1980, 1, 1, 0, 0, 0)


def collect():
    files = []
    for entry in INCLUDE:
        p = ROOT / entry
        if p.is_file():
            files.append(p)
        elif p.is_dir():
            files.extend(f for f in p.rglob("*") if f.is_file())
        else:
            raise SystemExit(f"brak wymaganego pliku/katalogu: {entry}")
    return sorted(files, key=lambda f: f.relative_to(ROOT).as_posix())


def main():
    version, errors = ver.check()
    if errors:
        for e in errors:
            print("BŁĄD: " + e, file=sys.stderr)
        return 1
    out_dir = ROOT / "dist"
    out_dir.mkdir(exist_ok=True)
    out = out_dir / f"{SLUG}-{version}.zip"
    with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
        for f in collect():
            info = zipfile.ZipInfo(f"{SLUG}/{f.relative_to(ROOT).as_posix()}", FIXED_TIME)
            info.compress_type = zipfile.ZIP_DEFLATED
            info.external_attr = 0o644 << 16
            z.writestr(info, f.read_bytes())
    print(out.relative_to(ROOT))
    return 0


if __name__ == "__main__":
    sys.exit(main())
