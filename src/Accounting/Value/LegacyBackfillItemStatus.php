<?php

declare(strict_types=1);

namespace App\Accounting\Value;

enum LegacyBackfillItemStatus: string
{
    case Pending = 'pending';
    case Applied = 'applied';
    case Rejected = 'rejected';
}
