<?php

declare(strict_types=1);

namespace App\Accounting\Value;

enum AccountingPeriodStatus: string
{
    case Open = 'open';
    case Reconciliation = 'reconciliation';
    case Ready = 'ready';
    case Closed = 'closed';
}
