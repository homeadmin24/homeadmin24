<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Hga\CentShare;
use App\Accounting\Hga\ExactCents;
use App\Accounting\Value\Money;
use App\Accounting\Value\Ratio;
use App\Entity\WegEinheit;
use App\Entity\Zahlung;

/**
 * Replaces every calculated share of the annual reports by an exact one.
 *
 * Shares are added as exact fractions and each printed amount is rounded once, half away from
 * zero. All other amounts are sums of whole cents. They are converted back to whole cents, and a
 * remaining fraction stops the report instead of being rounded silently.
 */
final readonly class ExactHgaReportCalculator
{
    private const COST_VIEWS = ['costs', 'costs_mieter', 'costs_eigentuemer'];
    private const COST_GROUPS = ['umlagefaehig', 'nicht_umlagefaehig', 'ruecklagen'];

    /** These sections hold shares and texts, no amounts. */
    private const WITHOUT_AMOUNTS = ['einheit', 'weg', 'umlageschluessel', 'configuration'];

    public function __construct(private HgaDistributionRatio $ratios, private CentShare $shares)
    {
    }

    /**
     * @param array<string, array<string, mixed>> $reports     the report of every unit of the WEG by unit number
     * @param array<string, WegEinheit>           $units       by unit number
     * @param array<Zahlung>                      $taxPayments payments assigned to the year
     *
     * @return array<string, array<string, mixed>>
     */
    public function calculate(array $reports, array $units, array $taxPayments, int $year): array
    {
        $labour = $this->labourCosts($taxPayments);
        $balances = [];
        $balanceTotal = ExactCents::fromMinorUnits(0);
        $reserveTotal = ExactCents::fromMinorUnits(0);
        foreach ($reports as $number => $report) {
            $unit = $units[$number];
            foreach (self::COST_VIEWS as $view) {
                [$report[$view], $sums[$view]] = $this->costs($report[$view], $unit, \count($units));
            }
            $external = $report['external_costs'];
            $heating = $this->cents($external['heating']['unit_share']) + $this->cents($external['water']['unit_share']);
            $heatingTotal = $this->cents($external['heating']['total']) + $this->cents($external['water']['total']);
            $chargeable = $sums['costs']['umlagefaehig']->plus(ExactCents::fromMinorUnits($heating));
            $other = $sums['costs']['nicht_umlagefaehig']->plus(ExactCents::fromMinorUnits($this->cents($external['co2']['unit_share'])));
            $total = $chargeable->plus($other);
            $advance = $this->cents($report['payments']['soll']);
            $paid = $this->cents($report['payments']['ist']);
            $balance = $total->round()->minorUnits() - $paid;

            $report['payments']['status'] = $paid >= $advance ? 'Überdeckung' : 'Unterdeckung';
            $report['calculated_totals']['unit'] = [
                'umlagefaehig' => $this->amount($chargeable),
                'nicht_umlagefaehig' => $this->amount($other),
                'gesamtkosten' => $this->amount($total),
                'heizung_wasser' => $this->euros($heating),
            ];
            $report['calculated_totals']['balance'] = [
                'abrechnungsspitze' => $this->euros($total->round()->minorUnits() - $advance),
                'zahlungsdifferenz' => $this->euros($paid - $advance),
                'saldo' => $this->euros($balance),
                'is_guthaben' => $balance < 0,
                'saldo_abs' => $this->euros(abs($balance)),
            ];
            foreach (['tax_deductible', 'tax_deductible_mieter'] as $view) {
                $report[$view] = $this->tax($report[$view], $labour, $unit, \count($units), $heating, $heatingTotal);
            }
            foreach ($report['vermoegen_abgrenzung'] as $account => $state) {
                if ($state['available'] ?? false) {
                    $report['vermoegen_abgrenzung'][$account]['abweichung']['status'] = 0 === $this->cents($state['abweichung']['differenz']) ? 'ok' : 'unklar';
                }
            }
            [$report['wirtschaftsplan'], $plan] = $this->plan($report['wirtschaftsplan'], $unit, \count($units));
            $report['exact_totals'] = $plan + $this->printedSubtotals($report['costs_eigentuemer'], $unit, \count($units), $heating, $this->cents($external['co2']['unit_share']));
            $report['exact_totals_mieter'] = $this->printedSubtotals($report['costs_mieter'], $unit, \count($units), $heating, 0);

            $balances[$number] = $balance;
            $balanceTotal = $balanceTotal->plus($total)->plus(ExactCents::fromMinorUnits(-$paid));
            $reserveTotal = $reserveTotal->plus($sums['costs_mieter']['ruecklagen']);
            $reports[$number] = $report;
        }

        foreach ($reports as $number => $report) {
            $report['payments']['weg_totals']['ruecklagen'] = $this->amount($reserveTotal);
            $report['wirtschaftsplan']['planned_income']['nachzahlungen_' . $year] = $this->amount($balanceTotal);
            foreach ($report['wirtschaftsplan']['planned_income']['nachzahlungen_details'] as $index => $detail) {
                $balance = $balances[$detail['nummer']];
                $report['wirtschaftsplan']['planned_income']['nachzahlungen_details'][$index] = ['saldo' => $this->euros($balance), 'is_guthaben' => $balance < 0] + $detail;
            }
            foreach (array_diff(array_keys($report), self::WITHOUT_AMOUNTS) as $section) {
                $report[$section] = $this->wholeCents($report[$section], (string) $section);
            }
            $reports[$number] = $report;
        }

        return $reports;
    }

    /**
     * @param array<string, mixed> $costs
     *
     * @return array{array<string, mixed>, array<string, ExactCents>}
     */
    private function costs(array $costs, WegEinheit $unit, int $unitCount): array
    {
        $sums = [];
        foreach (self::COST_GROUPS as $group) {
            $sums[$group] = ExactCents::fromMinorUnits(0);
            foreach ($costs[$group]['items'] as $index => $item) {
                $share = $this->share($item, $unit, $unitCount);
                $costs[$group]['items'][$index]['anteil'] = $this->amount($share);
                $sums[$group] = $sums[$group]->plus($share);
            }
            $costs[$group]['total'] = $this->amount($sums[$group]);
        }
        $costs['gesamtkosten'] = $this->amount($sums['umlagefaehig']->plus($sums['nicht_umlagefaehig']));

        return [$costs, $sums];
    }

    /** @param array<string, mixed> $item */
    private function share(array $item, WegEinheit $unit, int $unitCount): ExactCents
    {
        if ('04*' === $item['verteilungsschluessel']) {
            // The amount is booked for the unit itself, so there is nothing to distribute.
            return ExactCents::fromMinorUnits($this->cents($item['anteil']));
        }

        return ExactCents::fromMinorUnits($this->cents($item['total']))->times($this->ratios->forUnit($unit, $item['verteilungsschluessel'], $unitCount));
    }

    /**
     * Subtotals of the cost page, with the same selection of positions as the template.
     *
     * @param array<string, mixed> $costs
     *
     * @return array<string, float>
     */
    private function printedSubtotals(array $costs, WegEinheit $unit, int $unitCount, int $heating, int $co2): array
    {
        $chargeable = ExactCents::fromMinorUnits(0);
        foreach ($costs['umlagefaehig']['items'] as $item) {
            if ($this->cents($item['total']) > 0) {
                $chargeable = $chargeable->plus($this->share($item, $unit, $unitCount));
            }
        }
        $other = ExactCents::fromMinorUnits(max(0, $co2));
        foreach ($costs['nicht_umlagefaehig']['items'] as $item) {
            $other = $other->plus($this->share($item, $unit, $unitCount));
        }

        return [
            'sonstige_umlagefaehig' => $this->amount($chargeable),
            'umlagefaehig' => $this->amount($chargeable->plus(ExactCents::fromMinorUnits($heating))),
            'nicht_umlagefaehig' => $this->amount($other),
        ];
    }

    /**
     * @param array<Zahlung> $payments
     *
     * @return array<string, int> labour costs in cents by cost account
     */
    private function labourCosts(array $payments): array
    {
        $labour = [];
        foreach ($payments as $payment) {
            $invoice = $payment->getRechnung();
            $account = $payment->getKostenkonto()?->getNummer();
            $amount = $this->cents($payment->getBetrag());
            if (null === $invoice || null === $account || $amount >= 0) {
                continue;
            }
            $labourOfInvoice = $this->cents($invoice->getArbeitsFahrtkosten() ?? 0);
            $total = $this->cents($invoice->getBetragMitSteuern() ?? 0);
            if ($labourOfInvoice > 0 && $total > 0) {
                $labour[$account] = ($labour[$account] ?? 0) + $this->shares->calculate(Money::fromMinorUnits(-$amount), Ratio::fromIntegers($labourOfInvoice, $total))->minorUnits();
            }
        }

        return $labour;
    }

    /**
     * @param array<string, mixed> $tax
     * @param array<string, int>   $labour
     *
     * @return array<string, mixed>
     */
    private function tax(array $tax, array $labour, WegEinheit $unit, int $unitCount, int $heating, int $heatingTotal): array
    {
        $sum = ExactCents::fromMinorUnits(0);
        $costs = ExactCents::fromMinorUnits(0);
        foreach ($tax['items'] as $index => $item) {
            $ratio = match ($item['verteilungsschluessel']) {
                '01*' => $heatingTotal > 0 ? Ratio::fromIntegers($heating, $heatingTotal) : Ratio::fromIntegers(0, 1),
                // The existing report does not distribute labour costs of this key.
                '04*' => Ratio::fromIntegers(1, 1),
                default => $this->ratios->forUnit($unit, $item['verteilungsschluessel'], $unitCount),
            };
            $deductible = $labour[$item['kostenkonto']] ?? 0;
            $share = ExactCents::fromMinorUnits($deductible)->times($ratio);
            $cost = ExactCents::fromMinorUnits($this->cents($item['gesamtkosten']))->times($ratio);
            $tax['items'][$index] = [
                'anrechenbar' => $this->euros($deductible),
                'anteil_kosten' => $this->amount($cost),
                'anteil_anrechenbar' => $this->amount($share),
            ] + $item;
            $sum = $sum->plus($share);
            $costs = $costs->plus($cost);
        }
        $tax['total_anteil_kosten'] = $this->amount($costs);
        $tax['total_anrechenbar'] = $this->amount($sum);

        return $tax;
    }

    /**
     * @param array<string, mixed> $plan
     *
     * @return array{array<string, mixed>, array<string, float>}
     */
    private function plan(array $plan, WegEinheit $unit, int $unitCount): array
    {
        $income = $plan['planned_income'];
        if (isset($income['monthly_total'])) {
            $yearly = 12 * $this->cents($income['monthly_total']);
        } else {
            $yearly = 0;
            foreach (['umlagefaehig', 'nicht_umlagefaehig'] as $group) {
                foreach ($plan['planned_expenses'][$group] ?? [] as $expense) {
                    $yearly += ($expense['include_in_total'] ?? true) ? $this->cents($expense['amount'] ?? 0) : 0;
                }
            }
            $yearly = max(0, $yearly);
        }
        $ownership = $this->ratios->forUnit($unit, '05*', $unitCount);
        $monthly = ExactCents::fromMinorUnits($yearly)->times(Ratio::fromIntegers(1, 12));
        $share = $monthly->times($ownership);
        $reserve = isset($income['ruecklage_per_unit'][$unit->getNummer()])
            ? ExactCents::fromMinorUnits($this->cents($income['ruecklage_per_unit'][$unit->getNummer()]))
            : ExactCents::fromMinorUnits($this->cents($income['monthly_ruecklage'] ?? 0))->times($ownership);
        $plan['planned_income']['monthly_total_final'] = $this->amount($monthly);

        return [$plan, [
            'plan_yearly_advance' => $this->euros($yearly),
            'plan_monthly_share' => $this->amount($share),
            'plan_monthly_reserve' => $this->amount($reserve),
            'plan_monthly_sum' => $this->amount($share->plus($reserve)),
        ]];
    }

    private function amount(ExactCents $value): float
    {
        return $this->euros($value->round()->minorUnits());
    }

    private function euros(int $cents): float
    {
        return $cents / 100;
    }

    /** Sums of whole cents stay far closer to a whole cent than this limit, a real fraction does not. */
    private function cents(mixed $amount): int
    {
        if (!is_numeric($amount)) {
            throw new \DomainException('A numeric amount is required.');
        }
        $scaled = (float) $amount * 100;
        $cents = round($scaled);
        if (abs($scaled - $cents) > 0.0001) {
            throw new \DomainException('An amount with a fraction of a cent cannot enter an exact report.');
        }

        return Money::fromMinorUnits((int) $cents)->minorUnits();
    }

    private function wholeCents(mixed $value, string $path): mixed
    {
        if (\is_array($value)) {
            foreach ($value as $key => $entry) {
                $value[$key] = $this->wholeCents($entry, $path . '.' . $key);
            }

            return $value;
        }
        if (!\is_float($value)) {
            return $value;
        }
        try {
            return $this->euros($this->cents($value));
        } catch (\DomainException) {
            throw new \DomainException('Report field ' . $path . ' holds a fraction of a cent.');
        }
    }
}
