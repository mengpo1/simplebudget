#!/usr/bin/env python3
"""Validate the harness structure: files, agents, skills, settings, decision register.

Deterministic and independent from Claude Code (real loading is checked by `make claude-check`).
Exit 0 = OK, 1 = problems.
"""
import json
import os
import re
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
FILES = [
    "CLAUDE.md", "README.md", "LICENSE", "SECURITY.md", "THIRD_PARTY_NOTICES.md", "Makefile",
    ".claude/settings.json", ".github/workflows/ci.yml",
    *(f"docs/{name}.md" for name in
      ("REQUIREMENTS", "DECISIONS", "ARCHITECTURE", "FINANCE", "UPSTREAM", "SECURITY", "ROADMAP")),
]
AGENTS = ["orchestrator", "developer", "finance-reviewer", "qa-security-reviewer"]
REVIEWERS = {"finance-reviewer", "qa-security-reviewer"}
WRITE_TOOLS = {"Edit", "Write", "MultiEdit", "NotebookEdit"}
SKILLS = ["bootstrap", "upstream", "implement", "finance-check", "import-check", "review", "harness-check"]
SKILL_SECTIONS = ["Quand", "Prérequis", "Procédure", "Commandes", "Livrables", "Réussite", "Arrêt"]
DECISIONS = [f"DF-{n:03d}" for n in range(1, 35)] + ["DT-035", "DT-036"]
CLAUDE_MD_MAX_LINES, SKILL_MAX_LINES = 80, 60

problems = []


def problem(message):
    problems.append(message)


def frontmatter(path):
    text = path.read_text(encoding="utf-8")
    match = re.match(r"---\n(.*?)\n---\n", text, re.DOTALL)
    if not match:
        problem(f"{path.relative_to(ROOT)}: frontmatter YAML absent")
        return {}, text
    fields = dict(re.findall(r"^([A-Za-z-]+):\s*(.*)$", match.group(1), re.MULTILINE))
    return fields, text[match.end():]


def check_files():
    for name in FILES:
        if not (ROOT / name).is_file():
            problem(f"{name}: fichier manquant")
    claude_md = ROOT / "CLAUDE.md"
    if claude_md.is_file() and len(claude_md.read_text(encoding="utf-8").splitlines()) > CLAUDE_MD_MAX_LINES:
        problem(f"CLAUDE.md: plus de {CLAUDE_MD_MAX_LINES} lignes (doit rester court)")
    for path in [*(ROOT / "harness/hooks").glob("*"), *(ROOT / "harness/scripts").glob("*.py"),
                 *(ROOT / "harness/scripts").glob("*.sh")]:
        if not os.access(path, os.X_OK):
            problem(f"{path.relative_to(ROOT)}: non exécutable")


def check_agents():
    for name in AGENTS:
        path = ROOT / ".claude/agents" / f"{name}.md"
        if not path.is_file():
            problem(f"agent {name}: fichier manquant")
            continue
        fields, _ = frontmatter(path)
        if fields.get("name") != name:
            problem(f"agent {name}: champ name incohérent ({fields.get('name')!r})")
        if not fields.get("description"):
            problem(f"agent {name}: description manquante")
        if name in REVIEWERS:
            tools = {tool.strip() for tool in fields.get("tools", "").split(",") if tool.strip()}
            if not tools:
                problem(f"agent {name}: un agent de revue doit déclarer une liste `tools` restreinte")
            if tools & WRITE_TOOLS:
                problem(f"agent {name}: un agent de revue ne doit pas avoir {sorted(tools & WRITE_TOOLS)}")


def check_skills():
    for name in SKILLS:
        path = ROOT / ".claude/skills" / name / "SKILL.md"
        if not path.is_file():
            problem(f"skill {name}: SKILL.md manquant")
            continue
        fields, body = frontmatter(path)
        if fields.get("name") != name:
            problem(f"skill {name}: champ name incohérent ({fields.get('name')!r})")
        if not fields.get("description"):
            problem(f"skill {name}: description manquante")
        for section in SKILL_SECTIONS:
            if not re.search(rf"^## {section}", body, re.MULTILINE):
                problem(f"skill {name}: section « {section} » manquante")
        if len(path.read_text(encoding="utf-8").splitlines()) > SKILL_MAX_LINES:
            problem(f"skill {name}: plus de {SKILL_MAX_LINES} lignes (déplacer la procédure dans un script)")


def check_settings():
    path = ROOT / ".claude/settings.json"
    if not path.is_file():
        return
    try:
        settings = json.loads(path.read_text(encoding="utf-8"))
    except json.JSONDecodeError as error:
        problem(f".claude/settings.json: JSON invalide ({error})")
        return
    matchers = []
    for entry in settings.get("hooks", {}).get("PreToolUse", []):
        matchers.append(entry.get("matcher", ""))
        for hook in entry.get("hooks", []):
            command = hook.get("command", "")
            relative = re.search(r"CLAUDE_PROJECT_DIR\}?\"?/([\w./-]+)", command)
            if not relative or not os.access(ROOT / relative.group(1), os.X_OK):
                problem(f".claude/settings.json: commande de hook introuvable ou non exécutable : {command}")
    for tool in ("Bash", "Edit", "Write"):
        if not any(re.fullmatch(matcher, tool) for matcher in matchers if matcher):
            problem(f".claude/settings.json: aucun hook PreToolUse ne couvre l'outil {tool}")


def check_decisions():
    path = ROOT / "docs/DECISIONS.md"
    if not path.is_file():
        return
    text = path.read_text(encoding="utf-8")
    for decision in DECISIONS:
        count = len(re.findall(rf"^\| {decision} \|", text, re.MULTILINE))
        if count != 1:
            problem(f"docs/DECISIONS.md: {decision} présent {count} fois (attendu : 1)")


def check_git_hooks():
    if os.environ.get("CI"):
        return  # hooks are a local protection; CI runs the same controls through `make ci`
    configured = subprocess.run(["git", "-C", str(ROOT), "config", "core.hooksPath"],
                                capture_output=True, text=True).stdout.strip()
    if configured != "harness/hooks":
        problem("hooks Git non installés : lancer `make bootstrap`")


def main():
    for check in (check_files, check_agents, check_skills, check_settings, check_decisions, check_git_hooks):
        check()
    for message in problems:
        print(f"check_harness: {message}", file=sys.stderr)
    if problems:
        return 1
    print(f"check_harness: OK ({len(AGENTS)} agents, {len(SKILLS)} skills, {len(DECISIONS)} décisions)")
    return 0


if __name__ == "__main__":
    sys.exit(main())
