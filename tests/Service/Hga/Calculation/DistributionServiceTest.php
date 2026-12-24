<?php

declare(strict_types=1);

namespace App\Tests\Service\Hga\Calculation;

use App\Entity\Weg;
use App\Entity\WegEinheit;
use App\Repository\WegEinheitRepository;
use App\Service\Hga\Calculation\DistributionService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DistributionServiceTest extends TestCase
{
    private DistributionService $service;
    private WegEinheitRepository|MockObject $mockWegEinheitRepository;

    protected function setUp(): void
    {
        $this->mockWegEinheitRepository = $this->createMock(WegEinheitRepository::class);
        $connection = $this->createMock(Connection::class);
        $result = $this->createMock(Result::class);
        $result->method('fetchOne')->willReturn(false);
        $connection->method('executeQuery')->willReturn($result);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $this->service = new DistributionService($this->mockWegEinheitRepository, $entityManager);
    }

    /**
     * @dataProvider distributionKeyProvider
     */
    public function testCalculateOwnerShare(
        float $totalAmount,
        string $distributionKey,
        float $mea,
        float $expectedShare,
    ): void {
        $einheit = $this->createMock(WegEinheit::class);
        $weg = $this->createMock(Weg::class);

        // Mock unit count for equal distribution
        if ('03*' === $distributionKey) {
            $this->mockWegEinheitRepository->expects($this->once())
                ->method('count')
                ->with(['weg' => $weg])
                ->willReturn(4);
        }

        $result = $this->service->calculateOwnerShare($totalAmount, $distributionKey, $mea, $einheit, $weg);

        $this->assertEquals($expectedShare, $result, "Failed for distribution key {$distributionKey}");
    }

    /**
     * @return array<string, array<string|float>>
     */
    public function distributionKeyProvider(): array
    {
        return [
            // [totalAmount, distributionKey, mea, expectedShare]
            'MEA distribution 05*' => [1000.0, '05*', 0.29, 290.0],
            'Equal distribution 03*' => [1000.0, '03*', 0.29, 250.0], // 1000/4 units
            'Hebeanlage distribution 06*' => [1000.0, '06*', 0.29, 0.0], // Currently returns 0.0
            'Fixed distribution 04*' => [1000.0, '04*', 0.29, 1000.0], // Fixed amount
            'External heating 01*' => [1000.0, '01*', 0.29, 0.0], // Currently returns 0.0
            'Missing configured share 02*' => [1000.0, '02*', 0.29, 0.0],
        ];
    }

    public function testValidateInputsWithValidData(): void
    {
        $einheit = $this->createMock(WegEinheit::class);
        $weg = $this->createMock(Weg::class);

        // This should not throw an exception for valid inputs
        $result = $this->service->calculateOwnerShare(1000.0, '05*', 0.29, $einheit, $weg);

        $this->assertEquals(290.0, $result);
    }

    public function testCalculateOwnerShareWithUnsupportedKey(): void
    {
        $einheit = $this->createMock(WegEinheit::class);
        $weg = $this->createMock(Weg::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Distribution key must be in format 0X* where X is 1-6');

        $this->service->calculateOwnerShare(1000.0, '99*', 0.29, $einheit, $weg);
    }

    /**
     * @dataProvider configuredShareProvider
     */
    public function testConfiguredCustomShares(string|false $share, float $expected): void
    {
        $unit = $this->createMock(WegEinheit::class);
        $unit->method('getId')->willReturn(42);
        $result = $this->createMock(Result::class);
        $result->expects($this->once())->method('fetchOne')->willReturn($share);
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('executeQuery')
            ->with($this->stringContains('umlageschluessel_einheit'), ['key' => '02*', 'einheit_id' => 42])
            ->willReturn($result);
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);
        $service = new DistributionService($this->mockWegEinheitRepository, $manager);
        $this->assertEqualsWithDelta($expected, $service->calculateOwnerShare(120.0, '02*', 0.29, $unit), 0.000001);
    }

    /** @return array<string, array{string|false, float}> */
    public function configuredShareProvider(): array
    {
        return ['third' => ['1/3', 40.0], 'two-sixths' => ['2/6', 40.0],
            'zero numerator' => ['0/3', 0.0], 'zero denominator' => ['1/0', 0.0],
            'invalid fraction' => ['bad', 0.0], 'missing share' => [false, 0.0]];
    }

    /** @dataProvider hebeanlageProvider */
    public function testHebeanlageShares(?string $share, float $expected): void
    {
        $unit = $this->createMock(WegEinheit::class);
        $unit->method('getHebeanlage')->willReturn($share);
        $this->assertEqualsWithDelta($expected, $this->service->calculateOwnerShare(120.0, '06*', 0.29, $unit), 0.000001);
    }

    /** @return array<string, array{?string, float}> */
    public function hebeanlageProvider(): array
    {
        return ['third' => ['1/3', 40.0], 'two-sixths' => ['2/6', 40.0],
            'zero denominator' => ['1/0', 0.0], 'invalid' => ['bad', 0.0], 'missing' => [null, 0.0]];
    }

    public function testFixedDistributionWithoutUnitIsZero(): void
    {
        $this->assertSame(0.0, $this->service->calculateOwnerShare(120.0, '04*', 0.29));
    }
}
