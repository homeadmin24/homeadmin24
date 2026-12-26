<?php

declare(strict_types=1);

namespace App\Tests\Accounting;

use App\Accounting\Backfill\LegacyBackfillOperationFingerprint;
use PHPUnit\Framework\TestCase;

final class LegacyBackfillOperationFingerprintTest extends TestCase
{
    public function testHashIsStableAcrossObjectKeyOrderAndExcludesItsOwnField(): void
    {
        $first = ['source_sha256' => str_repeat('a', 64), 'entry' => ['amount_minor_units' => -1200, 'category' => 'maintenance'], 'operation_sha256' => str_repeat('b', 64)];
        $second = ['entry' => ['category' => 'maintenance', 'amount_minor_units' => -1200], 'operation_sha256' => str_repeat('c', 64), 'source_sha256' => str_repeat('a', 64)];

        self::assertSame(LegacyBackfillOperationFingerprint::hash($first), LegacyBackfillOperationFingerprint::hash($second));
    }

    public function testChangingAnApprovedFieldChangesTheFingerprint(): void
    {
        $operation = ['source_sha256' => str_repeat('a', 64), 'amount_minor_units' => -1200, 'category' => 'maintenance'];
        $changed = [...$operation, 'category' => 'utilities'];

        self::assertNotSame(LegacyBackfillOperationFingerprint::hash($operation), LegacyBackfillOperationFingerprint::hash($changed));
    }
}
