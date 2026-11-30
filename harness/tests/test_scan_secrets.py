"""The secret scanner finds synthetic secrets and bank identifiers, without false alarms on ordinary code."""
import sys
import unittest

from helpers import SCRIPTS, RepoTestCase, fake_iban, fake_secret, script

sys.path.insert(0, str(SCRIPTS))
import scan_secrets  # noqa: E402


class ScanTextTest(unittest.TestCase):
    def kinds(self, text):
        return [kind for _, _, kind in scan_secrets.scan_text("sample", text)]

    def test_detects_synthetic_secrets(self):
        samples = {
            "github-token": f"TOKEN={fake_secret()}",
            "private-key": "-----BEGIN " + "RSA PRIVATE KEY-----",
            "aws-access-key": "key: " + "AKIA" + "ABCDEFGHIJKLMNOP",
            "laravel-app-key": "APP_KEY=" + "base64:" + "A" * 43 + "=",
            "credential": "'secret_key' => '" + fake_secret(prefix="", length=32) + "',",
            "iban": f"Compte {fake_iban()}",
            "credential ": "DB_PASSWORD=" + fake_secret(prefix="", length=24),
            "credential  ": "password: " + fake_secret(prefix="", length=24),
        }
        for kind, text in samples.items():
            with self.subTest(kind=kind):
                self.assertIn(kind.strip(), self.kinds(text))

    def test_detects_ibans_as_they_appear_in_statements(self):
        belgian, spanish, french = fake_iban("BE", "123456789012"), fake_iban("ES", "12345678901234567890"), fake_iban()
        grouped = " ".join(french[i:i + 4] for i in range(0, len(french), 4))
        samples = [
            f"{belgian} EUR", f"{belgian} 2026", f"12/01/2026;{spanish} 2026;-12,50", f"{grouped} SEPA",
            french.lower(), grouped.replace(" ", "\u00a0"), grouped.replace(" ", "-"), f"VIR {grouped} LOYER",
        ]
        for text in samples:
            with self.subTest(text=text):
                self.assertEqual(self.kinds(text), ["iban"])

    def test_ignores_ordinary_content(self):
        samples = [
            "'password' => 'required|string|min:12',",
            "DB_PASSWORD=",
            "API_KEY=changeme",
            "$token = config('services.bank.token');",
            "IBAN d'exemple public : FR76 3000 6000 0112 3456 7890 189",
            "IBAN synthétique à clé invalide : FR00 1234 5678 9012 3456 7890 123",
            f"valeur de test documentée {fake_iban()}  # harness:allow-secret",
        ]
        for text in samples:
            with self.subTest(text=text):
                self.assertEqual(self.kinds(text), [])

    def test_forbidden_file_names(self):
        for name in (".env", "deploy/.env.production", "real-data/releve.csv", "storage/bank.pem", "id_rsa"):
            with self.subTest(name=name):
                self.assertTrue(scan_secrets.scan_name(name))
        for name in (".env.example", "config/keys.php", "tests/fixtures/import/sample.csv"):
            with self.subTest(name=name):
                self.assertEqual(scan_secrets.scan_name(name), [])


class ScanCommandTest(RepoTestCase):
    def test_exit_codes_and_no_leak(self):
        folder = self.make_dir()
        (folder / "clean.txt").write_text("nothing to see\n")
        (folder / "leak.txt").write_text(f"token={fake_secret()}\n")
        clean = script("scan_secrets.py", "clean.txt", cwd=folder)
        leak = script("scan_secrets.py", "clean.txt", "leak.txt", cwd=folder)
        self.assertEqual(clean.returncode, 0)
        self.assertEqual(leak.returncode, 1)
        self.assertIn("leak.txt:1: github-token", leak.stderr)
        self.assertNotIn(fake_secret(), leak.stderr + leak.stdout)
        self.assertEqual(script("scan_secrets.py", cwd=folder).returncode, 2)

    def test_utf16_bank_export_is_scanned(self):
        folder = self.make_dir()
        (folder / "export.csv").write_bytes(f"date;iban\n01/02/2026;{fake_iban()}\n".encode("utf-16"))
        result = script("scan_secrets.py", "export.csv", cwd=folder)
        self.assertEqual(result.returncode, 1)
        self.assertIn("export.csv:2: iban", result.stderr)
