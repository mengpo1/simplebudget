<?php

namespace App\Enums;

/**
 * What the import did, or will do, with a line of the statement: the five results that the report
 * and the history of the imports count apart (AD-031).
 */
enum RowOutcome: string
{
    case Created = 'created';       // a new transaction
    case Matched = 'matched';       // tied to a transaction that existed, left as it was
    case Duplicate = 'duplicate';   // already imported under the same bank reference
    case Skipped = 'skipped';       // left out by choice
    case Invalid = 'invalid';       // unreadable

    public function label(): string
    {
        return match ($this) {
            self::Created => 'Créée',
            self::Matched => 'Rapprochée',
            self::Duplicate => 'Doublon certain',
            self::Skipped => 'Ignorée',
            self::Invalid => 'Invalide',
        };
    }
}
