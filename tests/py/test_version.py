"""Testy scripts/version.py. Uruchomienie: python3 -m unittest discover -s tests/py"""
import pathlib
import sys
import tempfile
import unittest

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parents[2] / "scripts"))
import version  # noqa: E402

PLUGIN = """<?php
/**
 * Plugin Name: Archiwum konferencji
 * Version: 0.1.5
 * Requires PHP: 7.4
 */

defined( 'ABSPATH' ) || exit;

define( 'AK_VERSION', '0.1.5' );
define( 'AK_DIR', plugin_dir_path( __FILE__ ) );
"""


class SetVersionTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.path = pathlib.Path(self.tmp.name) / "plugin.php"
        self.path.write_text(PLUGIN, encoding="utf-8")

    def tearDown(self):
        self.tmp.cleanup()

    def test_ustawia_obie_wersje_i_nie_rusza_reszty(self):
        version.set_version("1.2.3", self.path)
        src = self.path.read_text(encoding="utf-8")
        self.assertIn(" * Version: 1.2.3\n", src)
        self.assertIn("define( 'AK_VERSION', '1.2.3' );", src)
        self.assertIn("Requires PHP: 7.4", src, "inne pola nagłówka bez zmian")
        self.assertIn("define( 'AK_DIR'", src)
        self.assertEqual(src.count("0.1.5"), 0)

    def test_akceptuje_prefiks_v(self):
        version.set_version("v2.0.0", self.path)
        self.assertIn(" * Version: 2.0.0\n", self.path.read_text(encoding="utf-8"))

    def test_jest_idempotentne(self):
        version.set_version("0.1.5", self.path)
        self.assertEqual(self.path.read_text(encoding="utf-8"), PLUGIN)

    def test_odrzuca_nie_semver_i_niczego_nie_zapisuje(self):
        for bad in ["1.2", "1.2.3.4", "abc", "01.2.3", "", "1.2.3; rm -rf /"]:
            with self.assertRaises(ValueError, msg=bad):
                version.set_version(bad, self.path)
        self.assertEqual(self.path.read_text(encoding="utf-8"), PLUGIN)

    def test_przyrostki_semver_sa_dozwolone(self):
        version.set_version("1.0.0-rc.1+build.5", self.path)
        self.assertIn(" * Version: 1.0.0-rc.1+build.5\n", self.path.read_text(encoding="utf-8"))

    def test_brak_miejsca_na_wersje_to_blad(self):
        self.path.write_text("<?php\n// bez wersji\n", encoding="utf-8")
        with self.assertRaises(ValueError):
            version.set_version("1.0.0", self.path)


class CheckTest(unittest.TestCase):
    def test_prawdziwy_plik_wtyczki_jest_spojny(self):
        v, errors = version.check()
        self.assertEqual(errors, [])
        self.assertRegex(v, version.SEMVER)

    def test_tag_musi_zgadzac_sie_z_wersja(self):
        v, _ = version.check()
        self.assertEqual(version.check("v" + v)[1], [])
        self.assertTrue(version.check("v99.0.0")[1])
        self.assertTrue(version.check(v)[1], "tag bez 'v'")


if __name__ == "__main__":
    unittest.main()
