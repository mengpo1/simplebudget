<?php

namespace App\Enums;

/**
 * How a line counts for the person reading it (docs/FINANCE.md R-10, R-12).
 * The same line of a confirmed transfer is internal for one reader and funds received for another.
 */
enum TransactionNature: string
{
    case Income = 'income';
    case Expense = 'expense';
    case InternalTransfer = 'internal_transfer';
    case FundsIn = 'funds_in';
    case FundsOut = 'funds_out';
    case Adjustment = 'adjustment';
    case Nil = 'nil';

    public function label(): string
    {
        return match ($this) {
            self::Income => 'Revenu',
            self::Expense => 'Dépense',
            self::InternalTransfer => 'Virement interne',
            self::FundsIn => 'Entrée de fonds',
            self::FundsOut => 'Sortie de fonds',
            self::Adjustment => 'Ajustement',
            self::Nil => 'Montant nul',
        };
    }
}
