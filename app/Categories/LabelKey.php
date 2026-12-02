<?php

namespace App\Categories;

use Illuminate\Support\Str;

/**
 * The key of a bank label: what is left of it once the payment method, the dates, the card and
 * reference numbers, the case and the accents are gone, so that two payments to the same merchant
 * give the same key (docs/FINANCE.md R-18).
 *
 * The prefixes removed are those of French bank labels. The patterns for BoursoBank and Fortuneo
 * are transposed from Actual Budget (packages/sync-server/src/app-gocardless/banks/
 * boursobank_bousfrppxxx.ts and fortuneo_ftnofrp1xxx.ts, commit cf7538085db35b860b7c5e16c996d6547c79da09),
 * MIT licence, © Actual Budget contributors — see THIRD_PARTY_NOTICES.md. Actual turns them into a
 * payee name; here they only make a key, and the label itself is kept as the bank gave it.
 */
final class LabelKey
{
    /** Words that say how the money moved, at the start of a label, in any number ("CB" is gone by then). */
    private const METHOD = '/^(?:CARTE|PAIEMENT(?: PAR CARTE| PSC)?|ACHAT|ANN CARTE|AVOIR'
        .'|PRLV(?: SEPA)?|PRELEVEMENT(?: SEPA)?|VIR(?:EMENT)?(?: SEPA| INST(?:ANTANE)?)?(?: RECU| EMIS)?(?: DE| VERS)?)(?: |$)/';

    /** Labels that are their own subject: what follows is a place or a file number. */
    private const WHOLE = ['RETRAIT DAB', 'ECH PRET'];

    /** The mark of a card, and words that only introduce a number. */
    private const NOISE = ['CB', 'REF', 'FACT', 'FACTURE', 'RUM', 'ICS', 'MANDAT', 'NUM'];

    public static function of(string $label): string
    {
        // Upper case, without accents; anything that is neither a letter nor a digit separates words.
        $words = preg_split('/[^A-Z0-9]+/', Str::upper(Str::ascii($label)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $plain = implode(' ', $words);
        foreach (self::WHOLE as $subject) {
            if (str_starts_with($plain.' ', $subject.' ')) {
                return $subject;
            }
        }

        // A word that holds a digit is a date, a card, a reference or a postcode: never a merchant.
        $kept = array_filter($words, fn (string $word) => ! preg_match('/\d/', $word) && ! in_array($word, self::NOISE, true));
        $key = implode(' ', $kept);
        do {
            $before = $key;
            $key = (string) preg_replace(self::METHOD, '', $key);
        } while ($key !== $before);

        // A label made of nothing else keeps what it had: a key is never empty for a label that is not.
        return Str::limit($key !== '' ? $key : $plain, 120, '');
    }
}
