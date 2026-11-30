"""The Claude Code PreToolUse guard blocks forbidden actions and lets ordinary work through."""
import json
import os
import sys
import time

from helpers import GIT_ENV, SCRIPTS, RepoTestCase, run


class GuardTestCase(RepoTestCase):
    def guard(self, tool, tool_input, cwd, extra_env=None, project=None):
        payload = {"hook_event_name": "PreToolUse", "tool_name": tool, "tool_input": tool_input, "cwd": str(cwd)}
        env = {**GIT_ENV, "CLAUDE_PROJECT_DIR": str(project or cwd), **(extra_env or {})}
        return run([sys.executable, SCRIPTS / "guard.py"], cwd, env=env, stdin=json.dumps(payload))

    def assertBlocked(self, result, label):
        self.assertEqual(result.returncode, 2, f"should be BLOCKED: {label}\n{result.stderr}")
        self.assertIn("guard [", result.stderr)

    def assertAllowed(self, result, label):
        self.assertEqual(result.returncode, 0, f"should be ALLOWED: {label}\n{result.stderr}")


class BashGuardTest(GuardTestCase):
    BLOCKED = [
        "git push --force origin feature/work",
        "git push -f",
        "git push -uf origin feature/work",
        "git push --force-with-lease origin feature/work",
        "git push origin +feature/work",
        "git push origin feature/work:main",
        "git push origin main",
        "git push origin HEAD:refs/heads/main",
        "git push origin :feature/work",
        "git push --all origin",
        "git push --no-verify origin feature/work",
        "git commit --no-verify -m wip",
        "git commit -nm wip",
        "git -c core.hooksPath=/dev/null commit -m wip",
        "git config core.hooksPath /tmp/elsewhere",
        "gh pr merge 12 --squash",
        "gh api -X PUT repos/o/r/pulls/1/merge",
        "cd /tmp && git push --force",
        "bash -c 'git push --force origin feature/work'",
        "FOO=1 timeout 30 git push -f origin feature/work",
        'echo "$(git push --force origin feature/work)"',
        "git status; git push origin main",
        "curl -s https://bankaccountdata.gocardless.com/api/v2/token/new/",
        "curl -H 'Authorization: Bearer x' https://api.enablebanking.com/accounts/1/transactions",
        "cat real-data/releve.csv",
        "php artisan migrate:fresh --force",
        "php artisan migrate --env=production",
        "dropdb simplebudget",
        'psql -c "DROP DATABASE simplebudget"',
        "pg_restore --clean -d simplebudget dump.bin",
        "dropdb simplebudget # not the _test one",
        'psql -d simplebudget_test -c "DROP DATABASE simplebudget"',
        # Found by the independent review of LOT-00: second line, shell keywords, wrappers, abbreviations.
        "echo hi\ngit push --force origin feature/work",
        "make ci\ngh pr merge 12 --squash",
        "if true; then git push --force origin feature/work; fi",
        "for i in 1; do git push origin main; done",
        "{ git push origin main; }",
        "! git push origin main",
        "sudo -u root git push -f",
        "find . -exec git push -f origin feature/work \\;",
        "gh -R owner/repo pr merge 1",
        'gh api graphql -f query="mutation{mergePullRequest(input:{})}"',
        "git push --forc origin feature/work",
        "git commit --no-verif -m wip",
        "git --config-env=core.hooksPath=X commit -m wip",
        "GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=core.hooksPath GIT_CONFIG_VALUE_0=/dev/null git commit -m wip",
        "sed -i s/a/b/ .git/config",
        "ls real-data; echo done",
        "ls real-data|head",
        'cat "real-data"/releve.csv',
        "cat real-dat*/releve.csv",
        "ls Real-Data/",
        "cat .env",
        "grep APP_KEY .env.production",
        "docker run --env-file=.env app",
        # N1 (second review): option between `pr` and `merge`, command substitutions anywhere.
        "gh pr -R owner/repo merge 1",
        "gh pr --repo owner/repo merge 1",
        "gh pr --repo=owner/repo merge 1 --squash",
        "x=`gh pr merge 1`",
        "out=`git push -f origin feature/work`",
        "echo \"$(gh pr merge 1 --subject 'x (y)')\"",
        'echo "$(gh pr merge $(cat number.txt))"',
        'echo "$(test -n "$(cat number.txt)" && gh pr merge 1)"',
        "echo \"res: $(git push origin main 2>&1 | grep -v '(up)')\"",
        "bash <<EOF\ngit push --force origin feature/work\nEOF",
        "cat <<EOF | sh\ngh pr merge 1\nEOF",
        # N3 (second review): ways of switching the hooks or the guard off through the shell.
        "git config --get core.hooksPath; git config core.hooksPath /dev/null",
        'git -c core.hooksPath=/dev/null commit -m "explain --get"',
        "git config --local --edit",
        "git config --remove-section core",
        "echo '{\"disableAllHooks\": true}' > .claude/settings.local.json",
        "echo x >> .claude/settings.json",
        "rm harness/hooks/pre-push",
        "cd .git && rm -rf hooks",
        "git rm harness/hooks/pre-push",
        "mv harness/scripts/guard.py /tmp/guard.py",
        "cp /dev/null harness/hooks/pre-commit",
        "sed -i s/exit/true/ harness/hooks/pre-push",
        "tee harness/hooks/pre-push < /dev/null",
        "FOO=1 rm harness/hooks/pre-push",
        "if true; then rm -f harness/scripts/guard.py; fi",
        # Third review, R1: the shell expands unquoted heredocs; a shell may be named by its path.
        "cat <<EOF\n$(gh pr merge 1)\nEOF",
        'gh pr comment 12 --body "$(cat <<EOF\nstatus: $(gh pr merge 12 --squash)\nEOF\n)"',
        'gh pr create --body "$(cat <<EOF\nthen run `gh pr merge 12 --squash`\nEOF\n)"',
        "/bin/bash <<EOF\ngit push --force origin feature/work\nEOF",
        "/bin/bash <<'EOF'\ngit push --force origin feature/work\nEOF",
        "cat <<EOF | /bin/sh\ngh pr merge 1\nEOF",
        'bash -c "$(cat <<EOF\ngh pr merge 1\nEOF\n)"',
        "bash -c \"$(cat <<'EOF'\ngh pr merge 1\nEOF\n)\"",
        # R2: a `cd` never hides the directory the shell may still be in.
        'cd "$CLAUDE_PROJECT_DIR" && rm harness/hooks/pre-push',
        "(cd docs && ls); rm harness/hooks/pre-push",
        "cd missing 2>/dev/null; rm harness/hooks/pre-push",
        # R3: ordinary equivalents of the N3 mechanisms.
        "sed -i '' 's/exit 1/exit 0/' harness/hooks/pre-push",
        "sed --in-place s/exit/true/ harness/hooks/pre-push",
        "perl -pi -e s/exit/true/ harness/hooks/pre-push",
        'git commit -m "" -n',
        "chmod -x harness/hooks/pre-push",
        "chmod 644 harness/scripts/guard.py",
        "rm -rf .claude",
        "git rm -r .claude",
        "cp /tmp/settings.json .claude/",
        "chmod -x .git/hooks/pre-push",
        "git config --file .git/config core.bare true",
        "git config --edi",
        "sudo rm harness/hooks/pre-push",
        "while true; do mv harness/hooks/pre-push /tmp/; done",
        "true || { tee harness/hooks/pre-push; }",
        "if false; then true; else rm harness/hooks/pre-push; fi",
        "! chmod -x harness/hooks/pre-commit",
        # Unbalanced quotes fall back to a cruder split, which still sees the command and the redirection.
        'echo "unterminated; git push --force origin feature/work',
        "echo 'unterminated > .claude/settings.local.json",
        # Deeply nested or very numerous substitutions are refused instead of being left unanalysed.
        "echo " + "$(" * 40,
        "echo " + "$(true) " * 250,
        # Fourth review pass: forms no test covered yet.
        "sed -ie s/exit/true/ harness/hooks/pre-push",
        "sed -i.bak s/exit/true/ harness/hooks/pre-push",
        "perl -i.bak -pe s/exit/true/ harness/hooks/pre-push",
        "git config -e",
        "ls .git/hooks",
        "cat <<'EOF' | sh\ngh pr merge 1\nEOF",
        'git -c core.hooksPath=/dev/null commit -m "git config --get core.hookspath"',
        'eval "git push --force origin feature/work"',
    ]
    ALLOWED = [
        "git status",
        "git push",
        "git push -u origin feature/work",
        "git push origin HEAD",
        'git commit -m "docs: never git push --force; never commit on main"',
        "git commit --amend -m reword",
        "git log --oneline -n 5",
        "git config --get core.hooksPath",
        "gh pr view 12",
        "php artisan migrate:fresh --seed",
        "php artisan test --filter=Balance",
        "dropdb simplebudget_test",
        'psql -c "DROP DATABASE simplebudget_restore_test"',
        "curl -s https://enablebanking.com/docs/api/reference/",
        "make check",
        'git commit -m "-n"',
        "git commit -mnothing",
        "cat .env.example",
        "php artisan test --env=testing",
        "ls *",
        "echo real-database",
        'psql -d simplebudget_test -c "TRUNCATE transactions"',
        "pg_restore -d simplebudget dump.bin",
        "grep -rn git harness/",
        # Must stay usable after the N1/N3 fixes.
        "gh pr list --search merge",
        "gh pr view 12 --repo owner/repo",
        "git commit -m \"$(cat <<'EOF'\nBlock gh pr merge variants (N1)\n\nNever git push --force.\nEOF\n)\"",
        "grep -rn hooksPath harness/",
        "cp harness/scripts/guard.py /tmp/guard-copy.py",
        "cp -r .claude /tmp/claude-copy",
        "chmod +x harness/scripts/new_check.py",
        "perl -Ilib -ne print harness/scripts/guard.py",
        "cd harness && python3 -m unittest discover -s tests 2>&1 | tail -3",
        "python3 harness/scripts/scan_secrets.py --all > /tmp/scan.log 2>&1",
        "git commit -F - <<'EOF'\n" + "Mention `make ci` again.\n" * 300 + "EOF",
        "grep -n cp harness/scripts/guard.py",
        "sed -n 1,5p harness/hooks/pre-push",
        "python3 harness/scripts/check_harness.py",
        "echo ok > notes.txt",
        "rm -rf storage/framework/cache",
        "cd harness && ls",
    ]

    def test_forbidden_commands_are_blocked(self):
        repo = self.make_repo()
        for command in self.BLOCKED:
            with self.subTest(command=command):
                self.assertBlocked(self.guard("Bash", {"command": command}, repo), command)

    def test_ordinary_commands_are_allowed(self):
        repo = self.make_repo()
        for command in self.ALLOWED:
            with self.subTest(command=command):
                self.assertAllowed(self.guard("Bash", {"command": command}, repo), command)

    def test_main_branch_is_protected(self):
        main_repo, feature_repo = self.make_repo(branch="main"), self.make_repo()
        for command in ("git commit -m wip", "git merge feature/work", "git push", "git push origin HEAD"):
            with self.subTest(command=command):
                self.assertBlocked(self.guard("Bash", {"command": command}, main_repo), command)
        self.assertAllowed(self.guard("Bash", {"command": "git status"}, main_repo), "git status on main")
        self.assertBlocked(self.guard("Bash", {"command": f"git -C {main_repo} commit -m wip"}, feature_repo), "-C main")
        self.assertAllowed(self.guard("Bash", {"command": f"git -C {feature_repo} commit -m wip"}, main_repo), "-C feature")
        self.assertBlocked(self.guard("Bash", {"command": f"cd {main_repo} && git commit -m wip"}, feature_repo), "cd main")
        self.assertBlocked(self.guard("Bash", {"command": f"cd -P {main_repo} && git commit -m wip"}, feature_repo), "cd -P")
        # From main, a `cd` elsewhere proves nothing: a subshell or a failed cd leaves the shell on main.
        for command in (f"(cd {feature_repo} && ls); git commit -m wip", "cd missing 2>/dev/null; git commit -m wip",
                        'cd "$CLAUDE_PROJECT_DIR" && git commit -m wip', f"cd -P {feature_repo} && git push"):
            with self.subTest(command=command):
                self.assertBlocked(self.guard("Bash", {"command": command}, main_repo), command)

    def test_real_bank_access_needs_the_owner_opt_in(self):
        repo = self.make_repo()
        command = {"command": "curl https://api.enablebanking.com/aspsps?country=FR"}
        self.assertBlocked(self.guard("Bash", command, repo), "bank host without opt-in")
        self.assertAllowed(self.guard("Bash", command, repo, {"SIMPLEBUDGET_ALLOW_REAL_BANK": "1"}), "owner opt-in")
        # Setting the variable inside the command does not reach the guard process.
        inline = {"command": "SIMPLEBUDGET_ALLOW_REAL_BANK=1 curl https://api.enablebanking.com/aspsps"}
        self.assertBlocked(self.guard("Bash", inline, repo), "inline opt-in")

    def test_analysis_cost_is_bounded(self):
        repo = self.make_repo()
        started = time.monotonic()
        result = self.guard("Bash", {"command": "echo " + "$(" * 800}, repo)
        self.assertBlocked(result, "800 unclosed substitutions")
        self.assertIn("guard [complex]", result.stderr)
        self.assertLess(time.monotonic() - started, 5, "the guard must answer well within its 10 s hook timeout")

    def test_guard_fails_closed(self):
        repo = self.make_repo()
        result = run([sys.executable, SCRIPTS / "guard.py"], repo, env={**GIT_ENV}, stdin="not json")
        self.assertEqual(result.returncode, 2)
        self.assertIn("guard [error]", result.stderr)


class FileGuardTest(GuardTestCase):
    def test_file_rules(self):
        repo = self.make_repo()
        blocked = [
            ("Edit", {"file_path": str(repo / ".env")}),
            ("Write", {"file_path": str(repo / ".env.production")}),
            ("Read", {"file_path": str(repo / ".env")}),
            ("Read", {"file_path": str(repo / "real-data" / "releve.ofx")}),
            ("Grep", {"pattern": "IBAN", "path": str(repo / "real-data")}),
            ("Edit", {"file_path": "/srv/upstream/firefly-iii/app/Models/Account.php"}),
            ("Write", {"file_path": "../../../../../../../srv/outside.txt"}),
            ("WebFetch", {"url": "https://api.enablebanking.com/aspsps?country=FR"}),
            ("Read", {"file_path": str(repo / "Real-Data" / "releve.ofx")}),
            ("Glob", {"pattern": "real-data/**"}),
            ("Glob", {"pattern": "**/.env*"}),
            ("Grep", {"pattern": "IBAN", "glob": ".env"}),
            ("Edit", {"file_path": str(repo / "project" / ".git" / "config")}),
            ("Write", {"file_path": os.path.join(os.path.expanduser("~"), ".claude", "settings.json")}),
        ]
        allowed = [
            ("Write", {"file_path": str(repo / ".env.example")}),
            ("Edit", {"file_path": str(repo / "app" / "Models" / "Account.php")}),
            ("Write", {"file_path": "app/Models/Account.php"}),
            ("Read", {"file_path": "/srv/upstream/firefly-iii/app/Models/Account.php"}),
            ("Write", {"file_path": os.path.join(os.path.expanduser("~"), ".claude", "plans", "plan.md")}),
            ("WebFetch", {"url": "https://enablebanking.com/docs/"}),
            ("Glob", {"pattern": "**/*.php"}),
            ("Grep", {"pattern": "real-data", "glob": "*.md"}),
        ]
        project = repo / "project"
        project.mkdir()
        for tool, tool_input in blocked:
            with self.subTest(tool=tool, tool_input=tool_input):
                self.assertBlocked(self.guard(tool, tool_input, project, project=project), f"{tool} {tool_input}")
        for tool, tool_input in allowed:
            with self.subTest(tool=tool, tool_input=tool_input):
                self.assertAllowed(self.guard(tool, tool_input, project, project=project), f"{tool} {tool_input}")
