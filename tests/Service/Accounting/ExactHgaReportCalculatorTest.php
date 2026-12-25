<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting;

use App\Accounting\Hga\CentShare;
use App\Entity\Kostenkonto;
use App\Entity\Rechnung;
use App\Entity\WegEinheit;
use App\Entity\Zahlung;
use App\Service\Accounting\ExactHgaReportCalculator;
use App\Service\Accounting\HgaDistributionRatio;
use App\Service\Hga\Calculation\DistributionService;
use PHPUnit\Framework\TestCase;

final class ExactHgaReportCalculatorTest extends TestCase
{
    public function testSharesAreAddedExactlyAndRoundedOnce(): void
    {
        // 1.50 EUR and 1.50 EUR at 290/1000 are 0.435 EUR each and 0.87 EUR together, not 0.88 EUR.
        $report = $this->calculate($this->report([[1.5, 0.43499999999999994], [1.5, 0.43499999999999994]]))['0001'];

        self::assertSame([0.44, 0.44], array_column($report['costs_eigentuemer']['umlagefaehig']['items'], 'anteil'));
        self::assertSame(0.87, $report['costs_eigentuemer']['umlagefaehig']['total']);
        self::assertSame(0.87, $report['exact_totals']['sonstige_umlagefaehig']);
        self::assertSame(30.87, $report['calculated_totals']['unit']['gesamtkosten']);
        self::assertSame(-69.13, $report['calculated_totals']['balance']['saldo']);
        self::assertTrue($report['calculated_totals']['balance']['is_guthaben']);
        self::assertSame(-69.13, $report['wirtschaftsplan']['planned_income']['nachzahlungen_details'][0]['saldo']);
    }

    public function testMissingAdvanceTotalIsDerivedFromThePlanWithoutLosingCents(): void
    {
        $report = $this->calculate($this->report([]))['0001'];

        // 100.00 EUR a year are 8.333 EUR a month and still 100.00 EUR for twelve months.
        self::assertSame(8.33, $report['wirtschaftsplan']['planned_income']['monthly_total_final']);
        self::assertSame(100.0, $report['exact_totals']['plan_yearly_advance']);
        self::assertSame(2.42, $report['exact_totals']['plan_monthly_share']);
    }

    public function testLabourCostsFollowTheInvoiceAndTheUnitShare(): void
    {
        $report = $this->report([]);
        $report['tax_deductible']['items'] = [['kostenkonto' => '040100', 'verteilungsschluessel' => '05*', 'gesamtkosten' => 100.0, 'anrechenbar' => 33.0, 'anteil_kosten' => 29.0, 'anteil_anrechenbar' => 9.57]];
        $payment = (new Zahlung())->setBetrag('-100.00')
            ->setKostenkonto((new Kostenkonto())->setNummer('040100'))
            ->setRechnung((new Rechnung())->setBetragMitSteuern('300.00')->setArbeitsFahrtkosten('100.00'));
        $tax = $this->calculate($report, [$payment])['0001']['tax_deductible'];

        self::assertSame(33.33, $tax['items'][0]['anrechenbar']);
        self::assertSame(9.67, $tax['items'][0]['anteil_anrechenbar']);
        self::assertSame(29.0, $tax['total_anteil_kosten']);
        self::assertSame(9.67, $tax['total_anrechenbar']);
    }

    public function testFloatNoiseIsRemovedButARealFractionStopsTheReport(): void
    {
        $report = $this->report([]);
        $report['vermoegen_payments'] = ['summe' => 0.1 + 0.2];
        self::assertSame(0.3, $this->calculate($report)['0001']['vermoegen_payments']['summe']);

        $report['vermoegen_payments'] = ['summe' => 0.335];
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('vermoegen_payments.summe');
        $this->calculate($report);
    }

    public function testADifferenceOfOneCentIsNotReportedAsBalanced(): void
    {
        $report = $this->report([]);
        $report['vermoegen_abgrenzung'] = ['hausgeld' => ['available' => true, 'abweichung' => ['differenz' => 100.01 - 100.0, 'status' => 'ok']]];

        self::assertSame('unklar', $this->calculate($report)['0001']['vermoegen_abgrenzung']['hausgeld']['abweichung']['status']);
    }

    /**
     * @param array<string, mixed> $report
     * @param array<Zahlung>       $payments
     *
     * @return array<string, array<string, mixed>>
     */
    private function calculate(array $report, array $payments = []): array
    {
        $unit = (new WegEinheit())->setNummer('0001')->setMiteigentumsanteile('290/1000');
        $calculator = new ExactHgaReportCalculator(new HgaDistributionRatio($this->createMock(DistributionService::class)), new CentShare());

        return $calculator->calculate(['0001' => $report], ['0001' => $unit], $payments, 2025);
    }

    /**
     * @param list<array{float, float}> $positions
     *
     * @return array<string, mixed>
     */
    private function report(array $positions): array
    {
        $items = array_map(static fn (array $position): array => ['kostenkonto' => '040100', 'verteilungsschluessel' => '05*', 'total' => $position[0], 'anteil' => $position[1]], $positions);
        $costs = ['umlagefaehig' => ['items' => $items, 'total' => 0.0], 'nicht_umlagefaehig' => ['items' => [], 'total' => 0.0], 'ruecklagen' => ['items' => [], 'total' => 0.0], 'gesamtkosten' => 0.0];

        return [
            'costs' => $costs,
            'costs_mieter' => $costs,
            'costs_eigentuemer' => $costs,
            'external_costs' => ['heating' => ['total' => 40.0, 'unit_share' => 10.0], 'water' => ['total' => 80.0, 'unit_share' => 20.0], 'co2' => ['total' => 0.0, 'unit_share' => 0.0]],
            'payments' => ['soll' => 120.0, 'ist' => 100.0, 'status' => '', 'weg_totals' => ['ruecklagen' => 0.0]],
            'calculated_totals' => [],
            'tax_deductible' => ['items' => [], 'total_anrechenbar' => 0.0],
            'tax_deductible_mieter' => ['items' => [], 'total_anrechenbar' => 0.0],
            'vermoegen_abgrenzung' => [],
            'wirtschaftsplan' => ['planned_expenses' => ['umlagefaehig' => [['amount' => 100]]], 'planned_income' => ['nachzahlungen_details' => [['nummer' => '0001', 'saldo' => 0.0, 'is_guthaben' => false]]]],
        ];
    }
}
