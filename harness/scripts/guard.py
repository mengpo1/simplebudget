#!/usr/bin/env python3
"""Claude Code PreToolUse guard.

Reads the hook payload (JSON) on stdin. Exit 0 = no objection, exit 2 = blocked
(reason on stderr). Any internal error blocks (fail closed).
Runnable by hand:  echo '{"tool_name":"Bash","tool_input":{"command":"..."}}' | guard.py
This is a safety net against mistakes, not a security boundary (docs/SECURITY.md).
"""
import fnmatch
import json
import os
import re
import shlex
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(os.environ.get("CLAUDE_PROJECT_DIR") or Path(__file__).resolve().parents[2]).resolve()
PROTECTED_BRANCHES = {"main", "master"}
# API hosts of bank-data providers. Reaching them is a real bank access (needs the owner's consent).
BANK_API_HOSTS = (
    "bankaccountdata.gocardless.com",
    "ob.nordigen.com",
    "api.enablebanking.com",
    "bridge.simplefin.org",
    "api.pluggy.ai",
    "saltedge.com/api",
)
ALLOW_BANK_ENV = "SIMPLEBUDGET_ALLOW_REAL_BANK"
REAL_DATA = "real-data"
SHELLS = {"sh", "bash", "zsh", "dash", "ksh"}
OPERATORS = ";&|()<>\n"
WRITE_TOOLS = ("Edit", "Write", "MultiEdit", "NotebookEdit")


class Blocked(Exception):
    pass


def deny(rule, message):
    raise Blocked(f"guard [{rule}] {message}")


def current_branch(cwd):
    out = subprocess.run(
        ["git", "-C", str(cwd), "symbolic-ref", "--quiet", "--short", "HEAD"],
        capture_output=True, text=True,
    )
    return out.stdout.strip()


def is_option(arg, name, minimum):
    """True for --name and for the abbreviations git accepts (--forc, --no-verif...)."""
    arg = arg.split("=", 1)[0]
    return len(arg) >= minimum and name.startswith(arg)


def glob_matches(word, name):
    """True if `word` is a glob (with at least 3 literal characters) that would expand to `name`."""
    return bool(re.search(r"[*?\[]", word)) and len(re.sub(r"[*?\[\]]", "", word)) >= 3 \
        and fnmatch.fnmatchcase(name, word)


def secret_file(name):
    name = name.lower()
    return name == ".env" or (name.startswith(".env.") and name != ".env.example") or glob_matches(name, ".env")


def mentions_real_data(text):
    low = text.lower()
    if re.search(rf"(?<![\w-]){REAL_DATA}(?![\w-])", low):
        return True
    return any(glob_matches(word, REAL_DATA) for word in re.split(r"[\s/'\"=;|&()<>]+", low))


# --- Bash -------------------------------------------------------------------

def split_segments(command):
    """Split a shell command into simple commands (lists of words); newlines separate commands."""
    try:
        lexer = shlex.shlex(command, posix=True, punctuation_chars=OPERATORS)
        lexer.whitespace = " \t\r"
        lexer.whitespace_split = True
        tokens = list(lexer)
    except ValueError:  # unbalanced quotes, heredocs...: crude but conservative split
        return [seg.split() for seg in re.split(r"&&|\|\||[;|&\n()]", command) if seg.strip()]
    segments, current = [], []
    for token in tokens:
        if all(char in OPERATORS for char in token):
            if current:
                segments.append(current)
            current = []
        else:
            current.append(token)
    if current:
        segments.append(current)
    return segments


def check_git_push(args, cwd):
    flags = [a for a in args if a.startswith("-")]
    positional = [a for a in args if not a.startswith("-")]
    for flag in flags:
        short = re.fullmatch(r"-[A-Za-z]+", flag)
        if flag.startswith("--for") or is_option(flag, "--mirror", 5) or (short and "f" in flag):
            deny("push-force", "force-push interdit (décision de gouvernance : aucun force-push).")
        if is_option(flag, "--delete", 5) or is_option(flag, "--all", 4) or is_option(flag, "--prune", 5) \
                or (short and "d" in flag):
            deny("push-main", f"`git push {flag}` peut modifier ou supprimer main : interdit.")
        if is_option(flag, "--no-verify", 9):
            deny("no-verify", "contournement des hooks Git interdit (--no-verify).")
    refspecs = positional[1:] or ["HEAD"]
    for refspec in refspecs:
        if refspec.startswith("+"):
            deny("push-force", "force-push interdit (refspec préfixé par '+').")
        src, sep, dst = refspec.partition(":")
        if sep and not src:
            deny("push-main", "suppression d'une branche distante par refspec vide : interdit.")
        target = dst or src
        if target == "HEAD":
            target = current_branch(cwd)
        if target.removeprefix("refs/heads/") in PROTECTED_BRANCHES:
            deny("push-main", "push direct vers main interdit : passer par une branche dédiée et une PR.")


def check_git_commit(args):
    takes_value = ("-m", "--message", "-F", "--file", "-C", "-c", "--author", "--date", "--fixup", "--squash", "-t")
    skip = False
    for arg in args:
        if skip or arg in takes_value:
            skip = not skip and arg in takes_value
            continue
        cluster = re.fullmatch(r"-([A-Za-z]+)", arg)
        if is_option(arg, "--no-verify", 9) or (cluster and "n" in cluster.group(1).split("m")[0]):
            deny("no-verify", "contournement des hooks Git interdit (git commit --no-verify).")


def check_git(tokens, cwd):
    i = 1
    while i < len(tokens) and tokens[i].startswith("-"):
        if tokens[i] == "-C" and i + 1 < len(tokens):
            cwd = Path(cwd) / tokens[i + 1]
        i += 2 if tokens[i] in ("-C", "-c", "--git-dir", "--work-tree", "--namespace") else 1
    if i >= len(tokens):
        return
    sub, args = tokens[i], tokens[i + 1:]
    if sub == "push":
        check_git_push(args, cwd)
    elif sub in ("commit", "merge", "cherry-pick", "revert", "am"):
        if sub == "commit":
            check_git_commit(args)
        if current_branch(cwd) in PROTECTED_BRANCHES:
            deny("main-commit", f"`git {sub}` sur main interdit : travailler sur une branche dédiée.")


def check_gh(tokens):
    rest = tokens[1:]
    if any(a == "pr" and b == "merge" for a, b in zip(rest, rest[1:])):
        deny("merge", "fusion de PR interdite aux agents : la fusion appartient au porteur.")
    if "api" in rest and re.search(r"/merges?\b|auto_merge|mergePullRequest|AutoMerge|mergeBranch", " ".join(rest)):
        deny("merge", "fusion via l'API GitHub interdite aux agents.")


def check_segment(tokens, cwd, depth):
    """Every `git`/`gh` word is analysed wherever it stands (after sudo, then, do, xargs, -exec...)."""
    for i, token in enumerate(tokens):
        program = os.path.basename(token)
        if program == "git":
            check_git(tokens[i:], cwd)
        elif program == "gh":
            check_gh(tokens[i:])
        elif program in SHELLS and depth < 4:
            for j in range(i + 1, len(tokens) - 1):
                if re.fullmatch(r"-[A-Za-z]*c", tokens[j]):
                    check_command(tokens[j + 1], cwd, depth + 1)
        elif program == "eval" and depth < 4:
            check_command(" ".join(tokens[i + 1:]), cwd, depth + 1)
        for part in token.split("="):
            if secret_file(os.path.basename(part)):
                deny("secret-path", f"{os.path.basename(part)} contient des secrets : aucun accès par un agent.")
        if depth < 4:  # command substitutions kept inside a quoted word
            for inner in re.findall(r"\$\(([^()]*)\)|`([^`]*)`", token):
                check_command(inner[0] or inner[1], cwd, depth + 1)


def check_command(command, cwd, depth=0):
    for segment in split_segments(command):
        check_segment(segment, cwd, depth)


def check_bash(command, cwd):
    low = command.lower()
    if os.environ.get(ALLOW_BANK_ENV) != "1":
        for host in BANK_API_HOSTS:
            if host in low:
                deny("bank", f"accès à {host} = accès bancaire réel, interdit sans accord explicite du porteur "
                             f"(qui lance alors Claude Code avec {ALLOW_BANK_ENV}=1).")
    if mentions_real_data(command):
        deny("real-data", f"{REAL_DATA}/ est réservé aux données bancaires réelles : aucun accès par un agent.")
    if ("hookspath" in low and not re.search(r"config\s+--get(-all)?\s+core\.hookspath", low)) \
            or re.search(r"\.git/(config|hooks)\b", low):
        deny("hooks", "modification de la configuration ou des hooks Git interdite (utiliser `make bootstrap`).")
    if re.search(r"\bartisan\b", low) and re.search(r"\b(migrate|db:)", low) \
            and re.search(r"--force\b|production", low):
        deny("db", "commande artisan de base de données forcée ou visant la production : réservée au porteur.")
    for match in re.finditer(r"\bdropdb\b|\bdrop\s+database\b|\bpg_restore\b", low):
        target = re.split(r"[;|&\n#]", low[match.end():])[0]  # rest of the same command, comments excluded
        if match.group(0) == "pg_restore" and not re.search(r"--clean|\s-c\b", target):
            continue
        if not re.search(r"\w_test\b", target):
            deny("db", "suppression ou écrasement d'une base PostgreSQL autorisé uniquement si son nom finit par _test.")
    check_command(command, cwd)


# --- File tools ---------------------------------------------------------------

def check_file(tool, tool_input, cwd):
    for key in ("pattern", "glob"):  # Glob pattern, Grep file filter
        value = str(tool_input.get(key) or "")
        if tool in ("Glob", "Grep") and (key == "glob" or tool == "Glob") and \
                (mentions_real_data(value) or any(secret_file(part) for part in re.split(r"[/{},]", value))):
            deny("secret-path", "recherche visant des données réelles ou des secrets : interdite.")
    raw = tool_input.get("file_path") or tool_input.get("notebook_path") or tool_input.get("path") or ""
    if not raw:
        return
    path = Path(raw)
    if not path.is_absolute():
        path = Path(cwd) / path
    path = Path(os.path.realpath(path))
    if REAL_DATA in (part.lower() for part in path.parts):
        deny("real-data", f"{REAL_DATA}/ est réservé aux données bancaires réelles : aucun accès par un agent.")
    if secret_file(path.name):
        deny("secret-path", f"{path.name} contient des secrets : aucun accès par un agent.")
    if tool in WRITE_TOOLS:
        if ".git" in path.parts:
            deny("hooks", "édition directe du répertoire .git interdite.")
        claude_home = Path.home() / ".claude"
        allowed = [ROOT, Path(os.path.realpath(tempfile.gettempdir())), Path("/tmp"), Path("/private/tmp"),
                   claude_home / "plans", claude_home / "projects"]
        if not any(path == base or base in path.parents for base in allowed):
            deny("outside", f"écriture hors du projet interdite ({path}) : ni dépôt upstream, ni configuration globale.")


def main():
    payload = json.load(sys.stdin)
    tool = payload.get("tool_name", "")
    tool_input = payload.get("tool_input") or {}
    cwd = payload.get("cwd") or os.getcwd()
    if tool == "Bash":
        check_bash(tool_input.get("command", ""), cwd)
    elif tool in WRITE_TOOLS or tool in ("Read", "Grep", "Glob"):
        check_file(tool, tool_input, cwd)
    elif tool == "WebFetch" and os.environ.get(ALLOW_BANK_ENV) != "1":
        url = str(tool_input.get("url", "")).lower()
        if any(host in url for host in BANK_API_HOSTS):
            deny("bank", "accès bancaire réel interdit sans accord explicite du porteur.")


if __name__ == "__main__":
    try:
        main()
    except Blocked as blocked:
        print(blocked, file=sys.stderr)
        sys.exit(2)
    except Exception as error:  # fail closed
        print(f"guard [error] contrôle impossible, action bloquée : {error!r}", file=sys.stderr)
        sys.exit(2)
