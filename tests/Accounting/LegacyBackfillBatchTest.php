<?php

declare(strict_types=1);

namespace App\Tests\Accounting;

use App\Accounting\Value\LegacyBackfillBatchStatus;
use App\Accounting\Value\LegacyBackfillItemStatus;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\LegacyBackfillBatch;
use App\Entity\Accounting\LegacyBackfillBatchItem;
use App\Entity\User;
use App\Entity\Weg;
use PHPUnit\Framework\TestCase;

final class LegacyBackfillBatchTest extends TestCase
{
    public function testInterruptedBatchResumesAndCompletionIsIdempotent(): void
    {
        $weg = $this->weg(7);
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        $actor = $this->createMock(User::class);
        $batch = new LegacyBackfillBatch($weg, $period, str_repeat('a', 64), str_repeat('b', 64), $actor, new \DateTimeImmutable('2025-01-01'));
        $item = new LegacyBackfillBatchItem($batch, 'invoice', 11, str_repeat('c', 64), str_repeat('d', 64), new \DateTimeImmutable('2025-01-01'));

        $batch->interrupt(new \DateTimeImmutable('2025-01-02'));
        self::assertSame(LegacyBackfillBatchStatus::Interrupted, $batch->getStatus());
        $batch->resume(new \DateTimeImmutable('2025-01-03'));
        $item->apply('AccountingEntry', 29, new \DateTimeImmutable('2025-01-03'));
        $batch->finish(new \DateTimeImmutable('2025-01-04'));
        $batch->finish(new \DateTimeImmutable('2025-01-05'));

        self::assertSame(LegacyBackfillBatchStatus::Completed, $batch->getStatus());
        self::assertSame(LegacyBackfillItemStatus::Applied, $item->getStatus());
        self::assertSame('AccountingEntry', $item->getTargetEntity());
        self::assertSame(29, $item->getTargetId());
        self::assertSame(1, $item->getAttempts());
        self::assertSame('2025-01-04', $batch->getUpdatedAt()->format('Y-m-d'), 'A repeated completion must be idempotent.');
    }

    public function testItemRejectionStoresOnlySafeCodeAndCannotBeAppliedAfterward(): void
    {
        $weg = $this->weg(7);
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        $batch = new LegacyBackfillBatch($weg, $period, str_repeat('a', 64), str_repeat('b', 64), $this->createMock(User::class), new \DateTimeImmutable());
        $item = new LegacyBackfillBatchItem($batch, 'payment', 12, str_repeat('c', 64), str_repeat('d', 64), new \DateTimeImmutable());
        $item->reject('source_changed', new \DateTimeImmutable());

        self::assertSame(LegacyBackfillItemStatus::Rejected, $item->getStatus());
        self::assertSame('source_changed', $item->getReasonCode());
        $this->expectException(\DomainException::class);
        $item->apply('AccountingEntry', 30, new \DateTimeImmutable());
    }

    private function weg(int $id): Weg
    {
        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn($id);

        return $weg;
    }
}
