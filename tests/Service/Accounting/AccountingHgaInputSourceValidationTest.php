<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting;

use App\Accounting\Backfill\LegacyBackfillSourceFingerprint;
use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\LegacyAccountingTargetRole;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\Money;
use App\Accounting\Value\WegMembershipRole;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\LegacyWegAssignment;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegMembershipRecord;
use App\Entity\Zahlung;
use App\Repository\WegMembershipRecordRepository;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\AccountingHgaInputSnapshotService;
use App\Tests\Support\RepositoryContainer;
use Doctrine\Bundle\DoctrineBundle\Repository\ContainerRepositoryFactory;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

final class AccountingHgaInputSourceValidationTest extends TestCase
{
    public function testRealEntryFromAdjacentYearAndAmendedCanonicalAmountCanBeCapturedAndRepeated(): void
    {
        [$service, $period, $payload] = $this->fixture();
        $one = $service->capture($period, $payload, ['source' => 'synthetic_test']);
        $repeat = $service->capture($period, $payload, ['source' => 'synthetic_test']);
        self::assertSame($one->getId(), $repeat->getId());
        self::assertSame(200, $one->getPayload()['accounting_payments'][0]['amount_minor_units']);
        self::assertSame('2024-06-01', $one->getPayload()['accounting_payments'][0]['metadata']['datum']);
    }

    /**
     * @dataProvider alteredPaymentFields
     *
     * @param list<string|int> $path
     */
    public function testForgedPaymentProvenanceOrMetadataIsRejected(array $path, mixed $value): void
    {
        [$service, $period, $payload, , $manager] = $this->fixture();
        $field = &$payload;
        foreach ($path as $part) {
            $field = &$field[$part];
        }
        $field = $value;
        unset($field);
        try {
            $service->capture($period, $payload, ['source' => 'synthetic_test']);
            self::fail('Forged source input must not be captured.');
        } catch (\DomainException) {
            self::assertSame(0, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM accounting_hga_input_snapshot'));
        }
    }

    /** @return iterable<string, array{list<string|int>, mixed}> */
    public static function alteredPaymentFields(): iterable
    {
        yield 'entry does not exist' => [['accounting_payments', 0, 'entry_id'], 999999];
        yield 'revision differs' => [['accounting_payments', 0, 'entry_revision'], 2];
        yield 'amount differs' => [['accounting_payments', 0, 'amount_minor_units'], 201];
        yield 'review differs' => [['accounting_payments', 0, 'review_status'], 'confirmed'];
        yield 'source hash differs' => [['accounting_payments', 0, 'source_sha256'], str_repeat('a', 64)];
        yield 'sign basis swapped' => [['accounting_payments', 0, 'amount_basis'], 'bank_movement'];
        yield 'unit metadata differs' => [['accounting_payments', 0, 'metadata', 'eigentuemer_id'], 999];
        yield 'booking metadata differs' => [['accounting_payments', 0, 'metadata', 'datum'], '2024-06-02'];
        yield 'category metadata differs' => [['accounting_payments', 0, 'metadata', 'hauptkategorie_id'], 999];
        yield 'source does not exist' => [['accounting_payments', 0, 'metadata', 'id'], 999999];
        yield 'foreign HGA WEG' => [['weg_id'], 999];
    }

    public function testDuplicateCanonicalEntryCannotEnterSnapshot(): void
    {
        [$service, $period, $payload] = $this->fixture();
        $payload['accounting_payments'][] = $payload['accounting_payments'][0];
        $this->expectException(\DomainException::class);
        $service->capture($period, $payload, ['source' => 'synthetic_test']);
    }

    public function testEntryFromForeignWegCannotBeCaptured(): void
    {
        [$service, $period, $payload, $entry, $manager] = $this->fixture();
        $foreign = (new Weg())->setBezeichnung('Foreign')->setAdresse('Foreign');
        $manager->persist($foreign);
        $manager->flush();
        (new \ReflectionProperty($entry, 'weg'))->setValue($entry, $foreign);
        $manager->flush();
        $this->expectException(\DomainException::class);
        $service->capture($period, $payload, ['source' => 'synthetic_test']);
    }

    public function testChangedCurrentSourceCannotBeHiddenBehindAnOldMapping(): void
    {
        [$service, $period, $payload, , $manager] = $this->fixture();
        $source = $manager->find(Zahlung::class, $payload['accounting_payments'][0]['metadata']['id']);
        self::assertInstanceOf(Zahlung::class, $source);
        $source->setBetrag('-9.00');
        $manager->flush();
        $this->expectException(\DomainException::class);
        $service->capture($period, $payload, ['source' => 'synthetic_test']);
    }

    /** @return array{AccountingHgaInputSnapshotService, AccountingPeriod, array<string, mixed>, AccountingEntry, EntityManager} */
    private function fixture(): array
    {
        $configuration = ORMSetup::createAttributeMetadataConfig([\dirname(__DIR__, 3) . '/src/Entity'], true);
        $configuration->enableNativeLazyObjects(true);
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy());
        // Service repositories expect a ManagerRegistry, as in the application container.
        $registry = $this->createMock(ManagerRegistry::class);
        $configuration->setRepositoryFactory(new ContainerRepositoryFactory(new RepositoryContainer($registry)));
        $manager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $configuration);
        $registry->method('getManagerForClass')->willReturn($manager);
        (new SchemaTool($manager))->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $weg = (new Weg())->setBezeichnung('Synthetic')->setAdresse('Synthetic');
        $actor = (new User())->setEmail('capture@example.invalid')->setPassword('synthetic-hash');
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        $sourcePeriod = new AccountingPeriod($weg, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31'));
        $source = (new Zahlung())->setBetrag('-1.00')->setDatum(new \DateTime('2024-06-01'))->setBezeichnung('Synthetic amended source')->setAbrechnungsjahrZuordnung(2024);
        $entry = new AccountingEntry($weg, $sourcePeriod, Money::fromMinorUnits(200), AccountingCategory::OperatingCost, AccountingEntryType::Expense, new \DateTimeImmutable('2024-06-01'), null, null, null, 'legacy_zahlung', null, new \DateTimeImmutable());
        foreach ([$weg, $actor, $period, $sourcePeriod, $source, $entry] as $entity) {
            $manager->persist($entity);
        }
        $manager->flush();
        // Fingerprints use persisted values; SQLite returns DECIMAL -1.00 as -1.
        $manager->refresh($source);
        $hash = LegacyBackfillSourceFingerprint::payment($source, null, null, []);
        $manager->persist(new LegacyWegAssignment(LegacyWegSource::Zahlung, (int) $source->getId(), $weg));
        $manager->persist(new LegacySourceMapping(LegacyWegSource::Zahlung, (int) $source->getId(), $hash, $weg, $entry, LegacyAccountingTargetRole::PaymentOrigin, 'payment:synthetic', $actor, new \DateTimeImmutable()));
        $manager->flush();
        $metadata = $manager->getConnection()->fetchAssociative('SELECT * FROM zahlung WHERE id = ?', [$source->getId()]);
        self::assertIsArray($metadata);
        unset($metadata['betrag']);
        $payload = ['weg_id' => $weg->getId(), 'year' => 2025, 'accounting_payments' => [['entry_id' => $entry->getId(), 'entry_revision' => $entry->getRevision(), 'amount_minor_units' => 200, 'review_status' => 'proposed', 'source_sha256' => $hash, 'amount_basis' => 'cost_from_bank_movement', 'metadata' => $metadata]], 'tables' => []];
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($actor);
        $memberships = $this->createMock(WegMembershipRecordRepository::class);
        $memberships->method('forUserAndWeg')->willReturn(new WegMembershipRecord($actor, $weg, [WegMembershipRole::Accountant]));
        $service = new AccountingHgaInputSnapshotService($manager, $security, new WegMembershipAccess($security, $memberships));

        return [$service, $period, $payload, $entry, $manager];
    }
}
