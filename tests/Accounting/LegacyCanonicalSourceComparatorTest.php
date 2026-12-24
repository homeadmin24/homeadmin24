<?php

declare(strict_types=1);

namespace App\Tests\Accounting;

use App\Accounting\Comparison\LegacyCanonicalSourceComparator;
use App\Accounting\Value\LegacyWegSource;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\Weg;
use PHPUnit\Framework\TestCase;

final class LegacyCanonicalSourceComparatorTest extends TestCase
{
    public function testReadOnlyComparisonSeparatesSourceDriftFromMissingAndWrongPeriodMappings(): void
    {
        $weg = $this->weg(1);
        $period = $this->period(11, $weg);
        $nextPeriod = $this->period(12, $weg);
        $otherWeg = $this->weg(2);
        $otherPeriod = $this->period(21, $otherWeg);
        $hash = str_repeat('a', 64);
        $changedHash = str_repeat('b', 64);

        $preview = [
            'weg_id' => 1,
            'period_id' => 11,
            'rows' => [
                $this->row('invoice', 1, $hash),
                $this->row('payment', 2, $hash),
                $this->row('payment', 3, $hash),
                $this->row('payment', 4, $hash),
                $this->row('payment', 5, $hash),
                ['decision' => 'rejected', 'source_type' => 'payment', 'source_id' => 6, 'source_sha256' => $hash],
                ['decision' => 'accepted', 'source_type' => 'document', 'source_id' => 7, 'source_sha256' => $hash],
            ],
        ];
        $mappings = [
            $this->mapping(LegacyWegSource::Rechnung, 1, $hash, $weg, $period),
            $this->mapping(LegacyWegSource::Zahlung, 2, $changedHash, $weg, $period),
            $this->mapping(LegacyWegSource::Zahlung, 4, $hash, $weg, $nextPeriod),
            $this->mapping(LegacyWegSource::Zahlung, 5, $hash, $otherWeg, $otherPeriod),
        ];

        self::assertSame([
            'checked' => 5,
            'matched' => 1,
            'differences' => [
                ['source_type' => 'payment', 'source_id' => 2, 'code' => 'source_changed'],
                ['source_type' => 'payment', 'source_id' => 3, 'code' => 'not_backfilled'],
                ['source_type' => 'payment', 'source_id' => 4, 'code' => 'period_mismatch'],
                ['source_type' => 'payment', 'source_id' => 5, 'code' => 'tenant_mismatch'],
            ],
        ], (new LegacyCanonicalSourceComparator())->compare($period, $preview, $mappings));
    }

    public function testCrossTenantPreviewIsRejectedBeforeComparison(): void
    {
        $period = $this->period(11, $this->weg(1));

        $this->expectException(\InvalidArgumentException::class);
        (new LegacyCanonicalSourceComparator())->compare($period, ['weg_id' => 2, 'period_id' => 11, 'rows' => []], []);
    }

    private function weg(int $id): Weg
    {
        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn($id);

        return $weg;
    }

    private function period(int $id, Weg $weg): AccountingPeriod
    {
        $period = $this->createMock(AccountingPeriod::class);
        $period->method('getId')->willReturn($id);
        $period->method('getWeg')->willReturn($weg);

        return $period;
    }

    private function mapping(LegacyWegSource $type, int $sourceId, string $hash, Weg $weg, AccountingPeriod $period): LegacySourceMapping
    {
        $entry = $this->createMock(AccountingEntry::class);
        $entry->method('getWeg')->willReturn($weg);
        $entry->method('getPeriod')->willReturn($period);
        $mapping = $this->createMock(LegacySourceMapping::class);
        $mapping->method('getSourceType')->willReturn($type);
        $mapping->method('getSourceId')->willReturn($sourceId);
        $mapping->method('getSourceVersion')->willReturn($hash);
        $mapping->method('getWeg')->willReturn($weg);
        $mapping->method('getEntry')->willReturn($entry);

        return $mapping;
    }

    /** @return array{decision: string, source_type: string, source_id: int, source_sha256: string} */
    private function row(string $type, int $id, string $hash): array
    {
        return ['decision' => 'accepted', 'source_type' => $type, 'source_id' => $id, 'source_sha256' => $hash];
    }
}
