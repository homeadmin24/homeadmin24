<?php

declare(strict_types=1);

namespace App\Accounting\Backfill;

use App\Entity\Accounting\LegacyBackfillBatchItem;
use App\Entity\User;

interface LegacyBackfillOperationApplier
{
    /** @param array<string, mixed> $approvedOperation */
    public function apply(LegacyBackfillBatchItem $item, array $approvedOperation, User $actor): LegacyBackfillApplyResult;
}
