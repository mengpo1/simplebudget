<?php

namespace App\Enums;

/**
 * What an alert is about (docs/FINANCE.md R-26). Each is a proposal to check, never a certainty.
 */
enum AlertType: string
{
    case Recurrence = 'recurrence';
    case Subscription = 'subscription';
    case PriceIncrease = 'price_increase';
    case UnusualPayment = 'unusual_payment';
    case CategoryIncrease = 'category_increase';

    public function label(): string
    {
        return match ($this) {
            self::Recurrence => 'Nouvelle récurrence détectée',
            self::Subscription => 'Abonnement potentiel',
            self::PriceIncrease => 'Hausse de tarif potentielle',
            self::UnusualPayment => 'Dépense inhabituelle',
            self::CategoryIncrease => 'Hausse inhabituelle d’une catégorie',
        };
    }
}
