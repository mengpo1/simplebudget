<?php

namespace App\Enums;

/**
 * What an asset that is no bank account is (DF-018): the class it is counted in when the wealth of
 * a perimeter is worked out (App\Wealth\NetWorth). A bank account, current or savings, is never one
 * of them: it is in the wealth already, by its balance.
 */
enum AssetType: string
{
    case Investment = 'investment';
    case LifeInsurance = 'life_insurance';
    case Securities = 'securities';
    case RealEstate = 'real_estate';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Investment => 'Placement financier',
            self::LifeInsurance => 'Assurance-vie',
            self::Securities => 'Portefeuille de titres',
            self::RealEstate => 'Immobilier',
            self::Other => 'Autre',
        };
    }
}
