<?php

declare(strict_types=1);

namespace App\Accounting\Value;

enum SettlementAllocationStatus: string
{
    case Proposed = 'proposed';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';
    case Superseded = 'superseded';
}
