<?php

declare(strict_types=1);

namespace App\Accounting\Exception;

/** Carries a German message that is safe to show to the user. */
final class PeriodTakeoverConflict extends \DomainException
{
}
