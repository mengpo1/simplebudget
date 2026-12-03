<?php

namespace App\Enums;

/**
 * Why an entry stands in the keys of a household (AD-024, D2 and D4): a key a member defined, or
 * the closing of the key in force when a member arrived or left — an entry without any share,
 * written by nobody.
 */
enum SplitKeyReason: string
{
    case Defined = 'defined';
    case MemberJoined = 'member_joined';
    case MemberLeft = 'member_left';

    public function label(): string
    {
        return match ($this) {
            self::Defined => 'Clé définie',
            self::MemberJoined => 'Arrivée d’un membre',
            self::MemberLeft => 'Départ d’un membre',
        };
    }
}
