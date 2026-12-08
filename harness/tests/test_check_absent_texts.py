"""check_absent_texts.py refuses an absence assertion whose text exists nowhere, and honours the waiver."""
from helpers import RepoTestCase, script

VIEW = r"""<h1>Capital restant dû</h1>
{{-- Ancien libellé en commentaire Blade --}}
<p>Aucun constat n'est saisi pour ce crédit.</p>
<p>Motif de l&#039;ajustement</p>
<p>L’import est terminé</p>
<p>Dire "bonjour"</p>
<p>Valeur retenue, sur {{ $count }} crédit(s)</p>
<p><strong>Ce qui change</strong> : la personne choisie</p>
<p>Une phrase écrite
   sur deux lignes</p>
<span class="hint">
    @if ($kept['origin'] === 'observed')
        constaté le {{ $since }}@if (! $kept['incoherent']) : {{ Money::format($kept['base']) }} constatés @endif
    @endif
</span>
<p>{{ $ok ? 'Rapproché' : "Écart d'arrondi" }}</p>
<h2>Transmettre « {{ $account->name }} »</h2>
<td>{{ Str::ucfirst($period->label()) }} : période incomplète.</td>
<th>{{ $label }}</th>
"""

APP = r"""<?php
// Libellé en commentaire PHP
return [
    'other' => 'Autres actifs',
    'cash' => 'Retraits d\'espèces',
    'said' => "Dit \"oui\" à l'import",
    'archived' => "Le compte {$name} est archivé",
    'heredoc' => <<<TEXT
        Texte d'un bloc
        TEXT,
];
"""

# Each absence assertion carries the verdict expected for its line after `// `; ` | ` separates what belongs
# to the file under test (a waiver comment) from the verdict.
TEST = r"""<?php
class PageTest
{
    private const HIDDEN = 'Capital restant dû';
    private const GONE = 'Constante disparue';

    public function test_page(): void
    {
        $account = Account::create(['name' => 'Livret secret']);
        $this->pay('PRLV SEPA SALLE ZEN');
        $page->assertDontSee('Capital restant dû'); // L exact
        $page->assertDontSee('Aucun constat n\'est saisi pour ce crédit.', false); // L exact
        $page->assertDontSee('Aucun constat n\'est saisi pour ce crédit.'); // X introuvable
        $page->assertDontSee("Motif de l'ajustement"); // L exact
        $page->assertDontSee("Motif de l'ajustement", false); // X introuvable
        $page->assertDontSee('L’import est terminé'); // L exact
        $page->assertDontSee("L'import est terminé", false); // X introuvable
        $page->assertDontSee('Dire "bonjour"', false); // L exact
        $page->assertDontSeeHtml('<p>Dire "bonjour"</p>'); // L exact
        $page->assertDontSee('Dire "bonjour"'); // X introuvable
        $page->assertDontSee('Valeur retenue, sur 1 crédit(s)'); // L gabarit
        $page->assertDontSee('Valeur retenue, sur un seul crédit(s)'); // X introuvable
        $page->assertDontSee('Ce qui change : la personne'); // X introuvable
        $page->assertDontSeeText('Ce qui change : la personne'); // L exact
        $page->assertDontSee('Une phrase écrite sur deux lignes'); // X introuvable
        $page->assertDontSee('constaté le 15/06/2026 : 1 000,00 € constatés'); // L gabarit
        $page->assertDontSee("Écart d'arrondi"); // L exact
        $page->assertDontSee('Retraits d\'espèces'); // L exact
        $page->assertDontSee('Dit "oui" à l\'import'); // L exact
        $page->assertDontSee("Texte d'un bloc"); // L exact
        $page->assertDontSee('Le compte Livret secret est archivé'); // L gabarit
        $page->assertDontSee('Le compte Inconnu est archivé'); // X introuvable
        $page->assertDontSee('Transmettre « Livret secret »'); // L gabarit
        $page->assertDontSee('<th>Autres actifs</th>', false); // L gabarit
        $page->assertDontSee('Livret secret'); // D donnée des tests
        $page->assertDontSee('Salle Zen'); // D donnée des tests
        $page->assertDontSee('Livret sec'); // X introuvable
        $page->assertDontSee('1 234,56'); // D aucun mot (montant, date, signe)
        $page->assertDontSee($account->name); // V aucun texte littéral
        $page->assertDontSee($this->euros('12,00')); // V aucun texte littéral
        $page->assertDontSee(self::HIDDEN); // L exact
        $page->assertDontSee(self::GONE); // X introuvable
        $page->assertDontSee('Ancien libellé en commentaire Blade'); // X introuvable
        $page->assertDontSee('Libellé en commentaire PHP'); // X introuvable
        $page->assertDontSee('Libellé renommé'); // X introuvable
        $page->assertDontSee('Rapproché : '.$this->euros('1,00')); // L gabarit
        $page->assertDontSee('Solde disparu : '.$this->euros('1,00')); // X introuvable
        $page->assertDontSee("Écart d'arrondi de {$amount}"); // L gabarit
        $page->assertSee('Mars 2026 : 12,00')->assertDontSee('Mars 2026 :'); // P cité par une autre assertion
        $page->assertSee('Février 2026 : 1,00')->assertDontSee('Février 2026 : période incomplète.'); // L gabarit
        $page->assertDontSee('Avril 2026 : période incomplète.'); // X introuvable
        $page->assertDontSee(['Capital restant dû']); // L exact
        $page->assertDontSee(['Libellé parti du tableau']); // X introuvable
        foreach (['Autres actifs'] as $text) {
            $page->assertDontSee($text); // L exact
        }
        foreach (['Texte parti de la boucle'] as $never) {
            $page->assertDontSee($never); // X introuvable
        }
        $gone = 'Texte parti de la variable';
        $page->assertDontSee($gone); // X introuvable
        $secrets = ['Livret secret'];
        foreach ([...$secrets, ...$others] as $secret) {
            $page->assertDontSee($secret); // D donnée des tests + V aucun texte littéral
        }
        // $page->assertDontSee('Assertion en commentaire');
        $page->assertDontSee('doit à'); // harness:absent-on-purpose a split is never shown as a debt | X dérogation : a split is never shown as a debt
        $page->assertDontSee('Capital restant dû'); // harness:absent-on-purpose nothing to waive here | L exact
        $page->assertDontSee('Marqueur sans raison'); // harness:absent-on-purpose | X introuvable
    }
}
"""

CLEAN_VIEW = "<h1>Solde du compte</h1>\n<p>{{ $account->name }}</p>\n"
CLEAN_TEST = r"""<?php
class PrivacyTest
{
    public function test_a_private_account_is_hidden(): void
    {
        Account::create(['name' => 'Livret secret']);
        $page->assertDontSee('Solde du compte')->assertDontSee('Livret secret');
    }
}
"""
FOLDERS = ("resources/views", "app", "lang", "routes", "config", "tests/Feature", "database/factories", "database/seeders")


class CheckAbsentTextsTest(RepoTestCase):
    def project(self, files):
        root = self.make_dir()
        for folder in FOLDERS:
            (root / folder).mkdir(parents=True)
        for name, content in files.items():
            (root / name).write_text(content, encoding="utf-8")
        return root

    def check(self, root, *args):
        return script("check_absent_texts.py", *args, cwd=root)

    def clean(self, view=CLEAN_VIEW, test=CLEAN_TEST):
        return self.project({"resources/views/page.blade.php": view, "tests/Feature/PrivacyTest.php": test})

    def test_every_text_gets_the_expected_verdict(self):
        lines = TEST.split("\n")
        root = self.project({
            "resources/views/page.blade.php": VIEW, "app/Labels.php": APP, "lang/fr.json": '{"Welcome": "Bienvenue :name"}',
            "tests/Feature/PageTest.php": "\n".join(line.split(" | ")[0] for line in lines),
        })
        expected = {n: line.split("// ", 1)[1].split(" | ")[-1].strip() for n, line in enumerate(lines, 1)
                    if "assertDontSee" in line and "// " in line and not line.strip().startswith("//")}
        result = self.check(root, "--dump")
        found = {}
        for line in result.stdout.splitlines():
            cls, reason, place, _method, _source, _text = line.split("\t")
            found.setdefault(int(place.rsplit(":", 1)[1]), []).append(f"{cls} {reason}")
        self.assertEqual({n: " + ".join(verdicts) for n, verdicts in found.items()}, expected)
        self.assertEqual(result.returncode, 1)

        # Every text found nowhere is reported with its place, except the one a reasoned waiver covers;
        # the waiver that waives nothing is refused, and a marker without a reason waives nothing.
        unfound = [n for n, verdict in expected.items() if verdict == "X introuvable"]
        self.assertEqual(len(unfound), 19)
        for n in unfound:
            self.assertIn(f"ÉCHEC tests/Feature/PageTest.php:{n}: assertDontSee", result.stderr)
        waived, unused, bare = (next(n for n, line in enumerate(lines, 1) if marker in line)
                                for marker in ("never shown as a debt", "nothing to waive here", "Marqueur sans raison"))
        self.assertNotIn(f"PageTest.php:{waived}:", result.stderr)
        self.assertIn(f"ÉCHEC tests/Feature/PageTest.php:{unused}: dérogation sans objet", result.stderr)
        self.assertIn(f"ÉCHEC tests/Feature/PageTest.php:{bare}: assertDontSee « Marqueur sans raison »", result.stderr)
        self.assertEqual(result.stderr.count("ÉCHEC"), len(unfound) + 1)

    def test_texts_that_the_application_displays_or_the_tests_create_pass(self):
        result = self.check(self.clean())
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("check_absent_texts: OK (2 textes affirmés absents : 1 dans les sources, 1 données des tests", result.stdout)
        self.assertEqual(result.stderr, "")

    def test_a_label_renamed_in_the_view_alone_fails(self):
        result = self.check(self.clean(view=CLEAN_VIEW.replace("Solde du compte", "Solde courant")))
        self.assertEqual(result.returncode, 1)
        self.assertIn("ÉCHEC tests/Feature/PrivacyTest.php:7: assertDontSee « Solde du compte »", result.stderr)
        self.assertIn("l'assertion ne peut plus échouer", result.stderr)
        self.assertNotIn("Livret secret", result.stderr)

    def test_a_datum_that_the_test_no_longer_creates_fails(self):
        result = self.check(self.clean(test=CLEAN_TEST.replace("['name' => 'Livret secret']", "['name' => 'Livret A']")))
        self.assertEqual(result.returncode, 1)
        self.assertIn("ÉCHEC tests/Feature/PrivacyTest.php:7: assertDontSee « Livret secret »", result.stderr)

    def test_a_reasoned_waiver_covers_its_line_only(self):
        renamed = CLEAN_VIEW.replace("Solde du compte", "Solde courant")
        waived = CLEAN_TEST.replace("'Livret secret');", "'Livret secret'); // harness:absent-on-purpose retired wording")
        result = self.check(self.clean(view=renamed, test=waived))
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("1 dérogation(s) motivée(s)", result.stdout)

        elsewhere = CLEAN_TEST.replace("Account::create(['name' => 'Livret secret']);",
                                       "Account::create(['name' => 'Livret secret']); // harness:absent-on-purpose retired wording")
        result = self.check(self.clean(view=renamed, test=elsewhere))
        self.assertEqual(result.returncode, 1)
        self.assertIn("PrivacyTest.php:7: assertDontSee « Solde du compte »", result.stderr)
        self.assertIn("PrivacyTest.php:6: dérogation sans objet", result.stderr)

    def test_a_waiver_covers_a_single_absent_text(self):
        # The waived wording shares its line with a privacy assertion: the day the private datum is renamed in
        # the test, that second assertion can no longer fail either, and the waiver must not cover it.
        renamed = CLEAN_VIEW.replace("Solde du compte", "Solde courant")
        waived = CLEAN_TEST.replace("'Livret secret');", "'Livret secret'); // harness:absent-on-purpose retired wording")
        both = waived.replace("['name' => 'Livret secret']", "['name' => 'Livret A']")
        result = self.check(self.clean(view=renamed, test=both))
        self.assertEqual(result.returncode, 1)
        self.assertIn("PrivacyTest.php:7: une dérogation ne couvre qu'un seul texte introuvable", result.stderr)

    def test_the_marker_in_a_string_waives_nothing(self):
        renamed = CLEAN_VIEW.replace("Solde du compte", "Solde courant")
        quoted = CLEAN_TEST.replace("'Livret secret');", "'Livret secret'); $note = 'harness:absent-on-purpose retired wording';")
        result = self.check(self.clean(view=renamed, test=quoted))
        self.assertEqual(result.returncode, 1)
        self.assertIn("PrivacyTest.php:7: assertDontSee « Solde du compte »", result.stderr)

    def test_a_waiver_without_object_or_without_reason_fails(self):
        unused = CLEAN_TEST.replace("'Livret secret');", "'Livret secret'); // harness:absent-on-purpose nothing is missing here")
        result = self.check(self.clean(test=unused))
        self.assertEqual(result.returncode, 1)
        self.assertIn("PrivacyTest.php:7: dérogation sans objet", result.stderr)

        renamed = CLEAN_VIEW.replace("Solde du compte", "Solde courant")
        bare = CLEAN_TEST.replace("'Livret secret');", "'Livret secret'); // harness:absent-on-purpose")
        result = self.check(self.clean(view=renamed, test=bare))
        self.assertEqual(result.returncode, 1)
        self.assertIn("PrivacyTest.php:7: assertDontSee « Solde du compte »", result.stderr)

    def test_usage_errors(self):
        self.assertEqual(self.check(self.clean(), "--unknown").returncode, 2)
        result = self.check(self.make_dir())
        self.assertEqual(result.returncode, 2)
        self.assertIn("à lancer depuis la racine du projet", result.stderr)
