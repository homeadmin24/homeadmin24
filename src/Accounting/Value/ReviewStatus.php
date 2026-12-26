<?php

declare(strict_types=1);

namespace App\Accounting\Value;

enum ReviewStatus: string
{
    public function isAuthoritative(): bool
    {
        return self::Confirmed === $this;
    }
    case Proposed = 'proposed';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';
    case Superseded = 'superseded';
}
