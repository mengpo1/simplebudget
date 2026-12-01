<?php

namespace App\Enums;

/**
 * Whether the lines of a category count as expenses or as income (docs/FINANCE.md R-17, R-19).
 */
enum CategoryKind: string
{
    case Expense = 'expense';
    case Income = 'income';

    public function label(): string
    {
        return match ($this) {
            self::Expense => 'Dépenses',
            self::Income => 'Revenus',
        };
    }
}
