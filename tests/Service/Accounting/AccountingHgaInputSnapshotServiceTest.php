<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting;

use App\Accounting\Value\WegMembershipRole;
use App\Entity\Accounting\AccountingHgaInputSnapshot;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegMembershipRecord;
use App\Repository\WegMembershipRecordRepository;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\AccountingHgaInputSnapshotService;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class AccountingHgaInputSnapshotServiceTest extends TestCase
{
    public function testRepeatedCaptureReusesSnapshotAndChangedProvenanceCreatesNewVersion(): void
    {
        [$manager, $service, $period] = $this->fixture();
        $one = $service->capture($period, ['tables' => ['advance' => ['amount' => '3420.00']]], ['source_sha256' => 'a'], 'synthetic-v1');
        $repeat = $service->capture($period, ['tables' => ['advance' => ['amount' => '3420.00']]], ['source_sha256' => 'a'], 'synthetic-v1');
        self::assertSame($one->getId(), $repeat->getId());
        self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM accounting_hga_input_snapshot'));
        $changed = $service->capture($period, ['tables' => ['advance' => ['amount' => '3420.00']]], ['source_sha256' => 'b'], 'synthetic-v1');
        self::assertNotSame($one->getId(), $changed->getId());
        self::assertSame(2, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM accounting_hga_input_snapshot'));
        $manager->clear();
        $read = $manager->find(AccountingHgaInputSnapshot::class, $one->getId());
        self::assertInstanceOf(AccountingHgaInputSnapshot::class, $read);
        self::assertSame('3420.00', $read->getPayload()['tables']['advance']['amount']);
        self::assertSame(['source_sha256' => 'a'], $read->getProvenance());
    }

    public function testCaptureWithoutMembershipIsRejectedBeforePersistingSnapshot(): void
    {
        [$manager, $service, $period] = $this->fixture(false);
        try {
            $service->capture($period, ['tables' => []], ['source' => 'synthetic'], 'synthetic-v1');
            self::fail('Missing membership must reject capture.');
        } catch (AccessDeniedException) {
            self::assertSame(0, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM accounting_hga_input_snapshot'));
        }
    }

    /** @return array{EntityManager, AccountingHgaInputSnapshotService, AccountingPeriod} */
    private function fixture(bool $hasMembership = true): array
    {
        $configuration = ORMSetup::createAttributeMetadataConfig([\dirname(__DIR__, 3) . '/src/Entity'], true);
        $configuration->enableNativeLazyObjects(true);
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy());
        $manager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration), $configuration);
        (new SchemaTool($manager))->createSchema(array_map($manager->getClassMetadata(...), [Weg::class, User::class, AccountingPeriod::class, AccountingHgaInputSnapshot::class]));
        $weg = (new Weg())->setBezeichnung('Synthetic WEG')->setAdresse('Synthetic address');
        $user = (new User())->setEmail('hga-snapshot@example.invalid')->setPassword('synthetic-hash');
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        $manager->persist($weg);
        $manager->persist($user);
        $manager->persist($period);
        $manager->flush();
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $memberships = $this->createMock(WegMembershipRecordRepository::class);
        $memberships->method('forUserAndWeg')->willReturn($hasMembership ? new WegMembershipRecord($user, $weg, [WegMembershipRole::Accountant]) : null);
        $service = new AccountingHgaInputSnapshotService($manager, $security, new WegMembershipAccess($security, $memberships));

        return [$manager, $service, $period];
    }
}
