"""check_tests.py reports disabled, deleted or removed tests and honours the documented waiver."""
from helpers import RepoTestCase, git, script

TEST_FILE = "tests/Unit/BalanceTest.php"
OTHER_FILE = "tests/Unit/ShareTest.php"
ORIGINAL = (
    "<?php\nclass BalanceTest {\n"
    "    public function testSum(): void { $this->assertSame(3, 1 + 2); }\n"
    "    public function testRounding(): void { $this->assertSame(2, intdiv(5, 2)); }\n"
    "}\n"
)
MARKER = "$this->markTest" + "Skipped('later');"   # assembled at runtime: must not flag this very file


class CheckTestsTest(RepoTestCase):
    def setUp(self):
        self.repo = self.make_repo(branch="main")
        (self.repo / "tests" / "Unit").mkdir(parents=True)
        (self.repo / TEST_FILE).write_text(ORIGINAL)
        (self.repo / OTHER_FILE).write_text(ORIGINAL.replace("BalanceTest", "ShareTest"))
        git(self.repo, "add", "-A")
        git(self.repo, "commit", "-q", "-m", "add tests")
        git(self.repo, "checkout", "-q", "-b", "feature/work")

    def check(self):
        return script("check_tests.py", "--base", "main", cwd=self.repo)

    def test_untouched_and_extended_tests_pass(self):
        self.assertEqual(self.check().returncode, 0)
        (self.repo / TEST_FILE).write_text(ORIGINAL.replace("}\n}\n", "}\n    public function testTransfer(): void {}\n}\n"))
        self.assertEqual(self.check().returncode, 0)

    def test_added_skip_marker_fails(self):
        (self.repo / TEST_FILE).write_text(ORIGINAL.replace("{ $this->assertSame(3, 1 + 2); }", "{ " + MARKER + " $this->assertSame(3, 1 + 2); }"))
        result = self.check()
        self.assertEqual(result.returncode, 1)
        self.assertIn("marqueur de désactivation", result.stderr)

    def test_removed_test_case_fails(self):
        (self.repo / TEST_FILE).write_text("\n".join(line for line in ORIGINAL.split("\n") if "testRounding" not in line))
        result = self.check()
        self.assertEqual(result.returncode, 1)
        self.assertIn("1 cas de test en moins", result.stderr)

    def test_emptied_test_fails(self):
        (self.repo / TEST_FILE).write_text(ORIGINAL.replace("$this->assertSame(3, 1 + 2);", ""))
        result = self.check()
        self.assertEqual(result.returncode, 1)
        self.assertIn("1 assertion(s) en moins", result.stderr)

    def test_neutralised_tests_fail(self):
        rounding = "    public function testRounding(): void { $this->assertSame(2, intdiv(5, 2)); }\n"
        variants = {
            "commented out": (ORIGINAL.replace(rounding, "    // " + rounding.strip() + "\n"), "1 cas de test en moins"),
            "block comment": (ORIGINAL.replace(rounding, "    /*\n" + rounding + "    */\n"), "neutralisé"),
            "early return": (ORIGINAL.replace("{ $this->assertSame(3, 1 + 2); }",
                                              "{\n        return;\n        $this->assertSame(3, 1 + 2);\n    }"), "neutralisé"),
            "early return with a comment": (ORIGINAL.replace(
                "{ $this->assertSame(3, 1 + 2); }",
                "{\n        return; // TODO\n        $this->assertSame(3, 1 + 2);\n    }"), "neutralisé"),
            "early return with a hash comment": (ORIGINAL.replace(
                "{ $this->assertSame(3, 1 + 2); }",
                "{\n        return; # later\n        $this->assertSame(3, 1 + 2);\n    }"), "neutralisé"),
        }
        for label, (content, expected) in variants.items():
            with self.subTest(label=label):
                (self.repo / TEST_FILE).write_text(content)
                result = self.check()
                self.assertEqual(result.returncode, 1, result.stderr)
                self.assertIn(expected, result.stderr)

    def test_comments_and_docblocks_are_not_flagged(self):
        documented = ORIGINAL.replace("    public function testSum", "    /**\n     * Sum rule.\n     */\n    // see FINANCE\n    public function testSum")
        (self.repo / TEST_FILE).write_text(documented)
        self.assertEqual(self.check().returncode, 0)

    def test_waiver_trailer_covers_only_the_file_it_names(self):
        git(self.repo, "rm", "-q", TEST_FILE)
        git(self.repo, "commit", "-q", "-m", "remove test")
        self.assertEqual(self.check().returncode, 1)
        git(self.repo, "commit", "-q", "--amend", "-m", f"remove test\n\nTests-Weakened: {TEST_FILE} obsolete rule")
        waived = self.check()
        self.assertEqual(waived.returncode, 0)
        self.assertIn("DÉROGATION", waived.stderr)
        git(self.repo, "rm", "-q", OTHER_FILE)   # a later weakening of another file is not covered
        git(self.repo, "commit", "-q", "-m", "remove another test")
        later = self.check()
        self.assertEqual(later.returncode, 1)
        self.assertIn(f"ÉCHEC {OTHER_FILE}", later.stderr)

    def test_usage_error(self):
        self.assertEqual(script("check_tests.py", "--base", cwd=self.repo).returncode, 2)

    def test_missing_default_base_is_reported_as_not_run(self):
        git(self.repo, "branch", "-m", "main", "trunk")   # neither origin/main nor main exists any more
        result = script("check_tests.py", cwd=self.repo)
        self.assertEqual(result.returncode, 0)
        self.assertIn("NON EXÉCUTÉ", result.stdout)

    def test_explicit_base_that_does_not_exist_is_an_error(self):
        result = script("check_tests.py", "--base", "no-such-ref", cwd=self.repo)
        self.assertEqual(result.returncode, 2)
        self.assertIn("introuvable", result.stderr)
