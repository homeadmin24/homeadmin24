<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting;

use App\Accounting\Value\EntryKind;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\WegMembershipRole;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingHgaInputSnapshot;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\BankkontoTyp;
use App\Entity\HeizWasserkosten;
use App\Entity\KategorisierungsTyp;
use App\Entity\Kostenkonto;
use App\Entity\LegacyWegAssignment;
use App\Entity\Rechnung;
use App\Entity\Umlageschluessel;
use App\Entity\UmlageschluesselEinheit;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegEinheit;
use App\Entity\WegEinheitVorauszahlung;
use App\Entity\WegKontostand;
use App\Entity\WegMembershipRecord;
use App\Entity\WegWirtschaftsplanConfig;
use App\Entity\Zahlung;
use App\Entity\Zahlungskategorie;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\AccountingHgaInputSnapshotService;
use App\Service\Accounting\CanonicalHgaReportService;
use App\Service\Accounting\PeriodTakeoverReader;
use App\Service\Accounting\PeriodTakeoverService;
use App\Service\Hga\HgaServiceInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Twig\Environment;

/**
 * Compares the existing statements with the accounting preview for two synthetic WEGs and two years.
 * Both WEGs share one database and use the same unit numbers. Every payment goes the whole way:
 * takeover as an entry, input version, preview.
 */
final class HgaOldNewComparisonTest extends KernelTestCase
{
    private const array TEMPLATES = ['eigentuemer' => 'hga/pdf_report.html.twig', 'mieter' => 'hga/pdf_report_mieter.html.twig'];

    /** Unit number => share of ownership, share of key 02*, share of key 06*, monthly advance. */
    private const array UNITS = [
        'A' => ['0001' => ['290/1000', '1/3', '2/6', '310.00'], '0002' => ['210/1000', '1/3', '1/6', '225.50'], '0003' => ['255/1000', '1/3', '3/6', '270.00'], '0004' => ['245/1000', null, null, '260.10']],
        'B' => ['0001' => ['3333/10000', '1/2', null, '150.00'], '0002' => ['3333/10000', '1/2', null, '150.00'], '0003' => ['3334/10000', null, '1/1', '155.55']],
    ];

    /** Number => name, type, key, labour costs deductible. */
    private const array ACCOUNTS = [
        '040100' => ['Hausmeister', KategorisierungsTyp::UMLAGEFAEHIG_SONSTIGE, '05*', true],
        '040200' => ['Treppenlicht', KategorisierungsTyp::UMLAGEFAEHIG_SONSTIGE, '03*', false],
        '040300' => ['Hebeanlage', KategorisierungsTyp::UMLAGEFAEHIG_SONSTIGE, '06*', true],
        '040400' => ['Heizungswartung', KategorisierungsTyp::UMLAGEFAEHIG_HEIZUNG, '05*', true],
        '041000' => ['Brennstoff', KategorisierungsTyp::UMLAGEFAEHIG_HEIZUNG, '01*', false],
        '050100' => ['Selbstverwaltung', KategorisierungsTyp::NICHT_UMLAGEFAEHIG, '02*', false],
        '050200' => ['Reparaturen', KategorisierungsTyp::NICHT_UMLAGEFAEHIG, '05*', true],
        '050300' => ['Einzelkosten', KategorisierungsTyp::NICHT_UMLAGEFAEHIG, '04*', false],
        '050400' => ['Kontogebühren', KategorisierungsTyp::NICHT_UMLAGEFAEHIG, '05*', false],
        '054000' => ['Zuführung Rücklage', KategorisierungsTyp::RUECKLAGENZUFUEHRUNG, '05*', false],
    ];

    /** Invoice => total, labour costs, service date. */
    private const array INVOICES = [
        'A' => ['caretaker' => ['1190.00', '833.33', '2024-05-02'], 'pump' => ['355.55', '119.00', '2024-08-20'], 'roof' => ['4000.01', '1500.00', '2025-06-10'], 'boiler' => ['299.99', '200.00', '2025-09-01']],
        'B' => ['caretaker' => ['700.00', '700.00', '2024-04-01'], 'roof' => ['999.99', '333.33', '2025-07-01']],
    ];

    /** Date, amount, account, category, unit, invoice, assigned year, bank account, simulation. */
    private const array PAYMENTS = [
        'A' => [
            // Period borders: assigned to the year before, last two days of a year, first day of a year.
            ['2024-01-02', '-61.17', '050400', null, null, null, 2023, 'hausgeld', false],
            ['2024-12-30', '-17.35', '050400', null, null, null, null, 'hausgeld', false],
            ['2024-12-31', '-19.99', '050400', null, null, null, null, 'hausgeld', false],
            ['2025-01-01', '-23.45', '050400', null, null, null, null, 'hausgeld', false],
            ['2025-01-03', '-88.88', '040200', null, null, null, 2024, 'hausgeld', false],
            ['2025-12-30', '-1.50', '050400', null, null, null, null, 'hausgeld', false],
            ['2025-12-31', '-7.77', '050400', null, null, null, null, 'hausgeld', false],
            ['2026-01-04', '-45.67', '040200', null, null, null, 2025, 'hausgeld', false],
            // Partial payments of one invoice, across two years for the roof.
            ['2024-05-10', '-500.00', '040100', null, null, 'caretaker', null, 'hausgeld', false],
            ['2024-06-10', '-690.00', '040100', null, null, 'caretaker', null, 'hausgeld', false],
            ['2025-06-20', '-2500.01', '050200', null, null, 'roof', null, 'hausgeld', false],
            ['2026-02-01', '-1500.00', '050200', null, null, 'roof', null, 'hausgeld', false],
            // One bank movement for two costs, booked as two payments.
            ['2024-09-01', '-355.55', '040300', null, null, 'pump', null, 'hausgeld', false],
            ['2024-09-01', '-77.10', '050100', null, null, null, null, 'hausgeld', false],
            // Refunds: below the cost, above the cost, and to an owner.
            ['2025-02-01', '-120.05', '040200', null, null, null, null, 'hausgeld', false],
            ['2025-03-01', '20.02', '040200', null, null, null, null, 'hausgeld', false],
            ['2025-04-01', '-10.00', '040300', null, null, null, null, 'hausgeld', false],
            ['2025-05-01', '35.35', '040300', null, null, null, null, 'hausgeld', false],
            ['2025-05-02', '-42.42', null, 'Rückzahlung an Eigentümer', '0002', null, null, 'hausgeld', false],
            // Costs of one unit, heating outside the distribution, other keys.
            ['2024-07-01', '-99.99', '050300', null, '0003', null, null, 'hausgeld', false],
            ['2025-07-01', '-60.60', '050300', null, '0001', null, null, 'hausgeld', false],
            ['2025-08-01', '-900.00', '041000', null, null, null, null, 'hausgeld', false],
            ['2025-09-15', '-299.99', '040400', null, null, 'boiler', null, 'hausgeld', false],
            ['2025-10-01', '-100.00', '050100', null, null, null, null, 'hausgeld', false],
            // Reserve and transfer between both accounts.
            ['2024-10-01', '-1200.00', '054000', null, null, null, null, 'hausgeld', false],
            ['2024-10-01', '1200.00', null, 'Umbuchung', null, null, null, 'ruecklage', false],
            ['2025-10-01', '-1333.33', '054000', null, null, null, null, 'hausgeld', false],
            ['2025-10-01', '1333.33', null, 'Umbuchung', null, null, null, 'ruecklage', false],
            // Advances: one payment for a whole year, one for several months, one assigned to the year before.
            ['2024-01-15', '3720.00', null, 'Hausgeld-Zahlung', '0001', null, null, 'hausgeld', false],
            ['2024-03-15', '1353.00', null, 'Hausgeld-Zahlung', '0002', null, null, 'hausgeld', false],
            ['2025-01-02', '225.50', null, 'Hausgeld-Zahlung', '0002', null, 2024, 'hausgeld', false],
            ['2025-01-15', '3720.00', null, 'Hausgeld-Zahlung', '0001', null, null, 'hausgeld', false],
            ['2025-02-15', '2706.00', null, 'Hausgeld-Zahlung', '0002', null, null, 'hausgeld', false],
            ['2025-03-15', '3000.33', null, 'Hausgeld-Zahlung', '0003', null, null, 'hausgeld', false],
            ['2025-06-15', '210.40', null, 'Nachzahlung', '0004', null, null, 'hausgeld', false],
            ['2025-07-15', '500.00', null, 'Sonderumlage', '0003', null, null, 'hausgeld', false],
            ['2025-12-31', '12.34', null, 'Zinserträge', null, null, null, 'hausgeld', false],
            ['2025-11-01', '-5000.00', '050200', null, null, null, null, 'hausgeld', true],
        ],
        'B' => [
            ['2024-04-15', '-350.00', '040100', null, null, 'caretaker', null, 'hausgeld', false],
            ['2024-05-15', '-350.00', '040100', null, null, 'caretaker', null, 'hausgeld', false],
            ['2024-06-01', '-10.01', '050100', null, null, null, null, 'hausgeld', false],
            ['2024-12-31', '-5.05', '050400', null, null, null, null, 'hausgeld', false],
            ['2025-01-05', '-100.01', '040200', null, null, null, 2024, 'hausgeld', false],
            ['2025-07-20', '-999.99', '050200', null, null, 'roof', null, 'hausgeld', false],
            ['2025-08-20', '99.99', '050200', null, null, null, null, 'hausgeld', false],
            ['2025-09-20', '-250.25', '040300', null, null, null, null, 'hausgeld', false],
            ['2025-10-20', '-0.05', '050100', null, null, null, null, 'hausgeld', false],
            ['2025-11-20', '-400.00', '054000', null, null, null, null, 'hausgeld', false],
            ['2024-02-01', '1800.00', null, 'Hausgeld-Zahlung', '0001', null, null, 'hausgeld', false],
            ['2025-02-01', '1800.00', null, 'Hausgeld-Zahlung', '0001', null, null, 'hausgeld', false],
            ['2025-02-01', '900.00', null, 'Hausgeld-Zahlung', '0002', null, null, 'hausgeld', false],
            ['2025-12-31', '1866.60', null, 'Hausgeld-Zahlung', '0003', null, null, 'hausgeld', false],
        ],
    ];

    /**
     * Everything that is printed differently, as existing => exact. All amounts lie on half a cent:
     * A 0003: 1190.00 x 255/1000 + 355.55 x 3/6 + 88.88 / 4 = 503.445.
     * B 2024: 700.00 x 3333/10000 + 10.01 / 2 = 238.315, minus 1800.00 paid.
     * B 2025: 900.00 x 3333/10000 + 0.05 / 2 = 299.995.
     * B 0003: the existing statement prints a difference of 0.00 that comes from a floating point error.
     */
    private const array PRINTED_DIFFERENCES = [
        'A_2024_0003_mieter' => [['503,44', '503,45'], ['503,44', '503,45'], ['503,44', '503,45'], ['503,44', '503,45']],
        'B_2024_0001_eigentuemer' => [['1.561,69', '1.561,68'], ['-1.561,69', '-1.561,68'], ['1.561,69', '1.561,68'], ['-1.561,69', '-1.561,68']],
        'B_2024_0002_eigentuemer' => [['-1.561,69', '-1.561,68'], ['-1.561,69', '-1.561,68']],
        'B_2024_0003_eigentuemer' => [['-1.561,69', '-1.561,68']],
        'B_2025_0001_eigentuemer' => [['299,99', '300,00']],
        'B_2025_0002_eigentuemer' => [['299,99', '300,00']],
        'B_2025_0003_eigentuemer' => [['+ Jahresabgrenzung 0,00 € Zuordnungsfehler in 2024 – Korrektur erfolgt im Folgejahr transparent', '']],
    ];

    /** The existing report adds the simulated payment of 5000.00 to these values. No template prints them. */
    private const array WITH_SIMULATED_PAYMENT = [
        'vermoegen_payments.hausgeld_expense' => 5000,
        'vermoegen_payments.hausgeld_expense_date' => 5000,
        'vermoegen_payments.hausgeld_netto_date' => 5000,
        'vermoegen_payments_raw.expense' => 5000,
        'vermoegen_payments_stichtag.hausgeld_expense' => 5000,
        'vermoegen_payments_stichtag.hausgeld_expense_date' => 5000,
        'vermoegen_payments_stichtag.hausgeld_netto_date' => 5000,
    ];

    /** @var array<string, int> */
    private array $wegs = [];

    /**
     * The own process keeps the database setting and the kernel away from other tests.
     *
     * @runInSeparateProcess
     *
     * @preserveGlobalState disabled
     */
    public function testBothCalculationsAgreeForTwoWegsAndTwoYears(): void
    {
        $this->boot();
        $printed = [];
        foreach (array_keys(self::UNITS) as $weg) {
            foreach ([2024, 2025] as $year) {
                $printed += $this->compare($weg, $year, $this->capture($weg, $year));
            }
        }
        self::assertSame(self::PRINTED_DIFFERENCES, $printed);

        $this->assertCountedOnce();
        $this->assertChangedPaymentNeedsANewInputVersion();
    }

    /** @return array<string, list<array{string, string}>> printed differences by statement */
    private function compare(string $weg, int $year, AccountingHgaInputSnapshot $snapshot): array
    {
        $printed = [];
        foreach (self::TEMPLATES as $type => $template) {
            $reports = $this->service(CanonicalHgaReportService::class)->generate($snapshot, $type)['reports'];
            self::assertCount(\count(self::UNITS[$weg]), $reports);
            foreach (array_keys(self::UNITS[$weg]) as $number) {
                // Otherwise the query log of the test kernel fills the memory.
                $this->service(DebugDataHolder::class, 'doctrine.debug_data_holder')->reset();
                $name = $weg . '_' . $year . '_' . $number . '_' . $type;
                $old = $this->service(HgaServiceInterface::class)->generateReportData($this->unit($weg, (string) $number), $year, $type);
                $this->assertAtMostOneCentApart($name, $old, $reports[$number]);
                $differences = $this->printed($template, $old, $reports[$number]);
                if ([] !== $differences) {
                    $printed[$name] = $differences;
                }
            }
        }

        return $printed;
    }

    /** Expected amounts are calculated by hand, so that both calculations cannot be wrong together. */
    private function assertCountedOnce(): void
    {
        $costs = [];
        foreach ([2024, 2025] as $year) {
            $snapshot = $this->capture('A', $year);
            foreach (array_keys(self::TEMPLATES) as $type) {
                $report = $this->service(CanonicalHgaReportService::class)->generate($snapshot, $type)['reports']['0001'];
                foreach (['umlagefaehig', 'nicht_umlagefaehig'] as $group) {
                    foreach ($report['costs'][$group]['items'] as $item) {
                        $costs[$year . ' ' . $type][$item['kostenkonto']] = $item['total'];
                    }
                }
            }
        }
        // Owners: by payment date, and costs of 31 December are in neither year. Tenants: by assigned year.
        self::assertSame(78.52, $costs['2024 eigentuemer']['050400']);
        self::assertSame(24.95, $costs['2025 eigentuemer']['050400']);
        self::assertSame(37.34, $costs['2024 mieter']['050400']);
        self::assertSame(32.72, $costs['2025 mieter']['050400']);
        self::assertArrayNotHasKey('040200', $costs['2024 eigentuemer']);
        self::assertSame(188.91, $costs['2025 eigentuemer']['040200']);
        self::assertSame(88.88, $costs['2024 mieter']['040200']);
        self::assertSame(145.70, $costs['2025 mieter']['040200']);
        // Partial payments, a collective payment, and a refund above the cost.
        self::assertSame(1190.0, $costs['2024 eigentuemer']['040100']);
        self::assertSame(355.55, $costs['2024 eigentuemer']['040300']);
        self::assertSame(77.10, $costs['2024 eigentuemer']['050100']);
        self::assertSame(2500.01, $costs['2025 eigentuemer']['050200']);
        self::assertSame(-25.35, $costs['2025 eigentuemer']['040300']);
    }

    private function assertChangedPaymentNeedsANewInputVersion(): void
    {
        $before = $this->capture('A', 2025);
        $payment = $this->manager()->getRepository(Zahlung::class)->findOneBy(['bezeichnung' => 'Zahlung A10']) ?? self::fail('Payment missing.');
        $this->save($payment->setBetrag('-2600.01'));
        self::assertGreaterThan(0, $this->service(PeriodTakeoverService::class)->refresh($this->period('A', 2025), [(int) $payment->getId()]));
        $after = $this->capture('A', 2025);

        self::assertNotSame($before->getSha256(), $after->getSha256());
        self::assertSame([], $this->compare('A', 2025, $after));
        $repairs = fn (AccountingHgaInputSnapshot $snapshot): float => array_column($this->service(CanonicalHgaReportService::class)->generate($snapshot)['reports']['0001']['costs']['nicht_umlagefaehig']['items'], 'total', 'kostenkonto')['050200'];
        self::assertSame([2500.01, 2600.01], [$repairs($before), $repairs($after)]);
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     */
    private function assertAtMostOneCentApart(string $name, array $old, array $new): void
    {
        // Added by the preview, or the time of the calculation.
        unset($new['exact_totals'], $new['exact_totals_mieter'], $new['calculation_date'], $old['calculation_date'], $new['tax_deductible']['total_anteil_kosten'], $new['tax_deductible_mieter']['total_anteil_kosten']);
        // The existing report lists a simulated payment here without printing it.
        $old['payments']['all_payment_details'] = array_values(array_filter($old['payments']['all_payment_details'], static fn (array $row): bool => '-5000.00' !== number_format((float) $row['betrag'], 2, '.', '')));
        // Existing: an advance paid in full counts as underpaid because of a floating point error.
        if ('B_2025_0003' === mb_substr($name, 0, 11)) {
            self::assertSame(['Unterdeckung', 'Überdeckung'], [$old['payments']['status'], $new['payments']['status']]);
            unset($old['payments']['status'], $new['payments']['status']);
        }
        $old = $this->flat($old);
        $new = $this->flat($new);
        ksort($old);
        ksort($new);
        self::assertSame(array_keys($old), array_keys($new), $name);
        foreach ($old as $path => $value) {
            if ($value !== $new[$path]) {
                self::assertIsNumeric($value, $name . ' ' . $path);
                self::assertIsNumeric($new[$path], $name . ' ' . $path);
                $simulated = 'A_2025' === mb_substr($name, 0, 6) ? self::WITH_SIMULATED_PAYMENT[$path] ?? 0 : 0;
                self::assertEqualsWithDelta((float) $value + $simulated, (float) $new[$path], 0.0101, $name . ' ' . $path);
            }
        }
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     *
     * @return list<array{string, string}> words only in the existing statement and only in the preview
     */
    private function printed(string $template, array $old, array $new): array
    {
        $words = [];
        foreach ([$old, $new] as $data) {
            $html = $this->service(Environment::class)->render($template, ['data' => $data, 'generatedAt' => new \DateTime('2026-04-29'), 'accountingDraft' => true, 'renderer' => 'chrome']);
            $html = (string) preg_replace('~<(style|script)\b.*?</\1>~s', '', $html);
            $words[] = preg_split('/\s+/u', html_entity_decode(strip_tags((string) preg_replace('~<[^>]+>~', ' $0', $html))), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        }
        [$left, $right] = $words;
        self::assertGreaterThan(200, \count($left));
        if (\count($left) !== \count($right)) {
            while ([] !== $left && [] !== $right && $left[0] === $right[0]) {
                array_shift($left);
                array_shift($right);
            }
            while ([] !== $left && [] !== $right && end($left) === end($right)) {
                array_pop($left);
                array_pop($right);
            }

            return [[implode(' ', $left), implode(' ', $right)]];
        }
        $differences = [];
        foreach ($left as $position => $word) {
            if ($word !== $right[$position]) {
                $differences[] = [$word, $right[$position]];
            }
        }

        return $differences;
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array<string, mixed> amounts as printed with two decimals
     */
    private function flat(array $values, string $prefix = ''): array
    {
        $flat = [];
        foreach ($values as $key => $value) {
            $path = $prefix . $key;
            if (\is_array($value)) {
                $flat += $this->flat($value, $path . '.');
            } else {
                $flat[$path] = match (true) {
                    \is_float($value), \is_int($value) => number_format((float) $value, 2, '.', ''),
                    $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
                    \is_object($value) => $value::class,
                    default => $value,
                };
            }
        }

        return $flat;
    }

    private function boot(): void
    {
        foreach (['DATABASE_URL' => 'sqlite:///:memory:', 'AI_ENABLED' => 'false'] as $name => $value) {
            putenv($name . '=' . $value);
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
        self::bootKernel();
        self::assertTrue($this->manager()->getConnection()->getParams()['memory'] ?? false, 'This test must only write to an in-memory database.');
        foreach ((new SchemaTool($this->manager()))->getCreateSchemaSql($this->manager()->getMetadataFactory()->getAllMetadata()) as $statement) {
            // MySQL keeps "-500.00", SQLite would shorten it to -500 and change the notation of the amount.
            $this->manager()->getConnection()->executeStatement((string) preg_replace('/NUMERIC\(10, 2\)/', 'VARCHAR(12)', $statement));
        }

        $user = (new User())->setEmail('accountant@example.test')->setPassword('unused')->setFirstName('A')->setLastName('Accountant');
        $this->save($user);
        $accounts = $this->accounts();
        $categories = [];
        foreach (array_filter(array_unique(array_merge(...array_map(static fn (array $rows): array => array_column($rows, 3), array_values(self::PAYMENTS))))) as $name) {
            $this->save($categories[$name] = (new Zahlungskategorie())->setName($name)->setIstPositiverBetrag('Rückzahlung an Eigentümer' !== $name));
        }
        foreach (array_keys(self::UNITS) as $weg) {
            $this->weg($weg, $user, $accounts, $categories);
        }
        // Read everything as stored, because the fingerprints use the stored notation of an amount.
        $this->manager()->clear();
        $user = $this->manager()->find(User::class, $user->getId()) ?? self::fail('User missing.');
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        foreach ($this->wegs as $id) {
            foreach ([2023, 2024, 2025, 2026] as $year) {
                $period = new AccountingPeriod($this->manager()->find(Weg::class, $id) ?? self::fail('WEG missing.'), new \DateTimeImmutable($year . '-01-01'), new \DateTimeImmutable($year . '-12-31'));
                $this->save($period);
                $kinds = [];
                foreach ($this->service(PeriodTakeoverReader::class)->read($period)['payments'] as $row) {
                    $kinds[(int) $row['payment']->getId()] = 'ruecklage' === $row['payment']->getBankkontoTyp() ? EntryKind::Reserve : $row['kind'] ?? EntryKind::Cost;
                }
                self::assertSame(\count($kinds), $this->service(PeriodTakeoverService::class)->take($period, $kinds, []));
            }
        }
    }

    /** @return array<string, Kostenkonto> */
    private function accounts(): array
    {
        $keys = $accounts = [];
        foreach (['01*' => null, '02*' => '3,00', '03*' => 'DYNAMIC', '04*' => null, '05*' => '1.000,000', '06*' => '6,00'] as $key => $total) {
            $this->save($keys[$key] = (new Umlageschluessel())->setSchluessel($key)->setBezeichnung('Schlüssel ' . $key)->setGesamtumlage($total));
        }
        foreach (self::ACCOUNTS as $number => [$name, $type, $key, $deductible]) {
            $this->save($accounts[$number] = (new Kostenkonto())->setNummer((string) $number)->setBezeichnung($name)->setKategorisierungsTyp($type)->setUmlageschluessel($keys[$key])->setTaxDeductible($deductible));
        }

        return $accounts;
    }

    /**
     * @param array<string, Kostenkonto>       $accounts
     * @param array<string, Zahlungskategorie> $categories
     */
    private function weg(string $name, User $user, array $accounts, array $categories): void
    {
        $weg = (new Weg())->setBezeichnung('WEG ' . $name)->setAdresse('Musterweg 1');
        $this->save($weg);
        $this->save(new WegMembershipRecord($user, $weg, [WegMembershipRole::Accountant]));
        $units = $invoices = [];
        foreach (self::UNITS[$name] as $number => [$ownership, $custom, $pump, $advance]) {
            $units[$number] = (new WegEinheit())->setNummer((string) $number)->setBezeichnung('Wohnung ' . $number)->setHauptwohneinheit(true)->setMiteigentuemer('Eigentum ' . $name . $number)->setMieter('Miete ' . $name . $number)->setMiteigentumsanteile($ownership)->setHebeanlage($pump);
            $weg->addEinheit($units[$number]);
            $this->save($units[$number]);
            if (null !== $custom) {
                $this->save((new UmlageschluesselEinheit())->setUmlageschluessel($accounts['050100']->getUmlageschluessel())->setWegEinheit($units[$number])->setAnteil($custom));
            }
            foreach ([2024, 2025] as $year) {
                $this->save((new WegEinheitVorauszahlung())->setWegEinheit($units[$number])->setYear($year)->setMonthlyAmount($advance)->setYearlyAdvancePayment(number_format(12 * (float) $advance, 2, '.', '')));
            }
        }
        // Only WEG A has a heating statement, and only for 2025.
        if ('A' === $name) {
            foreach ([[null, '1000.00', '333.33', '20.01'], ['0001', '300.01', '100.00', '5.01'], ['0002', '199.99', '66.66', '5.00'], ['0003', '250.00', '83.33', '5.00'], ['0004', '250.00', '83.34', '5.00']] as [$number, $heating, $water, $co2]) {
                $this->save((new HeizWasserkosten())->setWeg($weg)->setWegEinheit(null === $number ? null : $units[$number])->setIsWegGesamt(null === $number)->setJahr(2025)->setHeizkosten($heating)->setWasserKosten($water)->setSonstigeKosten($co2));
            }
        }
        $plan = ['umlagefaehig' => [['name' => 'Hausmeister', 'amount' => 1250, 'section' => 'A']], 'nicht_umlagefaehig' => [['name' => 'Reparaturen', 'amount' => 1000.55, 'section' => 'B']]];
        $this->save(new WegWirtschaftsplanConfig($weg, 2024, []));
        $this->save(new WegWirtschaftsplanConfig($weg, 2025, ['planned_expenses' => $plan, 'bank_balances' => ['balance_date' => '15.01.2026', 'hausgeld_konto' => 3000.10, 'ruecklagen_konto' => 5000], 'balance_overrides' => ['2024' => ['hausgeld' => ['start' => 100.01, 'end' => 200.02], 'ruecklagen' => ['start' => 1000, 'end' => 2200]], '2025' => ['hausgeld' => ['start' => 200.02, 'end' => 300.03], 'ruecklagen' => ['start' => 2200, 'end' => 3533.33]]]]));
        $this->save(new WegWirtschaftsplanConfig($weg, 2026, ['planned_expenses' => $plan, 'planned_income' => 'A' === $name ? ['monthly_total' => 1100, 'monthly_ruecklage' => 111.11] : []]));
        foreach ([BankkontoTyp::HAUSGELD, BankkontoTyp::RUECKLAGE] as $account) {
            $this->save((new WegKontostand())->setWeg($weg)->setYear(2025)->setBankkontoTyp($account)->setStichtagStart(new \DateTime('2025-01-01'))->setStichtagEndPeriode(new \DateTime('2025-12-31'))->setStichtagEnd(new \DateTime('2026-02-15'))->setSaldoStart('200.02')->setSaldoEndPeriode('300.03')->setSaldoEnd('250.25'));
        }
        foreach (self::INVOICES[$name] as $key => [$total, $labour, $date]) {
            $this->save($invoices[$key] = (new Rechnung())->setInformation($key)->setRechnungsnummer($name . '-' . $key)->setBetragMitSteuern($total)->setArbeitsFahrtkosten($labour)->setDatumLeistung(new \DateTime($date))->setAusstehend(false));
            $this->save(new LegacyWegAssignment(LegacyWegSource::Rechnung, (int) $invoices[$key]->getId(), $weg));
        }
        foreach (self::PAYMENTS[$name] as $index => [$date, $amount, $account, $category, $unit, $invoice, $year, $bankAccount, $simulation]) {
            $payment = (new Zahlung())->setDatum(new \DateTime($date))->setBezeichnung('Zahlung ' . $name . $index)->setBetrag($amount)->setKostenkonto(null === $account ? null : $accounts[$account])->setHauptkategorie(null === $category ? null : $categories[$category])->setEigentuemer(null === $unit ? null : $units[$unit])->setRechnung(null === $invoice ? null : $invoices[$invoice])->setAbrechnungsjahrZuordnung($year)->setBankkontoTyp($bankAccount)->setIsSimulation($simulation);
            $this->save($payment);
            $this->save(new LegacyWegAssignment(LegacyWegSource::Zahlung, (int) $payment->getId(), $weg));
        }
        $this->wegs[$name] = (int) $weg->getId();
    }

    /** Writes an input version from the entries of the WEG and its other current records. */
    private function capture(string $weg, int $year): AccountingHgaInputSnapshot
    {
        $id = $this->wegs[$weg];
        $connection = $this->manager()->getConnection();
        $tables = [];
        foreach (['kostenkonto', 'zahlungskategorie', 'umlageschluessel'] as $table) {
            $tables[$table] = $connection->fetchAllAssociative('SELECT * FROM ' . $table);
        }
        $tables['weg'] = $connection->fetchAllAssociative('SELECT * FROM weg WHERE id = ?', [$id]);
        foreach (['weg_einheit', 'weg_kontostand', 'weg_wirtschaftsplan_config', 'heiz_wasserkosten', 'legacy_weg_assignment'] as $table) {
            $tables[$table] = $connection->fetchAllAssociative('SELECT * FROM ' . $table . ' WHERE weg_id = ?', [$id]);
        }
        foreach (['weg_einheit_vorauszahlung', 'umlageschluessel_einheit'] as $table) {
            $tables[$table] = $connection->fetchAllAssociative('SELECT * FROM ' . $table . ' WHERE weg_einheit_id IN (SELECT id FROM weg_einheit WHERE weg_id = ?)', [$id]);
        }
        $tables['rechnung'] = $connection->fetchAllAssociative("SELECT * FROM rechnung WHERE id IN (SELECT source_id FROM legacy_weg_assignment WHERE source_type = 'rechnung' AND weg_id = ?)", [$id]);
        $payments = [];
        foreach ($this->manager()->getRepository(LegacySourceMapping::class)->findBy(['weg' => $id, 'sourceType' => LegacyWegSource::Zahlung], ['id' => 'ASC']) as $mapping) {
            $entry = $mapping->getEntry();
            $row = $connection->fetchAssociative('SELECT * FROM zahlung WHERE id = ?', [$mapping->getSourceId()]);
            self::assertIsArray($row);
            unset($row['betrag']);
            // The latest mapping of an entry holds the current version of its payment.
            $payments[(int) $entry->getId()] = ['entry_id' => (int) $entry->getId(), 'entry_revision' => $entry->getRevision(), 'review_status' => $entry->getReviewStatus()->value, 'source_sha256' => $mapping->getSourceVersion(), 'amount_minor_units' => $entry->getAmount()->minorUnits(), 'amount_basis' => $this->basis($entry), 'metadata' => $row];
        }
        $period = $this->period($weg, $year);

        return (new AccountingHgaInputSnapshotService($this->manager(), $this->service(Security::class), $this->service(WegMembershipAccess::class)))->capture($period, ['weg_id' => $id, 'year' => $year, 'tables' => $tables, 'accounting_payments' => array_values($payments), 'blockers' => []], ['source' => 'synthetic']);
    }

    private function basis(AccountingEntry $entry): string
    {
        return EntryKind::Cost === $this->service(PeriodTakeoverReader::class)->kind($entry) ? 'cost_from_bank_movement' : 'bank_movement';
    }

    private function period(string $weg, int $year): AccountingPeriod
    {
        return $this->manager()->getRepository(AccountingPeriod::class)->findOneBy(['weg' => $this->wegs[$weg], 'startDate' => new \DateTimeImmutable($year . '-01-01')]) ?? self::fail('Period missing.');
    }

    private function unit(string $weg, string $number): WegEinheit
    {
        return $this->manager()->getRepository(WegEinheit::class)->findOneBy(['weg' => $this->wegs[$weg], 'nummer' => $number]) ?? self::fail('Unit missing.');
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class, ?string $id = null): object
    {
        $service = self::getContainer()->get($id ?? $class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    /** Kept in the container, because the separate process cannot hand it back as a property. */
    private function manager(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    private function save(object $entity): void
    {
        $this->manager()->persist($entity);
        $this->manager()->flush();
    }
}
