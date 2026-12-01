<?php

namespace App\Enums;

/**
 * How a line of a statement compares with the register before it is imported (docs/FINANCE.md R-15).
 * Only a bank reference makes a duplicate certain; everything else is shown and can be overruled.
 */
enum RowMatch: string
{
    case Invalid = 'invalid';       // its date or its amount could not be read
    case Certain = 'certain';       // same bank reference as a line already imported
    case Deleted = 'deleted';       // corresponds to a line imported earlier and removed since
    case Probable = 'probable';     // one transaction of the register corresponds
    case Ambiguous = 'ambiguous';   // several transactions may correspond: the user decides
    case New = 'new';

    public function label(): string
    {
        return match ($this) {
            self::Invalid => 'Ligne invalide',
            self::Certain => 'Doublon certain',
            self::Deleted => 'Supprimée précédemment',
            self::Probable => 'Déjà présente (probable)',
            self::Ambiguous => 'À trancher',
            self::New => 'Nouvelle',
        };
    }
}
