<?php

declare(strict_types=1);

namespace App\Tests\Service\Hga\Calculation;

use App\Entity\Weg;
use App\Entity\WegKontostand;
use App\Repository\WegKontostandRepository;
use App\Repository\ZahlungRepository;
use App\Service\Hga\Calculation\KontostandCalculationService;
use PHPUnit\Framework\TestCase;

final class KontostandPeriodEndTest extends TestCase
{
    /** @dataProvider periodEnds */
    public function testYearEndsOn31DecemberUnlessAnotherDateIsStored(?string $stored, string $end, string $next): void
    {
        $balance = (new WegKontostand())
            ->setYear(2025)
            ->setStichtagStart(new \DateTime('2025-01-01'))
            ->setStichtagEndPeriode(null === $stored ? null : new \DateTime($stored))
            ->setStichtagEnd(new \DateTime('2026-01-15'))
            ->setSaldoStart('0.00')
            ->setSaldoEnd('0.00');
        $balances = $this->createStub(WegKontostandRepository::class);
        $balances->method('findByWegYearAndType')->willReturn($balance);
        $payments = $this->createStub(ZahlungRepository::class);
        $payments->method('findByWegAndDateRange')->willReturn([]);

        $report = (new KontostandCalculationService($balances, $payments))->calculateVermoegensabgrenzung(new Weg(), 2025);

        self::assertSame($end, $report['periode_abrechnung']['end']);
        self::assertSame($next, $report['periode_abgrenzung']['start']);
    }

    /** @return array<string, array{?string, string, string}> */
    public static function periodEnds(): array
    {
        return [
            'default' => [null, '2025-12-31', '2026-01-01'],
            'stored date stays' => ['2025-12-30', '2025-12-30', '2025-12-31'],
        ];
    }
}
