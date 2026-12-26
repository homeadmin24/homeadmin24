<?php

declare(strict_types=1);

namespace App\Accounting\Value;

interface AccountingPeriodReadiness
{
    /** @return list<string> Empty only when the period can be marked ready. */
    public function blockers(\App\Entity\Accounting\AccountingPeriod $period): array;
}
