#!/usr/bin/env python3
"""Sprawdza spójność wersji wtyczki i (opcjonalnie) zgodność z tagiem wydania.

Wersja jest zapisana w dwóch miejscach głównego pliku wtyczki: nagłówek "Version:" i stała AK_VERSION.
Użycie: python3 scripts/version.py [--tag vX.Y.Z]   (wypisuje wersję, kod wyjścia 1 przy błędzie)
"""
import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
MAIN = ROOT / "archiwum-konferencji.php"
SEMVER = re.compile(
    r"^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(-[0-9A-Za-z.-]+)?(\+[0-9A-Za-z.-]+)?$"
)


def read_versions():
    src = MAIN.read_text(encoding="utf-8")
    header = re.search(r"^\s*\*\s*Version:\s*(\S+)\s*$", src, re.M)
    const = re.search(r"define\(\s*'AK_VERSION',\s*'([^']+)'\s*\)", src)
    return (header.group(1) if header else None, const.group(1) if const else None)


def check(tag=None):
    """Zwraca (wersja, lista błędów)."""
    header, const = read_versions()
    errors = []
    if header is None:
        errors.append("brak nagłówka 'Version:' w archiwum-konferencji.php")
    if const is None:
        errors.append("brak stałej AK_VERSION w archiwum-konferencji.php")
    if header and const and header != const:
        errors.append(f"niezgodne wersje: nagłówek {header} != AK_VERSION {const}")
    version = header or const
    if version and not SEMVER.match(version):
        errors.append(f"'{version}' nie jest poprawnym semverem (MAJOR.MINOR.PATCH)")
    if tag is not None:
        if not tag.startswith("v"):
            errors.append(f"tag '{tag}' powinien mieć postać vX.Y.Z")
        elif tag[1:] != version:
            errors.append(f"tag {tag} nie zgadza się z wersją wtyczki {version}")
    return version, errors


def main(argv):
    tag = None
    if "--tag" in argv:
        tag = argv[argv.index("--tag") + 1]
    version, errors = check(tag)
    for e in errors:
        print("BŁĄD: " + e, file=sys.stderr)
    if errors:
        return 1
    print(version)
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
