<?php

declare(strict_types=1);

namespace App\Accounting\Value;

/**
 * Explicit sign boundary; never infers transaction type, WEG or review status.
 */
final class LegacyPaymentAmount
{
    public static function bankMovement(mixed $canonicalDecimal): Money
    {
        return Money::fromCanonical($canonicalDecimal);
    }

    public static function costFromBankMovement(mixed $canonicalDecimal): Money
    {
        return self::bankMovement($canonicalDecimal)->negated();
    }
}
