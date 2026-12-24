<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Accounting\Value\LegacyWegSource;
use App\Entity\Kostenkonto;
use App\Entity\LegacyWegAssignment;
use App\Entity\Weg;
use App\Entity\Zahlung;
use App\Entity\Zahlungskategorie;
use App\Repository\ZahlungRepository;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;

final class VermoegenCategoryAggregationTest extends TestCase
{
    public function testCategoryTotalsIncludeEveryCostAccountRegardlessOfGroupOrder(): void
    {
        $forward = $this->summary(['Account A', 'Account Z']);
        $reverse = $this->summary(['Account Z', 'Account A']);
        $expected = [
            'hausgeld_expense_date_by_category' => -90.09,
            'hausgeld_expense_abj_by_category' => -30.03,
            'paid_not_assigned_expense_by_category' => -60.06,
            'paid_not_assigned_expense_prev_year_by_category' => -30.03,
            'paid_not_assigned_expense_next_year_by_category' => -30.03,
            'hausgeld_income_date_by_category' => 9.09,
            'hausgeld_income_abj_by_category' => 3.03,
            'paid_not_assigned_income_by_category' => 6.06,
            'paid_not_assigned_income_next_year_by_category' => 3.03,
        ];
        foreach ($expected as $field => $total) {
            self::assertEqualsWithDelta($total, $forward[$field]['Synthetic category'], 0.000001, $field);
            self::assertEqualsWithDelta($total, $reverse[$field]['Synthetic category'], 0.000001, $field . ' reversed');
        }
        self::assertEqualsWithDelta(-90.09, array_sum($forward['hausgeld_expense_date_by_kostenkonto']['Synthetic category']), 0.000001);
        self::assertEqualsWithDelta(-30.03, array_sum($forward['hausgeld_expense_abj_by_kostenkonto']['Synthetic category']), 0.000001);
    }

    /**
     * @param list<string> $accountLabels
     *
     * @return array<string, mixed>
     */
    private function summary(array $accountLabels): array
    {
        $config = ORMSetup::createAttributeMetadataConfig([\dirname(__DIR__, 2) . '/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $manager = new EntityManager($connection, $config);
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);
        (new SchemaTool($manager))->createSchema(array_map($manager->getClassMetadata(...), [Weg::class, Zahlung::class, LegacyWegAssignment::class, Kostenkonto::class, Zahlungskategorie::class]));
        $weg = (new Weg())->setBezeichnung('Synthetic')->setAdresse('Synthetic');
        $otherWeg = (new Weg())->setBezeichnung('Other')->setAdresse('Other');
        $category = (new Zahlungskategorie())->setName('Synthetic category')->setIstPositiverBetrag(false);
        $manager->persist($weg);
        $manager->persist($otherWeg);
        $manager->persist($category);
        $amountsByAccount = [['-10.01', '1.01'], ['-20.02', '2.02']];
        foreach ($accountLabels as $index => $label) {
            $account = (new Kostenkonto())->setNummer((string) (1000 + $index))->setBezeichnung($label);
            $manager->persist($account);
            foreach ([2024, 2025, 2026] as $year) {
                foreach ($amountsByAccount[$index] as $amount) {
                    $payment = (new Zahlung())->setDatum(new \DateTime('2025-06-01'))->setBetrag($amount)->setBezeichnung('Synthetic grouped amount')->setKostenkonto($account)->setHauptkategorie($category)->setAbrechnungsjahrZuordnung($year);
                    $manager->persist($payment);
                    $manager->flush();
                    $manager->persist(new LegacyWegAssignment(LegacyWegSource::Zahlung, (int) $payment->getId(), $weg));
                }
            }
        }
        $foreign = (new Zahlung())->setDatum(new \DateTime('2025-06-01'))->setBetrag('-999.00')->setBezeichnung('Foreign amount')->setHauptkategorie($category)->setAbrechnungsjahrZuordnung(2025);
        $manager->persist($foreign);
        $manager->flush();
        $manager->persist(new LegacyWegAssignment(LegacyWegSource::Zahlung, (int) $foreign->getId(), $otherWeg));
        $manager->flush();
        $summary = (new ZahlungRepository($registry))->getVermoegenPaymentSummary($weg, 2025);
        $manager->close();

        return $summary;
    }
}
