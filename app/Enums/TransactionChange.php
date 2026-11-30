<?php

namespace App\Enums;

/**
 * What happened to a line, as kept in its history (App\Models\TransactionVersion).
 */
enum TransactionChange: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Deleted = 'deleted';
    case Restored = 'restored';

    public function label(): string
    {
        return match ($this) {
            self::Created => 'Création',
            self::Updated => 'Modification',
            self::Deleted => 'Suppression',
            self::Restored => 'Restauration',
        };
    }
}
