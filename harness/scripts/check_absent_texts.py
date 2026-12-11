#!/usr/bin/env python3
"""Detect absence assertions that can no longer fail: the text they look for exists nowhere any more.

Usage: check_absent_texts.py [--dump]      (run from the root of the project; nothing is written or executed)
  --dump   one line per text (class, reason, place, method, argument, text) instead of the summary

A negative test (`assertDontSee('Livret secret')`) proves something only while the text could be displayed.
When a label is renamed in a view, the assertion that says it is absent keeps passing — for ever, whatever the
page shows. This control reads every `assertDontSee`, `assertDontSeeText` and `assertDontSeeHtml` of
tests/**/*.php; an array argument gives one text per element, a variable is followed to its last assignment or
`foreach` in the same method. Each text falls in one class:
  L  it is in what the application displays: resources/views, app, lang, routes, config
       exact    as the assertion compares it (through e() unless `false` or ...Html), in the static text of a
                view or in a PHP string literal of the sources
       gabarit  made of the fixed parts of one source, in order, with a plausible value wherever the source
                computes one: `sur {{ $n }} crédit(s)` covers `sur 1 crédit(s)`
  D  not there, but in the tests outside any assertion, the factories, the seeders or the statement fixtures
     (a datum the test creates) — or it carries no word at all (amount, date, sign)
  P  in none of those, but cited by another assertion that is not an absence one: a computed text, proven
     displayable by a test that passes
  V  no literal text to check (call, property, variable that cannot be followed)
  X  found nowhere: the assertion can no longer fail
An argument that mixes literals and computed values ('Label '.$amount) is judged on each literal fragment that
carries a word; the worst verdict is kept.
Exit 0 = no X, 1 = at least one X or a waiver without object, 2 = usage error.
Waiver, per line: a comment `harness:absent-on-purpose <reason>` on the line of the assertion, for a wording
that must never appear and exists nowhere on purpose. A waiver on a line without any X is itself a failure,
and so is a waived line that carries more than one X: a waiver covers a single text.
Limits: a safety net, never a proof of privacy. L only says the text exists somewhere in the sources, not on
the page under test; D and P do not say the datum or the other assertion belongs to the same test; V is not
checked at all; other ways of asserting an absence (assertStringNotContainsString, project helpers) are not
read; PHP is read as text, without running it.
"""
import bisect
import html
import json
import re
import sys
from pathlib import Path

DISPLAY_DIRS = ("resources/views", "app", "lang", "routes", "config")
DATA_DIRS = ("database/factories", "database/seeders")     # with tests/: where the data of the tests come from
ABSENT = ("assertDontSee", "assertDontSeeText", "assertDontSeeHtml")
RAW = {"assertDontSeeHtml"}    # compared without e()
WAIVER = re.compile(r"harness:absent-on-purpose[ \t]+(\S.*?)\s*(?:\*/\s*)?$", re.MULTILINE)   # same line, with a reason
CALL = re.compile(r"(?:->|::)\s*(assert\w+)\s*\(")
ABSENCE = re.compile(r"Dont|Not|Missing|Nowhere|Nothing")   # any assertion that something is absent, by its name
DYN = "\x00"                        # stands for a value only known when the page is rendered
STR, STR_MORE = "\x01", "\x02"      # mask of a string literal in masked code: STR STR_MORE*
LITERAL = STR + STR_MORE + "*"
ESCAPES = {"n": "\n", "t": "\t", "r": "\r", "v": "\v", "e": "\x1b", "f": "\f", "\\": "\\", "$": "$", '"': '"'}
NUMERIC_ESCAPE = re.compile(r"u\{([0-9A-Fa-f]+)\}|x([0-9A-Fa-f]{1,2})|([0-7]{1,3})")
SIMPLE_VARIABLE = re.compile(r"\$[A-Za-z_]\w*(?:\[[^\]]*\]|->[A-Za-z_]\w*)?")
HEREDOC = re.compile(r"<<<[ \t]*(['\"]?)([A-Za-z_]\w*)\1\r?\n")
WORD = re.compile(r"[^\W\d_]{3,}")  # three letters in a row: what tells a wording from an amount or a date
MIN_FIXED = 4                       # shortest fixed part that can anchor a text next to a computed value
RANK = "LDPX"
LABELS = {"L": "dans les sources", "D": "données des tests", "P": "cités par une autre assertion",
          "V": "non vérifiables statiquement"}


# --- PHP read as text: string literals, comments, brackets -------------------------------------------

def decode_double(body):
    """Value of a double-quoted or heredoc body; what is interpolated becomes DYN."""
    out, i = [], 0
    while i < len(body):
        char, after = body[i], body[i + 1:i + 2]
        if char == "\\" and after in ESCAPES:
            out.append(ESCAPES[after])
            i += 2
        elif char == "\\" and NUMERIC_ESCAPE.match(body, i + 1):
            code = NUMERIC_ESCAPE.match(body, i + 1)
            out.append(chr(int(code.group(1) or code.group(2) or code.group(3), 8 if code.group(3) else 16)))
            i = code.end()
        elif char == "$" and SIMPLE_VARIABLE.match(body, i):
            out.append(DYN)
            i = SIMPLE_VARIABLE.match(body, i).end()
        elif (char == "{" and after == "$") or (char == "$" and after == "{"):
            i = closing(body, i + (char == "$")) + 1
            out.append(DYN)
        else:
            out.append(char)
            i += 1
    return "".join(out)


def scan_php(src):
    """(masked, strings): `masked` is `src` with every string literal replaced by STR STR_MORE* and every
    comment by spaces, offsets unchanged; `strings` gives the value of the literal that starts at an offset."""
    masked, strings, i, size = [], {}, 0, len(src)
    while i < size:
        char, two = src[i], src[i:i + 2]
        value = None
        if two == "//" or (char == "#" and two != "#["):
            end = src.find("\n", i)
            end = size if end < 0 else end
        elif two == "/*":
            end = src.find("*/", i + 2)
            end = size if end < 0 else end + 2
        elif char == "'":
            end = i + 1
            while end < size and src[end] != "'":
                end += 2 if src[end] == "\\" else 1
            end = min(end + 1, size)
            value = re.sub(r"\\([\\'])", r"\1", src[i + 1:end - 1])
        elif char == '"':
            end = i + 1
            while end < size and src[end] != '"':
                if src[end] == "{" and src[end + 1:end + 2] == "$":   # "{$a["key"]}": the quotes are code
                    end = closing(src, end)
                end += 2 if src[end:end + 1] == "\\" else 1
            end = min(end + 1, size)
            value = decode_double(src[i + 1:end - 1])
        elif two == "<<" and HEREDOC.match(src, i):
            opening = HEREDOC.match(src, i)
            last = re.compile(r"^([ \t]*)" + opening.group(2) + r"\b", re.MULTILINE).search(src, opening.end())
            end = last.end() if last else size
            body = src[opening.end():max(opening.end(), last.start() - 1)] if last else src[opening.end():]
            body = re.sub(r"(?m)^" + (last.group(1) if last else ""), "", body)    # closing marker's indentation
            value = body if opening.group(1) == "'" else decode_double(body)
        else:
            masked.append(char)
            i += 1
            continue
        if value is None:
            masked.append(re.sub(r"[^\n]", " ", src[i:end]))
        else:
            strings[i] = value
            masked.append(STR + STR_MORE * (end - i - 1))
        i = end
    return "".join(masked), strings


def closing(code, opening, quotes=""):
    """Offset of the bracket that closes code[opening]; `quotes`: string delimiters to skip in unmasked code."""
    depth, i = 0, opening
    while i < len(code):
        char = code[i]
        if char in quotes:
            i += 1
            while i < len(code) and code[i] != char:
                i += 2 if code[i] == "\\" else 1
        depth += (char in "([{") - (char in ")]}")
        if depth == 0:
            return i
        i += 1
    return len(code)


def split_top(masked, start, end, separator, first_only=False):
    """Spans of masked[start:end] between the `separator`s that are outside any bracket."""
    spans, depth, begin = [], 0, start
    for i in range(start, end):
        depth += (masked[i] in "([{") - (masked[i] in ")]}")
        if masked[i] == separator and depth == 0 and not (separator == "." and "..." in masked[max(i - 2, start):i + 3]):
            spans.append((begin, i))
            begin = i + 1
            if first_only:
                return spans
    return spans + [(begin, end)]


def trimmed(masked, start, end):
    while start < end and masked[start].isspace():
        start += 1
    while end > start and masked[end - 1].isspace():
        end -= 1
    return start, end


# --- Tests: the absence assertions and the texts they look for ---------------------------------------

class TestFile:
    def __init__(self, src):
        self.src = src
        self.masked, self.strings = scan_php(src)
        self.constants = {found.group(1): found.span(2) for found in re.finditer(
            r"\bconst\s+(?:\w+\s+)?([A-Z_][A-Z0-9_]*)\s*=\s*(" + LITERAL + r")\s*;", self.masked)}
        self.feeding = []    # spans of the expressions that variables bring to an absence assertion

    def texts(self, start, end, at, depth=0):
        """The texts the expression masked[start:end] stands for at offset `at`: one list of parts for each,
        a part being ("lit", text) or ("dyn", source code)."""
        masked = self.masked
        start, end = trimmed(masked, start, end)
        if masked.startswith("...", start):     # [...$others]
            return self.texts(start + 3, end, at, depth)
        if masked.startswith("[", start) and closing(masked, start) == end - 1:
            found = []
            for a, b in split_top(masked, start + 1, end - 1, ","):
                arrow = masked.find("=>", a, b)
                a, b = trimmed(masked, a if arrow < 0 else arrow + 2, b)
                found += self.texts(a, b, at, depth) if a < b else []
            return found
        variable = re.fullmatch(r"\$(\w+)", masked[start:end])
        held = self.held_by(variable.group(1), at) if variable and depth < 4 else None
        if held:
            self.feeding.append(held)
            return self.texts(*held, held[0], depth + 1)
        parts = []
        for a, b in (trimmed(masked, *span) for span in split_top(masked, start, end, ".")):
            constant = re.fullmatch(r"(?:self|static)::([A-Z_][A-Z0-9_]*)", masked[a:b])
            if a in self.strings and re.fullmatch(LITERAL, masked[a:b]):
                for n, piece in enumerate(self.strings[a].split(DYN)):    # "text {$value}" is a concatenation too
                    parts += [("dyn", "{$…}")] * (n > 0) + [("lit", piece)] * (piece != "")
            elif constant and constant.group(1) in self.constants:
                held = self.constants[constant.group(1)]
                self.feeding.append((held[0] + 1, held[1]))
                parts.append(("lit", self.strings[held[0]]))
            else:
                parts.append(("dyn", self.src[a:b]))
        return [parts]

    def held_by(self, name, at):
        """Span of the expression the variable holds at offset `at`: its last `$name = …;` or
        `foreach (… as $name)` before `at` in the same method. None if there is none."""
        method = max((found.start() for found in re.finditer(r"\bfunction\s+\w+\s*\(", self.masked[:at])), default=0)
        last = None
        for last in re.finditer(r"\$%s\s*=(?![=>])|\bas\s+(?:\$\w+\s*=>\s*)?\$%s\s*\)" % (name, name),
                                self.masked[method:at]):
            pass
        if last is None:
            return None
        if last.group(0).startswith("$"):
            start = method + last.end()
            return start, split_top(self.masked, start, len(self.masked), ";", first_only=True)[0][1]
        loop = self.masked.rfind("foreach", method, method + last.start())
        return (self.masked.index("(", loop) + 1, method + last.start()) if loop >= 0 else None


class Assertion:
    def __init__(self, place, method, source, parts, escaped):
        self.place, self.method, self.source = place, method, source
        self.parts, self.escaped = parts, escaped
        self.cls = self.reason = None

    @property
    def text(self):
        return "".join(text if kind == "lit" else "…" for kind, text in self.parts)

    @property
    def fragments(self):
        """What can be checked: the whole text if it is literal, else its literal fragments that carry a word."""
        if all(kind == "lit" for kind, _ in self.parts):
            return ["".join(text for _, text in self.parts)]
        return [text for kind, text in self.parts if kind == "lit" and WORD.search(text)]


def read_tests(root):
    """(absence assertions, literals that are data of the tests, literals that other assertions cite,
    {place: reason} of the lines that carry a waiver)."""
    assertions, data, cited, waivers = [], [], [], {}
    for path, name in sorted((path, path.relative_to(root).as_posix()) for folder in ("tests", *DATA_DIRS)
                             for path in (root / folder).rglob("*") if path.is_file()):
        src = path.read_text(encoding="utf-8", errors="replace")
        if path.suffix != ".php":
            data.append(src)    # statement fixtures: whatever they hold is data of the tests
            continue
        file = TestFile(src)
        masked = file.masked
        newlines = [found.start() for found in re.finditer("\n", src)]
        if name.startswith("tests/"):
            # A waiver is a comment (masked by spaces): the same words in a string literal waive nothing.
            waivers.update({f"{name}:{bisect.bisect_left(newlines, found.start()) + 1}": found.group(1)
                            for found in WAIVER.finditer(src) if masked[found.start()] == " "})
        spans = []      # (from, to, asserts an absence) for the arguments of every assertion
        for call in CALL.finditer(masked):
            method, opening = call.group(1), call.end() - 1
            spans.append((opening, closing(masked, opening), bool(ABSENCE.search(method))))
            if method not in ABSENT or not name.startswith("tests/"):
                continue
            arguments = split_top(masked, opening + 1, spans[-1][1], ",")
            second = masked[slice(*trimmed(masked, *arguments[1]))] if len(arguments) > 1 else ""
            place = f"{name}:{bisect.bisect_left(newlines, call.start()) + 1}"
            source = " ".join(src[slice(*trimmed(masked, *arguments[0]))].split())
            for parts in file.texts(*arguments[0], call.start()):
                assertions.append(Assertion(place, method, source, parts,
                                            method not in RAW and second.lower() != "false"))
        spans += [(a - 2, b, True) for a, b in file.feeding]
        for offset, value in file.strings.items():
            inside = [absence for a, b, absence in spans if a < offset < b]
            if not any(inside):     # what an absence assertion looks for proves nothing about itself
                (cited if inside else data).append(value)
    return assertions, data, cited, waivers


# --- Sources: what the application can display ---------------------------------------------------------

def e(text):
    """Laravel's e(): htmlspecialchars() with ENT_QUOTES."""
    for raw, entity in (("&", "&amp;"), ("<", "&lt;"), (">", "&gt;"), ('"', "&quot;"), ("'", "&#039;")):
        text = text.replace(raw, entity)
    return text


def blade(src):
    """(static text of a view with DYN in place of each computed part, string literals of those parts)."""
    src = re.sub(r"\{\{--.*?--\}\}", "", src, flags=re.DOTALL)
    opener = re.compile(r"\{\{|\{!!|<\?php|(?<![\w@])@([A-Za-z]+)")
    closers = {"{{": "}}", "{!!": "!!}", "<?php": "?>"}
    static, literals, i = [], [], 0
    while True:
        found = opener.search(src, i)
        if not found:
            return "".join(static) + src[i:], literals
        static.append(src[i:found.start()] + DYN)
        code_from = found.end()
        argument = re.compile(r"[ \t]*\(").match(src, code_from)
        if found.group(0) in closers or (found.group(1) == "php" and not argument):
            end = closers.get(found.group(0), "@endphp")
            code_to = src.find(end, code_from)
            code_to = len(src) if code_to < 0 else code_to
            i = code_to + len(end)
        elif argument:      # @if (…), @foreach (…), @include('…', […])
            code_from, code_to = argument.end(), closing(src, argument.end() - 1, quotes="'\"")
            i = code_to + 1
        else:               # @else, @endif, @csrf
            i = code_to = code_from
        literals += scan_php(src[code_from:code_to])[1].values()


def read_sources(root):
    """(streams, stripped): the streams of text each source can send to a page, DYN wherever something is
    computed in between; `stripped`: the static text of the views without its tags, as ...Text reads a page."""
    streams, stripped = [], []
    for folder in DISPLAY_DIRS:
        for path in sorted(path for path in (root / folder).rglob("*") if path.is_file()):
            src = path.read_text(encoding="utf-8", errors="replace")
            if path.name.endswith(".blade.php"):
                static, literals = blade(src)
                streams.append(static)
                stripped.append(re.sub(r"<[^<>]*>", "", static))
            elif path.suffix == ".php":
                literals = list(scan_php(src)[1].values())
            elif path.suffix == ".json":
                literals, todo = [], [json.loads(src)]
                while todo:
                    item = todo.pop()
                    todo += [*item.keys(), *item.values()] if isinstance(item, dict) else item if isinstance(item, list) else []
                    if isinstance(item, str):
                        literals.append(re.sub(r":\w+", DYN, item))    # :placeholder of a translation line
            else:
                literals = [src]
            streams.append(DYN + DYN.join(e(text) for text in literals) + DYN)    # as {{ }} prints them
            streams.append(DYN + DYN.join(literals) + DYN)            # as {!! !!}, a file or an e-mail carries them
    return streams, stripped


# --- Comparison ------------------------------------------------------------------------------------------

def loose(text):
    """For data only: the same text whatever the entities, the apostrophes, the white space and the case."""
    text = html.unescape(text).replace("\N{RIGHT SINGLE QUOTATION MARK}", "'")
    return re.sub(r"\s+", " ", text).casefold()    # \s: no-break and thin spaces included


def holds(haystack, piece):
    """True if `piece` is in `haystack` and neither starts nor ends in the middle of a word there."""
    at = haystack.find(piece) if piece else -1
    while at >= 0:
        if not (haystack[at - 1:at].isalnum() and piece[0].isalnum()) \
                and not (haystack[at + len(piece):at + len(piece) + 1].isalnum() and piece[-1].isalnum()):
            return True
        at = haystack.find(piece, at + 1)
    return False


class Sources:
    def __init__(self, streams):
        self.whole = (DYN * 2).join(streams)
        self.segments = [stream.split(DYN) for stream in streams]
        # fixed parts that a computed value precedes, by their first characters; that one follows, by their last
        self.after_value, self.before_value = {}, {}
        for s, segments in enumerate(self.segments):
            for n, segment in enumerate(segments):
                if n > 0:
                    self.after_value.setdefault(segment[:MIN_FIXED], []).append((s, n))
                if n < len(segments) - 1:
                    self.before_value.setdefault(segment[-MIN_FIXED:], []).append((s, n))

    def around_values(self, text, is_value):
        """True if `text` is fixed parts of one source, in order, with values wherever the source computes one."""
        for cut in range(MIN_FIXED, len(text) + 1):             # [end of a fixed part][value]…
            for s, n in self.before_value.get(text[cut - MIN_FIXED:cut], ()):
                if self.segments[s][n].endswith(text[:cut]) and WORD.search(text[:cut]) \
                        and self.goes_on(text[cut:], s, n + 1, True, False, is_value):
                    return True
        for cut in range(1, len(text) - MIN_FIXED + 1):         # [value][fixed part]…
            starts = self.after_value.get(text[cut:cut + MIN_FIXED], ())
            if starts and is_value(text[:cut]) and any(self.goes_on(text[cut:], s, n, False, True, is_value)
                                                       for s, n in starts):
                return True
        return False

    def goes_on(self, rest, s, n, worded, anchored, is_value):
        """`rest` continues with the fixed parts n, n+1… of source s, a value before each unless `anchored`;
        `worded`: a fixed part that carries a word has been matched (values alone do not make a wording)."""
        segments = self.segments[s]
        while rest and n < len(segments):
            segment = segments[n]
            at = (0 if rest.startswith(segment) else -1) if anchored else rest.find(segment) if segment.strip() else -1
            if at < 0 and anchored:         # the text ends inside this fixed part
                return segment.startswith(rest) and (worded or bool(WORD.search(rest)))
            if at < 0 and segment.strip():  # … or with a value and the start of this fixed part, or with a value
                size = next((k for k in range(min(len(segment), len(rest)), MIN_FIXED - 1, -1)
                             if rest.endswith(segment[:k])), 0)
                worded = worded or bool(size and WORD.search(segment[:size]))
                return worded and is_value(rest[:len(rest) - size])
            if at >= 0:
                if not is_value(rest[:at]):
                    return False
                worded, rest = worded or bool(WORD.search(segment)), rest[at + len(segment):]
            n, anchored = n + 1, False
        return worded and is_value(rest)


def verdict(text, escaped, sources, data, cited):
    """(class, reason) of one literal text."""
    compared = e(text) if escaped else text

    def is_value(piece):
        piece = re.sub(r"^\W+|\W+$", "", loose(piece))
        return not WORD.search(piece) or holds(data, piece) or holds(cited, piece)

    if compared in sources.whole:
        return "L", "exact"
    if holds(data, loose(text).strip()):
        return "D", "donnée des tests"
    if not WORD.search(text):
        return "D", "aucun mot (montant, date, signe)"
    if sources.around_values(compared, is_value):
        return "L", "gabarit"
    if holds(cited, loose(text).strip()):
        return "P", "cité par une autre assertion"
    return "X", "introuvable"


def main(argv):
    root = Path.cwd()
    if [argument for argument in argv if argument != "--dump"]:
        print(__doc__, file=sys.stderr)
        return 2
    missing = [folder for folder in ("tests", *DISPLAY_DIRS) if not (root / folder).is_dir()]
    if missing:
        print(f"check_absent_texts: dossier(s) introuvable(s) dans {root} : {', '.join(missing)} "
              "(à lancer depuis la racine du projet)", file=sys.stderr)
        return 2
    assertions, data, cited, waivers = read_tests(root)
    streams, stripped = read_sources(root)
    sources = {False: Sources(streams), True: Sources(streams + stripped)}     # True: for assertDontSeeText
    data, cited = DYN.join(loose(text) for text in data), DYN.join(loose(text) for text in cited)
    for assertion in assertions:
        verdicts = [verdict(text, assertion.escaped, sources[assertion.method.endswith("Text")], data, cited)
                    for text in assertion.fragments]
        assertion.cls, assertion.reason = max(verdicts, key=lambda v: RANK.index(v[0])) if verdicts \
            else ("V", "aucun texte littéral")
        if assertion.cls == "X" and assertion.place in waivers:
            assertion.reason = "dérogation : " + waivers[assertion.place]
    failures = [a for a in assertions if a.cls == "X" and a.place not in waivers]
    unused = sorted(set(waivers) - {a.place for a in assertions if a.cls == "X"})
    # One waiver, one text: a second text gone missing on a waived line is a finding of its own.
    crowded = sorted(place for place in waivers if sum(a.cls == "X" and a.place == place for a in assertions) > 1)
    if "--dump" in argv:
        for a in assertions:
            print("\t".join((a.cls, a.reason, a.place, a.method, a.source, a.text)))
    for a in failures:
        print(f"check_absent_texts: ÉCHEC {a.place}: {a.method} « {a.text} » — ce texte n'existe ni dans ce que "
              "l'application affiche ni dans les données des tests : l'assertion ne peut plus échouer", file=sys.stderr)
    for place in unused:    # a waiver that waives nothing is refused: it would hide the next real finding
        print(f"check_absent_texts: ÉCHEC {place}: dérogation sans objet (aucun texte introuvable sur cette ligne)",
              file=sys.stderr)
    for place in crowded:
        print(f"check_absent_texts: ÉCHEC {place}: une dérogation ne couvre qu'un seul texte introuvable, et cette "
              "ligne en porte plusieurs : l'un d'eux a peut-être cessé d'exister sans qu'on le veuille",
              file=sys.stderr)
    if failures or unused or crowded:
        print("check_absent_texts: corriger l'assertion pour qu'elle cherche le texte réellement affiché, ou, pour "
              "une formulation qui ne doit jamais exister, la motiver sur sa ligne par un commentaire "
              "`harness:absent-on-purpose <raison>`", file=sys.stderr)
        return 1
    if "--dump" not in argv:
        counts = ", ".join(f"{sum(a.cls == cls for a in assertions)} {label}" for cls, label in LABELS.items())
        print(f"check_absent_texts: OK ({len(assertions)} textes affirmés absents : {counts} ; "
              f"{len(waivers)} dérogation(s) motivée(s))")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
