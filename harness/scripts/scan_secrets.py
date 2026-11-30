#!/usr/bin/env python3
"""Detect secrets and real banking identifiers before they reach Git.

Usage: scan_secrets.py --staged | --all | FILE...
Exit 0 = clean, 1 = findings, 2 = usage error.
A line containing `harness:allow-secret` is ignored (documented synthetic values only).
"""
import math
import re
import subprocess
import sys
from pathlib import Path

PATTERNS = [
    ("private-key", re.compile(r"-----BEGIN (?:[A-Z]+ )?PRIVATE KEY-----")),
    ("aws-access-key", re.compile(r"\bAKIA[0-9A-Z]{16}\b")),
    ("github-token", re.compile(r"\b(?:gh[pousr]_[A-Za-z0-9]{36,}|github_pat_[A-Za-z0-9_]{40,})\b")),
    ("api-key", re.compile(r"\bsk-[A-Za-z0-9_-]{24,}\b")),
    ("laravel-app-key", re.compile(r"APP_KEY\s*=\s*base64:[A-Za-z0-9+/]{43}=")),
    ("jwt", re.compile(r"\beyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b")),
]
CREDENTIAL = re.compile(
    r"(?i)(?:password|passwd|secret|token|api[_-]?key|access[_-]?key)\w*['\"]?"
    r"\s*(?:=>|[:=])\s*['\"]?([A-Za-z0-9+/=_.\-]{16,})"
)
# Two letters, two digits, then 11 to 30 characters possibly grouped by spaces (plain or no-break) or hyphens.
IBAN = re.compile(r"(?<![A-Za-z0-9])[A-Za-z]{2}\d{2}(?:[ \u00a0\u202f-]?[A-Za-z0-9]){11,30}")
IBAN_LENGTHS = {
    "AD": 24, "AT": 20, "BE": 16, "BG": 22, "CH": 21, "CY": 28, "CZ": 24, "DE": 22, "DK": 18, "EE": 20,
    "ES": 24, "FI": 18, "FR": 27, "GB": 22, "GI": 23, "GR": 27, "HR": 21, "HU": 28, "IE": 22, "IS": 26,
    "IT": 27, "LI": 21, "LT": 20, "LU": 20, "LV": 21, "MC": 27, "MT": 31, "NL": 18, "NO": 15, "PL": 28,
    "PT": 25, "RO": 24, "SE": 24, "SI": 19, "SK": 24, "SM": 27,
}
# Public documentation examples: valid checksum, belong to nobody.
EXAMPLE_IBANS = {
    "FR7630006000011234567890189", "FR1420041010050500013M02606", "DE89370400440532013000",
    "GB82WEST12345698765432", "NL91ABNA0417164300", "BE68539007547034", "ES9121000418450200051332",
}
FORBIDDEN_NAMES = re.compile(r"(^|/)(\.env(\.(?!example$)[^/]*)?|id_(rsa|ed25519|ecdsa)|[^/]*\.(pem|p12|pfx|key))$")
ALLOW_MARKER = "harness:allow-secret"


def entropy(value):
    return -sum(value.count(c) / len(value) * math.log2(value.count(c) / len(value)) for c in set(value))


def real_iban(candidate):
    """The IBAN contained in `candidate` if its length and checksum are valid and it is not a public example."""
    compact = re.sub(r"[^A-Za-z0-9]", "", candidate).upper()
    length = IBAN_LENGTHS.get(compact[:2])
    if not length or len(compact) < length:
        return None
    iban = compact[:length]  # the pattern is greedy: a following word may have been swallowed
    digits = "".join(str(int(char, 36)) for char in iban[4:] + iban[:4])
    return iban if int(digits) % 97 == 1 and iban not in EXAMPLE_IBANS else None


def scan_text(path, text):
    findings = []
    for number, line in enumerate(text.splitlines(), start=1):
        if ALLOW_MARKER in line:
            continue
        for name, pattern in PATTERNS:
            if pattern.search(line):
                findings.append((path, number, name))
        match = CREDENTIAL.search(line)
        if match:
            value = match.group(1)
            if re.search(r"\d", value) and re.search(r"[A-Za-z]", value) and entropy(value) >= 3.5:
                findings.append((path, number, "credential"))
        if any(real_iban(candidate) for candidate in IBAN.findall(line)):
            findings.append((path, number, "iban"))
    return findings


def scan_name(path):
    if FORBIDDEN_NAMES.search(path):
        return [(path, 0, "forbidden-file")]
    if "real-data" in Path(path).parts:
        return [(path, 0, "real-data")]
    return []


def git(*args):
    return subprocess.run(["git", *args], capture_output=True, check=True).stdout


def main(argv):
    if not argv:
        print(__doc__, file=sys.stderr)
        return 2
    if argv[0] == "--staged":
        names = git("diff", "--cached", "--name-only", "--diff-filter=ACMR", "-z").decode().split("\0")
        read = lambda name: git("show", f":{name}")
    elif argv[0] == "--all":
        names = git("ls-files", "-z").decode().split("\0")
        read = lambda name: Path(name).read_bytes() if Path(name).is_file() else b""
    else:
        names, read = argv, lambda name: Path(name).read_bytes()
    findings = []
    for name in filter(None, names):
        findings += scan_name(name)
        data = read(name)
        if data[:2] in (b"\xff\xfe", b"\xfe\xff"):  # UTF-16 bank exports
            text = data.decode("utf-16", errors="replace")
        elif b"\0" in data[:8192]:
            continue  # binary
        else:
            text = data.decode("utf-8", errors="replace")
        findings += scan_text(name, text)
    for path, number, kind in findings:
        # The matched value is never printed: reports and logs must not leak it.
        print(f"scan_secrets: {path}:{number}: {kind}", file=sys.stderr)
    if findings:
        print(f"scan_secrets: {len(findings)} problème(s) — secret ou donnée bancaire réelle probable.", file=sys.stderr)
        return 1
    print(f"scan_secrets: OK ({len([n for n in names if n])} fichier(s))")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
