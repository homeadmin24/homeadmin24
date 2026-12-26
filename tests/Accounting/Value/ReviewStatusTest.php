<?php

declare(strict_types=1);

namespace App\Tests\Accounting\Value;

use App\Accounting\Value\LegacyPaymentAmount;
use App\Accounting\Value\ReviewStatus;
use PHPUnit\Framework\TestCase;

final class ReviewStatusTest extends TestCase
{
    public function testOnlyConfirmedIsAuthoritative(): void
    {
        foreach (ReviewStatus::cases() as $status) {
            $this->assertSame('confirmed' === $status->value, $status->isAuthoritative());
        }
        $this->expectException(\ValueError::class);
        ReviewStatus::from('ausstehend');
    }

    public function testExplicitLegacySignsKeepRefunds(): void
    {
        $this->assertSame('-100.00', LegacyPaymentAmount::bankMovement('-100.00')->toCanonical());
        $this->assertSame('100.00', LegacyPaymentAmount::costFromBankMovement('-100.00')->toCanonical());
        $this->assertSame('-20.00', LegacyPaymentAmount::costFromBankMovement('20.00')->toCanonical());
        $this->assertSame('0.00', LegacyPaymentAmount::costFromBankMovement('0.00')->toCanonical());
        $this->expectException(\InvalidArgumentException::class);
        LegacyPaymentAmount::costFromBankMovement(-100.0);
    }
}
