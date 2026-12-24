<?php

declare(strict_types=1);

namespace App\Tests\Accounting;

use App\Accounting\Backfill\LegacyBackfillPreviewPlanner;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Weg;
use PHPUnit\Framework\TestCase;

final class LegacyBackfillPreviewPlannerTest extends TestCase
{
    public function testPreviewIsDeterministicAndReportsSafeDecisionsAndSums(): void
    {
        $weg = $this->weg(7);
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        $this->setId($period, 90);
        self::assertSame(90, $period->getId());
        self::assertSame(7, $weg->getId());
        $planner = new LegacyBackfillPreviewPlanner();
        $mapping = str_repeat('a', 64);
        $sources = [
            $this->source('invoice', 31, 7, '60.00', '2025-03-20'),
            $this->source('payment', 41, 7, '-100.00', '2024-12-31', assignedYear: 2025),
            $this->source('payment', 42, 7, '-20.00', '2025-12-30'),
            $this->source('payment', 43, 7, '-30.00', '2025-12-31'),
            $this->source('payment', 48, 7, '-1.00', '2025-04-01', bankTransactionId: 99),
            $this->source('payment', 49, 7, '-2.00', '2025-04-02', bankTransactionAmbiguous: true),
            $this->source('payment', 44, 7, '-5.00', '2025-05-01', simulation: true),
            $this->source('payment', 45, null, '-12.00', '2025-05-01'),
            $this->source('payment', 46, 7, '-13.00', '2025-05-02', relatedWegId: 8),
            $this->source('payment', 47, 7, '-14.00', '2025-06-01', assignedYear: 2026),
            $this->source('document', 51, 7, null, null, fileAvailable: false),
            $this->source('document', 52, 7, null, null, relatedWegId: 8),
            $this->source('document', 53, null, null, null, relatedWegId: 7),
        ];

        $plan = $planner->build($weg, $period, $mapping, $sources);
        $again = $planner->build($weg, $period, $mapping, $sources);
        $byKey = [];
        foreach ($plan['rows'] as $row) {
            $byKey[$row['source_type'] . ':' . $row['source_id']] = $row;
        }

        self::assertSame($again['plan_sha256'], $plan['plan_sha256']);
        self::assertSame('dry_run', $plan['mode']);
        self::assertSame(5, $plan['summary']['accepted']);
        self::assertSame(7, $plan['summary']['rejected']);
        self::assertSame(1, $plan['summary']['excluded']);
        self::assertSame(6_000, $plan['summary']['invoice_amount_minor_units']);
        self::assertSame(-15_100, $plan['summary']['payment_amount_minor_units']);
        self::assertSame('period_mismatch', $byKey['payment:47']['reason']);
        self::assertSame('simulation_excluded', $byKey['payment:44']['reason']);
        self::assertSame('explicit_weg_assignment_required', $byKey['payment:45']['reason']);
        self::assertSame('related_weg_mismatch', $byKey['payment:46']['reason']);
        self::assertSame('missing_file', $byKey['document:51']['reason']);
        self::assertSame('related_weg_mismatch', $byKey['document:52']['reason']);
        self::assertSame('explicit_weg_assignment_required', $byKey['document:53']['reason']);
        self::assertSame(-10_000, $byKey['payment:41']['amount_minor_units'], 'Explicit foreign-year assignment is honored without changing source sign.');
        self::assertSame('AccountingEntry+LegacySourceMapping', $byKey['payment:41']['target_type']);
        self::assertNull($byKey['payment:41']['settlement_candidate_id'], 'An unlinked legacy payment does not create a bank transaction.');
        self::assertSame('AccountingEntry+SettlementAllocation', $byKey['payment:48']['target_type']);
        self::assertSame(99, $byKey['payment:48']['settlement_candidate_id']);
        self::assertSame('ambiguous_bank_transaction_link', $byKey['payment:49']['reason']);
        self::assertSame('invoice:31:' . str_repeat('b', 32), $byKey['invoice:31']['target_key']);
        self::assertArrayNotHasKey('invoice_outstanding', $byKey['invoice:31']);
    }

    public function testMismatchedPeriodAndMalformedSourceDataAreRejected(): void
    {
        $weg = $this->weg(7);
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        $this->setId($period, 90);
        $planner = new LegacyBackfillPreviewPlanner();
        $sources = [
            $this->source('payment', 1, 7, 'not-money', '2025-03-01'),
            $this->source('payment', 2, 7, '-2.00', '2025-02-30'),
            $this->source('invoice', 3, 7, null, '2025-03-01'),
        ];

        $plan = $planner->build($weg, $period, str_repeat('a', 64), $sources);

        $reasons = [];
        foreach ($plan['rows'] as $row) {
            $reasons[$row['source_id']] = $row['reason'];
        }
        self::assertSame('invalid_canonical_amount', $reasons[1]);
        self::assertSame('invalid_booking_date', $reasons[2]);
        self::assertSame('missing_amount', $reasons[3]);
    }

    public function testPlanRequiresPersistedMatchingTenantAndPeriod(): void
    {
        $weg = $this->weg(7);
        $other = $this->weg(8);
        $period = new AccountingPeriod($other, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));

        $this->expectException(\InvalidArgumentException::class);
        (new LegacyBackfillPreviewPlanner())->build($weg, $period, str_repeat('a', 64), []);
    }

    /** @return array{source_type: 'invoice'|'payment'|'document', source_id: int, source_hash: string, amount: string|null, booking_date: string|null, explicit_weg_id: int|null, related_weg_id: int|null, assigned_year: int|null, simulation: bool, file_available: bool, bank_transaction_id: int|null, bank_transaction_ambiguous: bool} */
    private function source(string $type, int $id, ?int $wegId, ?string $amount, ?string $date, ?int $relatedWegId = null, ?int $assignedYear = null, bool $simulation = false, bool $fileAvailable = true, ?int $bankTransactionId = null, bool $bankTransactionAmbiguous = false): array
    {
        return ['source_type' => $type, 'source_id' => $id, 'source_hash' => str_repeat('b', 64), 'amount' => $amount, 'booking_date' => $date, 'explicit_weg_id' => $wegId, 'related_weg_id' => $relatedWegId, 'assigned_year' => $assignedYear, 'simulation' => $simulation, 'file_available' => $fileAvailable, 'bank_transaction_id' => $bankTransactionId, 'bank_transaction_ambiguous' => $bankTransactionAmbiguous];
    }

    private function weg(int $id): Weg
    {
        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn($id);

        return $weg;
    }

    private function setId(object $entity, int $id): void
    {
        (new \ReflectionProperty($entity, 'id'))->setValue($entity, $id);
    }
}
