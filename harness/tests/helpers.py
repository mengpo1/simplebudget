"""Shared helpers for the harness self-tests (stdlib only, hermetic Git config)."""
import os
import random
import shutil
import string
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SCRIPTS = ROOT / "harness" / "scripts"
HOOKS = ROOT / "harness" / "hooks"

GIT_ENV = {
    **os.environ,
    "GIT_CONFIG_GLOBAL": os.devnull, "GIT_CONFIG_SYSTEM": os.devnull,
    "GIT_AUTHOR_NAME": "Harness Test", "GIT_AUTHOR_EMAIL": "harness@example.invalid",
    "GIT_COMMITTER_NAME": "Harness Test", "GIT_COMMITTER_EMAIL": "harness@example.invalid",
}
for _var in ("GIT_DIR", "GIT_WORK_TREE", "GIT_INDEX_FILE", "SIMPLEBUDGET_ALLOW_REAL_BANK"):
    GIT_ENV.pop(_var, None)


def run(args, cwd, env=None, stdin=None):
    return subprocess.run([str(a) for a in args], cwd=cwd, env=env or GIT_ENV, input=stdin,
                          capture_output=True, text=True)


def git(cwd, *args, check=True):
    result = run(["git", *args], cwd)
    if check and result.returncode != 0:
        raise AssertionError(f"git {' '.join(args)}: {result.stderr}")
    return result


def script(name, *args, cwd, env=None, stdin=None):
    return run([sys.executable, SCRIPTS / name, *args], cwd, env=env, stdin=stdin)


def fake_secret(prefix="gh" + "p_", length=40):
    """Synthetic token built at runtime so that this repository never contains one."""
    return prefix + "".join(random.Random(7).choices(string.ascii_letters + string.digits, k=length))


def fake_iban(country="FR", bban="1234567890ABCDEFGHIJK42"):
    """Checksum-valid IBAN on a made-up BBAN (computed, never written in the repo)."""
    check = 98 - int("".join(str(int(c, 36)) for c in bban + country + "00")) % 97
    return f"{country}{check:02d}{bban}"


class RepoTestCase(unittest.TestCase):
    def make_dir(self):
        path = Path(tempfile.mkdtemp(prefix="harness-test-"))
        self.addCleanup(shutil.rmtree, path, ignore_errors=True)
        return path

    def make_repo(self, branch="feature/work"):
        """Temporary repository with one commit on main, checked out on `branch`."""
        repo = self.make_dir()
        git(repo, "init", "-q", "-b", "main")
        (repo / "README.md").write_text("fixture\n")
        git(repo, "add", "-A")
        git(repo, "commit", "-q", "-m", "initial")
        if branch != "main":
            git(repo, "checkout", "-q", "-b", branch)
        return repo
