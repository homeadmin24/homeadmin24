<?php

declare(strict_types=1);

namespace App\Accounting\Value;

use App\Entity\Accounting\AccountingPeriod;

/** Readiness stays closed until period-wide entry completeness and evidence checks are implemented. */
final readonly class CanonicalAccountingPeriodReadiness implements AccountingPeriodReadiness
{
    public function blockers(AccountingPeriod $period): array
    {
        return ['Period-wide entry completeness and evidence validation are not implemented yet.'];
    }
}
