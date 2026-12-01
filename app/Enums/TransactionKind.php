<?php

namespace App\Enums;

/**
 * What a line of the register is, apart from any transfer it may belong to.
 */
enum TransactionKind: string
{
    case Ordinary = 'ordinary';

    /** A correction recorded on request to match an observed bank balance: neither income nor expense. */
    case Adjustment = 'adjustment';
}
