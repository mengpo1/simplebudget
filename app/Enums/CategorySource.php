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
    /** Chosen for this line alone; never teaches the rules. */
    case ManualIsolated = 'manual_isolated';
    /** Automatic: the manual choices made for lines of the same label all name this category. */
    case Learned = 'learned';
    /** Automatic: named by the local dictionary. */
    case Dictionary = 'dictionary';

    public function isManual(): bool
    {
        return $this === self::Manual || $this === self::ManualIsolated;
    }

    public function label(): string
    {
        return match ($this) {
            self::Manual, self::ManualIsolated => 'choisie',
            self::Learned => 'auto, d’après vos choix',
            self::Dictionary => 'auto, dictionnaire',
        };
    }
}
