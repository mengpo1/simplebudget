<?php

namespace App\Enums;

/**
 * What a person made of an alert: nothing yet, right, wrong, or simply seen.
 */
enum AlertState: string
{
    case Open = 'open';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';
    case Handled = 'handled';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'à traiter',
            self::Confirmed => 'confirmée',
            self::Rejected => 'rejetée',
            self::Handled => 'traitée',
        };
    }
}
