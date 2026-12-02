<?php

namespace App\Enums;

/**
 * Where the category of a line came from (docs/FINANCE.md R-18). A manual choice is never replaced
 * by an automatic one.
 */
enum CategorySource: string
{
    /** Chosen by a person. */
    case Manual = 'manual';
    /** Automatic: the manual choices made for lines of the same label all name this category. */
    case Learned = 'learned';
    /** Automatic: named by the local dictionary. */
    case Dictionary = 'dictionary';

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'choisie',
            self::Learned => 'auto, d’après vos choix',
            self::Dictionary => 'auto, dictionnaire',
        };
    }
}
