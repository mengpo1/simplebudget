#!/usr/bin/env python3
"""Detect disabled or weakened tests between a base ref and the working tree.

Usage: check_tests.py [--base REF]      (default base: origin/main, else main)
Flags, per test file: deletion or rename, added skip/only markers, fewer test cases, fewer assertions
(commented-out lines do not count), added block comments or bare `return`, phpunit excludes.
Exit 0 = clean (or waived / not applicable), 1 = findings, 2 = usage error.
Waiver, per file: a commit of the range with the trailer `Tests-Weakened: <path> <reason>`
(reviewed by the owner in the PR). It does not cover other files.
Limit: a test rewritten with as many cases and assertions but weaker ones is not detected.
"""
import re
import subprocess
import sys

TEST_PATH = re.compile(r"(^|/)tests?/|Test\.php$|\.(spec|test)\.[jt]sx?$|(^|/)phpunit\.xml(\.dist)?$")
SKIP_MARKER = re.compile(
    r"markTestSkipped|markTestIncomplete|->skip\(|->todo\(|->only\(|\b(test|it|describe)\.(skip|only|fixme)\("
    r"|\bx(it|describe)\(|@unittest\.skip|\bskipTest\(|<exclude\b"
)
COUNTED = {
    "cas de test": re.compile(r"function\s+test\w*\s*\(|#\[Test\]|^\s*(it|test)\(|^\s*def\s+test_\w+"),
    "assertion(s)": re.compile(r"assert\w*\s*\(|\bexpect\s*\("),
}
# A commented-out line is no longer a test or an assertion (`#[Test]` is a PHP attribute, not a comment).
COMMENTED = re.compile(r"^\s*(//|/\*|\*|<!--|#(?!\[))")
# Ways of switching code off without deleting it: a block comment opener (not a docblock), a bare return.
NEUTRALISER = re.compile(r"^\s*/\*(?!\*)|^\s*return\s*;?\s*((//|#).*)?$")
TRAILER = re.compile(r"^Tests-Weakened:\s*(\S.*)$", re.MULTILINE)


def git(*args, check=True):
    result = subprocess.run(["git", *args], capture_output=True, text=True)
    if check and result.returncode != 0:
        raise SystemExit(f"check_tests: git {' '.join(args)}: {result.stderr.strip()}")
    return result


def find_base(candidates):
    for ref in candidates:
        merge_base = git("merge-base", "HEAD", ref, check=False)
        if merge_base.returncode == 0:
            return merge_base.stdout.strip()
    return None


def collect(base):
    """List of (path, message) for every weakening found in the diff."""
    findings = []
    for line in git("diff", "--name-status", "-M", base).stdout.splitlines():
        status, *paths = line.split("\t")
        if TEST_PATH.search(paths[0]) and status[0] in "DR":
            findings.append((paths[0], f"fichier de test supprimé ou renommé ({status})"))
    current, balance = None, {}
    for line in git("diff", "-U0", "-M", base).stdout.splitlines():
        if line.startswith("+++ "):
            current = line[6:] if line.startswith("+++ b/") else None
        elif line.startswith("--- ") or current is None or not TEST_PATH.search(current):
            continue
        elif line[:1] in "+-":
            sign = 1 if line[0] == "+" else -1
            if sign > 0 and SKIP_MARKER.search(line[1:]):
                findings.append((current, f"marqueur de désactivation ajouté : {line[1:].strip()[:80]}"))
            if sign > 0 and NEUTRALISER.search(line[1:]):
                findings.append((current, f"code de test neutralisé (commentaire de bloc ou return ajouté) : "
                                          f"{line[1:].strip()[:60]}"))
            if COMMENTED.search(line[1:]):
                continue
            for label, pattern in COUNTED.items():
                key = (current, label)
                balance[key] = balance.get(key, 0) + sign * len(pattern.findall(line[1:]))
    for (path, label), count in balance.items():
        if count < 0:
            findings.append((path, f"{-count} {label} en moins"))
    return findings


def main(argv):
    if argv and (argv[0] != "--base" or len(argv) != 2):
        print(__doc__, file=sys.stderr)
        return 2
    base = find_base(argv[1:] or ["origin/main", "main"])
    if base is None and argv:  # an explicit base that does not exist is a mistake, not "nothing to compare"
        print(f"check_tests: base de comparaison introuvable : {argv[1]}", file=sys.stderr)
        return 2
    if base is None:
        print("check_tests: NON EXÉCUTÉ — aucune base de comparaison (origin/main ou main introuvable).")
        return 0
    findings = collect(base)
    if not findings:
        print("check_tests: OK (aucun test désactivé ou affaibli)")
        return 0
    waivers = TRAILER.findall(git("log", "--format=%B", f"{base}..HEAD").stdout)
    failed = False
    for path, message in findings:
        waived = any(path in waiver for waiver in waivers)
        failed = failed or not waived
        print(f"check_tests: {'DÉROGATION' if waived else 'ÉCHEC'} {path}: {message}", file=sys.stderr)
    if failed:
        return 1
    print("check_tests: dérogations déclarées pour tous les constats — à valider par le porteur.")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
