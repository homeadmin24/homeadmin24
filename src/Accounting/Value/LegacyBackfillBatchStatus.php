<?php

declare(strict_types=1);

namespace App\Accounting\Value;

enum LegacyBackfillBatchStatus: string
{
    case Running = 'running';
    case Completed = 'completed';
    case Interrupted = 'interrupted';
}
