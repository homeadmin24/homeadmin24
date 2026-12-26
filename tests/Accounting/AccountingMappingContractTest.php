<?php

declare(strict_types=1);

namespace App\Tests\Accounting;

use App\Command\LegacyBackfillPreviewCommand;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryEvidence;
use App\Entity\Accounting\AccountingEntryInvoiceLink;
use App\Entity\Accounting\AccountingEntryPaymentAllocation;
use App\Entity\Accounting\AccountingEntryRevision;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\DocumentVersion;
use App\Entity\Accounting\EvidenceReference;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\AiQueryResponse;
use App\Entity\WegMembershipRecord;
use App\Security\WegMembershipAccess;
use Doctrine\Bundle\DoctrineBundle\Mapping\MappingDriver;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\Persistence\Mapping\Driver\MappingDriverChain;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class AccountingMappingContractTest extends KernelTestCase
{
    private static ?string $previousDatabaseUrl = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$previousDatabaseUrl = getenv('DATABASE_URL') ?: null;
        putenv('DATABASE_URL=sqlite:///:memory:');
        $_ENV['DATABASE_URL'] = 'sqlite:///:memory:';
        $_SERVER['DATABASE_URL'] = 'sqlite:///:memory:';
    }

    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();
        if (null === self::$previousDatabaseUrl) {
            putenv('DATABASE_URL');
            unset($_ENV['DATABASE_URL'], $_SERVER['DATABASE_URL']);

            return;
        }

        putenv('DATABASE_URL=' . self::$previousDatabaseUrl);
        $_ENV['DATABASE_URL'] = self::$previousDatabaseUrl;
        $_SERVER['DATABASE_URL'] = self::$previousDatabaseUrl;
    }

    public function testAllMappedEntitiesAreDiscoveredAndTenantAccessIsWiredAsAService(): void
    {
        self::bootKernel();

        $manager = static::getContainer()->get('doctrine')->getManager();
        $driver = $manager->getConfiguration()->getMetadataDriverImpl();
        $metadataNames = array_map(
            static fn ($metadata): string => $metadata->getName(),
            $manager->getMetadataFactory()->getAllMetadata(),
        );

        self::assertContains(WegMembershipRecord::class, $metadataNames);
        self::assertContains(AiQueryResponse::class, $metadataNames);
        self::assertContains(AccountingPeriod::class, $metadataNames);
        self::assertContains(AccountingEntry::class, $metadataNames);
        self::assertContains(AccountingEntryRevision::class, $metadataNames);
        self::assertContains(AccountingEntryInvoiceLink::class, $metadataNames);
        self::assertContains(LegacySourceMapping::class, $metadataNames);
        self::assertContains(DocumentVersion::class, $metadataNames);
        self::assertContains(EvidenceReference::class, $metadataNames);
        self::assertContains(AccountingEntryEvidence::class, $metadataNames);
        self::assertContains(AccountingEntryPaymentAllocation::class, $metadataNames);
        self::assertInstanceOf(MappingDriver::class, $driver);
        self::assertInstanceOf(MappingDriverChain::class, $driver->getDriver());
        self::assertArrayHasKey('App\\Entity\\Accounting', $driver->getDriver()->getDrivers());
        self::assertInstanceOf(WegMembershipAccess::class, static::getContainer()->get(WegMembershipAccess::class));
        self::assertInstanceOf(LegacyBackfillPreviewCommand::class, static::getContainer()->get(LegacyBackfillPreviewCommand::class));
        self::assertFalse(static::getContainer()->has(AiQueryResponse::class), 'ORM entities must not be registered as autowired services.');
        self::assertFalse(static::getContainer()->has(AccountingPeriod::class), 'Accounting entities must not be registered as autowired services.');
        self::assertFalse(static::getContainer()->has(AccountingEntry::class), 'Accounting entities must not be registered as autowired services.');
    }

    public function testEveryEntityAttributeUnderTheMappedNamespaceIsDiscovered(): void
    {
        self::bootKernel();

        $manager = static::getContainer()->get('doctrine')->getManager();
        $metadataNames = array_map(
            static fn ($metadata): string => $metadata->getName(),
            $manager->getMetadataFactory()->getAllMetadata(),
        );
        $entityDirectory = \dirname(__DIR__, 2) . '/src/Entity';
        $entityNames = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($entityDirectory)) as $file) {
            if (!$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }
            $relativeClass = mb_substr($file->getPathname(), mb_strlen($entityDirectory) + 1, -4);
            $className = 'App\\Entity\\' . str_replace(\DIRECTORY_SEPARATOR, '\\', $relativeClass);
            if (!class_exists($className)) {
                continue;
            }

            if ([] !== (new \ReflectionClass($className))->getAttributes(Entity::class)) {
                $entityNames[] = $className;
            }
        }

        self::assertNotEmpty($entityNames);
        self::assertSame([], array_values(array_diff($entityNames, $metadataNames)));
    }
}
