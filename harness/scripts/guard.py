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
HEREDOC = re.compile(r"<<-?\s*(['\"]?)(\w+)\1([^\n]*)\n.*?^[ \t]*\2[ \t]*$", re.DOTALL | re.MULTILINE)
MODIFIERS = {"rm", "mv", "cp", "tee", "chmod"}  # plus sed/perl with -i
COMMAND_PREFIXES = {"sudo", "then", "do", "else", "{", "!", "git"}
MAX_ANALYSES = 200  # commands analysed per call, nested ones included: beyond that the call is refused
analyses = 0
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

def parse(command):
    """Simple commands of a shell command, as (words, redirection targets); newlines separate commands."""
    try:
        lexer = shlex.shlex(command, posix=True, punctuation_chars=OPERATORS)
        lexer.whitespace = " \t\r"
        lexer.whitespace_split = True
        tokens = list(lexer)
    except ValueError:  # unbalanced quotes...: crude but conservative split
        targets = re.findall(r">+\s*([^\s;&|()<>]+)", command)
        return [(seg.split(), targets) for seg in re.split(r"&&|\|\||[;|&\n()]", command) if seg.strip()]
    segments, words, targets, redirect = [], [], [], False
    for token in tokens:
        if not token or not all(char in OPERATORS for char in token):  # a word (possibly an empty argument)
            if not redirect:
                words.append(token)
            elif not re.fullmatch(r"\d+|-", token):  # `2>&1` duplicates a descriptor, it writes no file
                targets.append(token)
            redirect = False
        elif ">" in token:
            redirect = True  # the next word is the file written to; the command goes on
        elif words or targets:
            segments.append((words, targets))
            words, targets = [], []
    if words or targets:
        segments.append((words, targets))
    return segments


def without_data_heredocs(command):
    """Drop the bodies of quoted heredocs (<<'EOF': commit messages, PR descriptions), which the shell does not
    expand. Kept and analysed as commands: unquoted heredocs (the shell runs their substitutions) and any
    heredoc on a line that names a shell."""
    def body_removed(match):
        line_start = command.rfind("\n", 0, match.start()) + 1
        opening_line = command[line_start:match.start()] + match.group(3)
        feeds_shell = re.search(r"(?:^|[\s;&|(/])(?:ba|z|da|k)?sh\b", opening_line)
        return match.group(3) if match.group(1) and not feeds_shell else match.group(0)
    return HEREDOC.sub(body_removed, command)


def substitutions(command):
    """Bodies of `...` and $(...) wherever they stand. Quotes are not interpreted: over-approximation."""
    bodies = command.split("`")[1::2]
    start = command.find("$(")
    while start != -1:
        depth, end = 1, start + 2
        while end < len(command) and depth:
            depth += {"(": 1, ")": -1}.get(command[end], 0)
            end += 1
        bodies.append(command[start + 2:end - 1] if depth == 0 else command[start + 2:])
        start = command.find("$(", start + 2)
    return bodies


def protected_path(raw, cwds):
    """Harness controls: never written or deleted through the shell (the Edit tool asks the owner instead).
    `cwds` holds every directory the command may run from: one protected resolution is enough to refuse."""
    claude = ROOT / ".claude"
    for cwd in cwds:
        path = Path(os.path.realpath(Path(cwd) / os.path.expanduser(raw)))
        if path == claude or (path.parent == claude and path.name.startswith("settings")):
            return True
        if any(base == path or base in path.parents for base in (ROOT / "harness", ROOT / ".git")):
            return True
    return False


def modified_paths(program, args):
    """Arguments a file-modifying program writes to or removes."""
    paths = [arg for arg in args if not arg.startswith("-")]
    if program == "cp":
        return paths[-1:]  # destination only: copying out of harness/ is a read
    if program == "chmod" and any(re.fullmatch(r"[ugoa]*\+x", arg) for arg in paths):
        return []  # making a script executable removes no protection
    return paths


def on_protected_branch(cwds):
    return any(current_branch(cwd) in PROTECTED_BRANCHES for cwd in cwds)


def check_git_push(args, cwds):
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
        if target.removeprefix("refs/heads/") in PROTECTED_BRANCHES or (target == "HEAD" and on_protected_branch(cwds)):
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


def check_git(tokens, cwds):
    i = 1
    while i < len(tokens) and tokens[i].startswith("-"):
        if tokens[i] == "-C" and i + 1 < len(tokens):
            cwds = [Path(cwd) / tokens[i + 1] for cwd in cwds]
        i += 2 if tokens[i] in ("-C", "-c", "--git-dir", "--work-tree", "--namespace") else 1
    if i >= len(tokens):
        return
    sub, args = tokens[i], tokens[i + 1:]
    if sub == "push":
        check_git_push(args, cwds)
    elif sub == "config":
        if any(a == "-e" or is_option(a, "--edit", 4) or is_option(a, "--remove-section", 5) for a in args):
            deny("hooks", "édition ou suppression de sections de la configuration Git interdite.")
    elif sub in ("commit", "merge", "cherry-pick", "revert", "am"):
        if sub == "commit":
            check_git_commit(args)
        if on_protected_branch(cwds):
            deny("main-commit", f"`git {sub}` sur main interdit : travailler sur une branche dédiée.")


def check_gh(tokens):
    rest = tokens[1:]
    if "pr" in rest:  # subcommand of `gh pr`, options (-R owner/repo, --repo=...) may stand before it
        skip = False
        for word in rest[rest.index("pr") + 1:]:
            if skip or word.startswith("-"):
                skip = word in ("-R", "--repo")
                continue
            if word == "merge":
                deny("merge", "fusion de PR interdite aux agents : la fusion appartient au porteur.")
            break
    if "api" in rest and re.search(r"/merges?\b|auto_merge|mergePullRequest|AutoMerge|mergeBranch", " ".join(rest)):
        deny("merge", "fusion via l'API GitHub interdite aux agents.")


def check_segment(words, targets, cwds):
    """Every `git`/`gh` word is analysed wherever it stands (after sudo, then, do, xargs, -exec...)."""
    text = " ".join(words).lower()
    if "hookspath" in text and "git" in text \
            and not re.fullmatch(r"git config (--local )?--get(-all)? core\.hookspath", text):
        deny("hooks", "modification de core.hooksPath interdite (utiliser `make bootstrap`).")
    for i, word in enumerate(words):
        program = os.path.basename(word)
        if program == "git":
            check_git(words[i:], cwds)
        elif program == "gh":
            check_gh(words[i:])
        elif program in SHELLS:
            for j in range(i + 1, len(words) - 1):
                if re.fullmatch(r"-[A-Za-z]*c", words[j]):
                    check_command(words[j + 1], cwds)
        elif program == "eval":
            check_command(" ".join(words[i + 1:]), cwds)
        in_command_position = i == 0 or os.path.basename(words[i - 1]) in COMMAND_PREFIXES \
            or re.fullmatch(r"[A-Za-z_]\w*=.*", words[i - 1])
        # In-place editing: `sed -i`, `-ie`, `-i.bak`, `--in-place`; `perl -i`, `-pi`, `-i.bak` (but not `-Ilib`).
        in_place = any(
            (program == "sed" and re.match(r"-[A-Za-z]*i|--in-place", arg))
            or (program == "perl" and re.fullmatch(r"-[A-Za-z0-9]*i(\..*)?", arg))
            for arg in words[i + 1:])
        if in_command_position and (program in MODIFIERS or in_place):
            targets = targets + modified_paths(program, words[i + 1:])
        for part in word.split("="):
            if secret_file(os.path.basename(part)):
                deny("secret-path", f"{os.path.basename(part)} contient des secrets : aucun accès par un agent.")
    if any(protected_path(target, cwds) for target in targets):
        deny("harness", "écriture, suppression ou changement de droits d'un contrôle du harnais (harness/, .git/, "
                        ".claude/settings*.json) par le shell interdit : passer par l'outil d'édition, soumis à "
                        "l'accord du porteur.")


def check_command(command, cwds):
    """`cwds`: directories the command may run from. A `cd` only adds one (a subshell or a failed cd leaves the
    shell where it was), so every rule is evaluated against all of them and the strictest answer wins."""
    global analyses
    analyses += 1
    if analyses > MAX_ANALYSES or command.count("$(") + command.count("`") > MAX_ANALYSES:
        deny("complex", "commande trop complexe pour être analysée : la simplifier, ou passer un long texte "
                        "par un heredoc entre apostrophes (<<'EOF').")
    for body in substitutions(command):
        check_command(body, cwds)
    for words, targets in parse(command):
        check_segment(words, targets, cwds)
        destination = [word for word in words[1:] if not word.startswith("-")]
        if words[:1] == ["cd"] and destination:
            cwds = cwds + [Path(cwds[-1]) / destination[0]]


def check_bash(command, cwd):
    low = command.lower()
    if os.environ.get(ALLOW_BANK_ENV) != "1":
        for host in BANK_API_HOSTS:
            if host in low:
                deny("bank", f"accès à {host} = accès bancaire réel, interdit sans accord explicite du porteur "
                             f"(qui lance alors Claude Code avec {ALLOW_BANK_ENV}=1).")
    if mentions_real_data(command):
        deny("real-data", f"{REAL_DATA}/ est réservé aux données bancaires réelles : aucun accès par un agent.")
    if re.search(r"\.git/(config|hooks)\b", low):
        deny("hooks", "accès direct à la configuration ou aux hooks de .git interdit (utiliser `git config --get`).")
    if re.search(r"\bartisan\b", low) and re.search(r"\b(migrate|db:)", low) \
            and re.search(r"--force\b|production", low):
        deny("db", "commande artisan de base de données forcée ou visant la production : réservée au porteur.")
    for match in re.finditer(r"\bdropdb\b|\bdrop\s+database\b|\bpg_restore\b", low):
        target = re.split(r"[;|&\n#]", low[match.end():])[0]  # rest of the same command, comments excluded
        if match.group(0) == "pg_restore" and not re.search(r"--clean|\s-c\b", target):
            continue
        if not re.search(r"\w_test\b", target):
            deny("db", "suppression ou écrasement d'une base PostgreSQL autorisé uniquement si son nom finit par _test.")
    check_command(without_data_heredocs(command), [cwd])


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
