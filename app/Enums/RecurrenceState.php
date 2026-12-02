<?php

namespace App\Enums;

/**
 * Where a recurring expense stands (docs/FINANCE.md R-22): found and waiting for a person to
 * decide, followed, refused — so that it is not proposed again —, or no longer followed.
 */
enum RecurrenceState: string
{
    case Proposed = 'proposed';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';
    case Stopped = 'stopped';
}
