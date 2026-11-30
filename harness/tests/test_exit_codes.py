"""Failures are detected and propagate through the runner and through `make` (no check can fail silently)."""
import os
import shutil
import sys

from helpers import GIT_ENV, ROOT, RepoTestCase, fake_secret, git, run


class ExitCodeTest(RepoTestCase):
    def project_copy(self):
        """A committed copy of this project in a throwaway repository."""
        copy = self.make_dir() / "project"
        ignore = shutil.ignore_patterns(".git", "__pycache__", "vendor", "node_modules", "real-data")
        shutil.copytree(ROOT, copy, ignore=ignore)
        if (ROOT / "vendor").is_dir():  # PHP tools used by `make lint`: shared, not copied
            (copy / "vendor").symlink_to(ROOT / "vendor")
        git(copy, "init", "-q", "-b", "feature/copy")
        git(copy, "add", "-A")
        git(copy, "commit", "-q", "-m", "copy")
        return copy

    def make(self, copy, *args):
        return run(["make", "--no-print-directory", *args], copy, env={**GIT_ENV, "CI": "1"})

    def test_runner_reports_a_deliberately_failing_test(self):
        result = run([sys.executable, "-m", "unittest", "must_fail_case"], ROOT / "harness" / "tests" / "fixtures")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("FAILED (failures=1)", result.stderr)

    def test_make_check_propagates_a_failing_control(self):
        copy = self.project_copy()
        baseline = self.make(copy, "check")
        self.assertEqual(baseline.returncode, 0, baseline.stdout + baseline.stderr)
        (copy / "leak.txt").write_text(f"token={fake_secret()}\n")
        git(copy, "add", "leak.txt")
        self.assertNotEqual(self.make(copy, "check").returncode, 0)
        self.assertNotEqual(self.make(copy, "ci", "TESTS=test_scan_secrets.py").returncode, 0)

    def test_make_test_harness_propagates_a_failing_test(self):
        copy = self.project_copy()
        shutil.copy(copy / "harness/tests/fixtures/must_fail_case.py", copy / "harness/tests/test_injected_failure.py")
        result = self.make(copy, "test-harness", "TESTS=test_injected_failure.py")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("FAILED", result.stdout + result.stderr)
