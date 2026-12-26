<?php

declare(strict_types=1);

namespace App\Accounting\Exception;

final class OverlappingAccountingPeriod extends \DomainException
{
    public function __construct()
    {
        parent::__construct('Accounting periods for the same WEG must not overlap.');
    }
}
