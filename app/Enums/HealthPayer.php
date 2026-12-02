<?php

namespace App\Enums;

/**
 * Who paid a health refund back (REQ-19): said by a person of a line received. Until then it is
 * only guessed from the label of the line, shown as a guess, and corrected in one choice.
 */
enum HealthPayer: string
{
    case HealthInsurance = 'health_insurance';
    case Mutual = 'mutual';
    case Other = 'other';

    /**
     * Words of a label key (App\Categories\LabelKey) that name a payer: a short list, kept here and
     * nowhere else. Not a rule engine: a label it does not know is another body. A word that also
     * names something else is left out on purpose ("MUTUEL" is a bank as well).
     *
     * @var array<string, list<string>>
     */
    private const WORDS = [
        'health_insurance' => ['CPAM', 'AMELI', 'ASSURANCE MALADIE', 'CNAM', 'MSA'],
        'mutual' => ['MUTUELLE', 'MGEN', 'HARMONIE'],
    ];

    public function label(): string
    {
        return match ($this) {
            self::HealthInsurance => 'Assurance maladie',
            self::Mutual => 'Mutuelle',
            self::Other => 'Autre organisme',
        };
    }

    /**
     * The payer the label of a line seems to name: whole words only, the compulsory scheme first.
     */
    public static function guess(string $labelKey): self
    {
        foreach (self::WORDS as $payer => $words) {
            foreach ($words as $word) {
                if (str_contains(' '.$labelKey.' ', ' '.$word.' ')) {
                    return self::from($payer);
                }
            }
        }

        return self::Other;
    }

    /**
     * Every word that names the health insurance or a mutual insurer: what guess() looks for.
     *
     * @return list<string>
     */
    public static function words(): array
    {
        return array_merge(...array_values(self::WORDS));
    }
}
