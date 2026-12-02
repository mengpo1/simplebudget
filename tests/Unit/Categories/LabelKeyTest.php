<?php

namespace Tests\Unit\Categories;

use App\Categories\Dictionary;
use App\Categories\LabelKey;
use App\Categories\Nomenclature;
use PHPUnit\Framework\TestCase;

/**
 * The key of a bank label and what the local dictionary makes of it (docs/FINANCE.md R-18).
 * Synthetic labels, shaped like those of French banks.
 */
class LabelKeyTest extends TestCase
{
    public function test_the_payment_method_dates_and_numbers_leave_the_merchant(): void
    {
        $keys = [
            // Card payments: the word, the date, the card.
            'CARTE 27/11/26 SUPERMARCHE EXEMPLE PARIS 11 CB*1234' => 'SUPERMARCHE EXEMPLE PARIS',
            'CARTE 03/06 Librairie Exemple' => 'LIBRAIRIE EXEMPLE',
            'PAIEMENT PAR CARTE 1203 LIBRAIRIE EXEMPLE' => 'LIBRAIRIE EXEMPLE',
            'PAIEMENT CB 1203 LYON LIBRAIRIE EXEMPLE' => 'LYON LIBRAIRIE EXEMPLE',
            'CB LIBRAIRIE EXEMPLE FACT 120326' => 'LIBRAIRIE EXEMPLE',
            // A refund of a card payment has the key of the payment.
            'AVOIR 12/03/26 LIBRAIRIE EXEMPLE CB*1234' => 'LIBRAIRIE EXEMPLE',
            'ANN CARTE LIBRAIRIE EXEMPLE' => 'LIBRAIRIE EXEMPLE',
            // Direct debits and transfers.
            'PRLV SEPA OPERATEUR EXEMPLE REF 0123456 MANDAT 77' => 'OPERATEUR EXEMPLE',
            'Prélèvement SEPA Opérateur Exemple' => 'OPERATEUR EXEMPLE',
            'VIR SEPA SALAIRE EXEMPLE SA' => 'SALAIRE EXEMPLE SA',
            'VIR INST M EXEMPLE' => 'M EXEMPLE',
            'VIREMENT RECU DE M EXEMPLE' => 'M EXEMPLE',
            // Case, accents and punctuation do not count.
            'Café   de la  Gare' => 'CAFE DE LA GARE',
            'cafe de la gare.' => 'CAFE DE LA GARE',
            // Labels that are their own subject: the place and the file number go.
            'RETRAIT DAB 12/03/26 PARIS REPUBLIQUE CB*1234' => 'RETRAIT DAB',
            'ECH PRET:0123456 045/240' => 'ECH PRET',
            // Nothing but a method or numbers: the label keeps what it had, a key is never empty for a label.
            'VIR SEPA' => 'VIR SEPA',
            '1234' => '1234',
            '' => '',
        ];
        foreach ($keys as $label => $key) {
            $this->assertSame($key, LabelKey::of((string) $label), (string) $label);
        }
        $this->assertLessThanOrEqual(120, strlen(LabelKey::of(str_repeat('LIBRAIRIE EXEMPLE ', 40))));
    }

    public function test_the_dictionary_names_one_entry_or_none(): void
    {
        $codes = [
            'CARREFOUR CITY PARIS' => 'food.groceries',
            'PARIS E LECLERC' => 'food.groceries',
            'FREE MOBILE' => 'subscriptions.telecom',
            'SALAIRE EXEMPLE SA' => 'work.salary',
            'RETRAIT DAB' => 'misc.cash',
            'DGFIP FINANCES PUBLIQUES' => 'taxes',
            // A longer group of words wins over a word it contains…
            'LOYER PERCU M EXEMPLE' => 'assets.rents',
            'FNAC SPECTACLES' => 'leisure.outings',
            // …two words of two entries name nothing…
            'PHARMACIE DU CINEMA' => null,
            // …and a word inside another word is not that word.
            'EDFORD' => null,
            'LIBRAIRIE EXEMPLE' => null,
            '' => null,
        ];
        foreach ($codes as $key => $code) {
            $this->assertSame($code, Dictionary::codeFor((string) $key), (string) $key);
        }
    }

    public function test_every_code_of_the_dictionary_is_an_entry_of_the_nomenclature(): void
    {
        $entries = array_column(Nomenclature::entries(), 0);
        $this->assertSame([], array_values(array_diff(Dictionary::codes(), $entries)));
        // Codes are unique, and every sub-category has its category before it.
        $this->assertSame($entries, array_values(array_unique($entries)));
        foreach (Nomenclature::entries() as $at => [$code, $parent]) {
            $this->assertTrue($parent === null || in_array($parent, array_slice($entries, 0, $at), true), $code);
        }
    }
}
