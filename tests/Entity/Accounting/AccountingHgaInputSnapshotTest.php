<?php

declare(strict_types=1);

namespace App\Tests\Entity\Accounting;

use App\Accounting\Value\ReviewStatus;
use App\Entity\Accounting\AccountingHgaInputSnapshot;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\User;
use App\Entity\Weg;
use PHPUnit\Framework\TestCase;

final class AccountingHgaInputSnapshotTest extends TestCase
{
    public function testHashIsIndependentOfMapOrderAndSnapshotDoesNotFollowMutableInputArrays(): void
    {
        [$period, $user] = $this->parents();
        $payload = ['tables' => ['advance' => [['id' => 1, 'amount' => '3420.00']]], 'accounting_payments' => []];
        $first = new AccountingHgaInputSnapshot($period, 'hga-input-v1', $payload, ['source' => ['b' => 2, 'a' => 1]], $user, new \DateTimeImmutable('2026-11-15'));
        $second = new AccountingHgaInputSnapshot($period, 'hga-input-v1', ['accounting_payments' => [], 'tables' => $payload['tables']], ['source' => ['a' => 1, 'b' => 2]], $user, new \DateTimeImmutable('2026-11-16'));
        self::assertSame($first->getSha256(), $second->getSha256());
        $payload['tables']['advance'][0]['amount'] = '0.00';
        self::assertSame('3420.00', $first->getPayload()['tables']['advance'][0]['amount']);
        $read = $first->getPayload();
        $read['tables']['advance'][0]['amount'] = '1.00';
        self::assertSame('3420.00', $first->getPayload()['tables']['advance'][0]['amount']);
        self::assertSame(ReviewStatus::Proposed, $first->getReviewStatus());
    }

    public function testSourceChangeAndListOrderChangeProduceDifferentVersions(): void
    {
        [$period, $user] = $this->parents();
        $at = new \DateTimeImmutable();
        $one = new AccountingHgaInputSnapshot($period, 'hga-input-v1', ['rows' => [1, 2]], ['source_sha256' => 'one'], $user, $at);
        $reordered = new AccountingHgaInputSnapshot($period, 'hga-input-v1', ['rows' => [2, 1]], ['source_sha256' => 'one'], $user, $at);
        $sourceChanged = new AccountingHgaInputSnapshot($period, 'hga-input-v1', ['rows' => [1, 2]], ['source_sha256' => 'two'], $user, $at);
        self::assertNotSame($one->getSha256(), $reordered->getSha256());
        self::assertNotSame($one->getSha256(), $sourceChanged->getSha256());
    }

    public function testUnsupportedObjectsCannotEnterSnapshot(): void
    {
        [$period, $user] = $this->parents();
        $this->expectException(\InvalidArgumentException::class);
        new AccountingHgaInputSnapshot($period, 'hga-input-v1', ['date' => new \DateTimeImmutable()], ['source' => 'synthetic'], $user, new \DateTimeImmutable());
    }

    public function testStoredPayloadTamperingIsDetected(): void
    {
        [$period, $user] = $this->parents();
        $snapshot = new AccountingHgaInputSnapshot($period, 'hga-input-v1', ['amount' => '3420.00'], ['source' => 'synthetic'], $user, new \DateTimeImmutable());
        $snapshot->assertIntegrity();
        (new \ReflectionProperty($snapshot, 'payloadJson'))->setValue($snapshot, '{"amount":"0.00"}');
        $this->expectException(\DomainException::class);
        $snapshot->assertIntegrity();
    }

    public function testEmptyProvenanceIsRejected(): void
    {
        [$period, $user] = $this->parents();
        $this->expectException(\InvalidArgumentException::class);
        new AccountingHgaInputSnapshot($period, 'hga-input-v1', ['rows' => []], [], $user, new \DateTimeImmutable());
    }

    /** @return array{AccountingPeriod, User} */
    private function parents(): array
    {
        $weg = new Weg();
        (new \ReflectionProperty($weg, 'id'))->setValue($weg, 3);
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        (new \ReflectionProperty($period, 'id'))->setValue($period, 1);
        $user = new User();
        (new \ReflectionProperty($user, 'id'))->setValue($user, 2);

        return [$period, $user];
    }
}
