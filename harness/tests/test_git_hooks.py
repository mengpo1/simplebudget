"""The Git hooks refuse forbidden commits and pushes, with real git commands on throwaway repositories."""
from helpers import HOOKS, RepoTestCase, fake_secret, git


class GitHooksTest(RepoTestCase):
    def setUp(self):
        self.remote = self.make_dir()
        git(self.remote, "init", "-q", "--bare", "-b", "main")
        self.repo = self.make_repo(branch="main")
        git(self.repo, "remote", "add", "origin", str(self.remote))
        git(self.repo, "push", "-q", "origin", "main")           # before the hooks are installed
        git(self.repo, "config", "core.hooksPath", str(HOOKS))
        git(self.repo, "checkout", "-q", "-b", "feature/work")

    def commit(self, name="notes.txt", content="clean\n", message="work"):
        (self.repo / name).write_text(content)
        git(self.repo, "add", "-A")
        return git(self.repo, "commit", "-q", "-m", message, check=False)

    def remote_sha(self, branch):
        return git(self.remote, "rev-parse", "--verify", "-q", f"refs/heads/{branch}", check=False).stdout.strip()

    def test_clean_commit_and_push_on_a_feature_branch_are_accepted(self):
        self.assertEqual(self.commit().returncode, 0)
        self.assertEqual(git(self.repo, "push", "-q", "origin", "feature/work", check=False).returncode, 0)
        self.assertEqual(self.remote_sha("feature/work"), git(self.repo, "rev-parse", "HEAD").stdout.strip())

    def test_commit_on_main_is_refused(self):
        git(self.repo, "checkout", "-q", "main")
        before = git(self.repo, "rev-parse", "HEAD").stdout
        result = self.commit()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("interdit", result.stderr)
        self.assertEqual(git(self.repo, "rev-parse", "HEAD").stdout, before)

    def test_commit_with_a_secret_is_refused(self):
        before = git(self.repo, "rev-parse", "HEAD").stdout
        result = self.commit(name="config.txt", content=f"token = {fake_secret()}\n")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("github-token", result.stderr)
        self.assertNotIn(fake_secret(), result.stderr + result.stdout, "the secret itself must not be echoed")
        self.assertEqual(git(self.repo, "rev-parse", "HEAD").stdout, before)

    def test_push_to_main_is_refused(self):
        self.commit()
        before = self.remote_sha("main")
        result = git(self.repo, "push", "origin", "feature/work:main", check=False)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("pre-push", result.stderr)
        self.assertEqual(self.remote_sha("main"), before)

    def test_force_push_is_refused(self):
        self.commit()
        git(self.repo, "push", "-q", "origin", "feature/work")
        before = self.remote_sha("feature/work")
        git(self.repo, "commit", "-q", "--amend", "-m", "rewritten history")
        result = git(self.repo, "push", "--force", "origin", "feature/work", check=False)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("force-push", result.stderr)
        self.assertEqual(self.remote_sha("feature/work"), before)
