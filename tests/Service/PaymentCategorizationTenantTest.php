<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Accounting\Value\LegacyWegSource;
use App\Entity\Dienstleister;
use App\Entity\KategorisierungCorrection;
use App\Entity\Kostenkonto;
use App\Entity\LegacyWegAssignment;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegEinheit;
use App\Entity\Zahlung;
use App\Entity\Zahlungskategorie;
use App\Repository\KategorisierungCorrectionRepository;
use App\Repository\KostenkontoRepository;
use App\Repository\KostenkontoVorschlagRepository;
use App\Repository\ZahlungRepository;
use App\Repository\ZahlungskategorieRepository;
use App\Service\OllamaService;
use App\Service\ZahlungKategorisierungService;
use App\Tests\Support\RepositoryContainer;
use Doctrine\Bundle\DoctrineBundle\Repository\ContainerRepositoryFactory;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class PaymentCategorizationTenantTest extends TestCase
{
    private EntityManager $manager;
    private ManagerRegistry $registry;

    protected function setUp(): void
    {
        $config = ORMSetup::createAttributeMetadataConfig([\dirname(__DIR__, 2) . '/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $registry = $this->createMock(ManagerRegistry::class);
        $config->setRepositoryFactory(new ContainerRepositoryFactory(new RepositoryContainer($registry)));
        $this->manager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
        (new SchemaTool($this->manager))->createSchema($this->manager->getMetadataFactory()->getAllMetadata());
        $registry->method('getManagerForClass')->willReturn($this->manager);
        $this->registry = $registry;
    }

    public function testOwnerIsOnlyMatchedInsideThePaymentWeg(): void
    {
        [$ownWeg, $foreignWeg] = [$this->weg('A'), $this->weg('B')];
        $foreignUnit = $this->unit($foreignWeg, 'Synthetic Owner');
        $this->manager->persist($foreignUnit);
        $this->manager->flush();

        $payment = $this->ownerPayment();
        $this->service()->kategorisieren($payment, $ownWeg);
        self::assertNull($payment->getEigentuemer(), 'A unit of another WEG must never be assigned.');

        $ownUnit = $this->unit($ownWeg, 'Synthetic Owner');
        $this->manager->persist($ownUnit);
        $this->manager->flush();
        $this->service()->kategorisieren($payment, $ownWeg);
        self::assertSame($ownUnit, $payment->getEigentuemer());
    }

    public function testUnpersistedWegIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service()->kategorisieren($this->ownerPayment(), new Weg());
    }

    public function testCorrectionsOfOtherOrUnassignedPaymentsAreNotUsedAsExamples(): void
    {
        [$ownWeg, $foreignWeg] = [$this->weg('A'), $this->weg('B')];
        $own = $this->correction($ownWeg);
        $foreign = $this->correction($foreignWeg);
        $this->correction(null);
        $repository = new KategorisierungCorrectionRepository($this->registry);

        self::assertSame([$own], $repository->findByPartnerPattern($ownWeg, 'Synthetic'));
        self::assertSame([$foreign], $repository->findByPartnerPattern($foreignWeg, 'Synthetic'));
    }

    private function service(): ZahlungKategorisierungService
    {
        $categories = $this->createMock(ZahlungskategorieRepository::class);
        $categories->method('findOneBy')->willReturn((new Zahlungskategorie())->setName(Zahlungskategorie::NAME_HAUSGELD_ZAHLUNG));

        return new ZahlungKategorisierungService(
            $categories,
            $this->createMock(KostenkontoRepository::class),
            $this->manager,
            new ZahlungRepository($this->registry),
            new KategorisierungCorrectionRepository($this->registry),
            $this->createMock(OllamaService::class),
            new NullLogger(),
            new KostenkontoVorschlagRepository($this->registry),
        );
    }

    private function ownerPayment(): Zahlung
    {
        $partner = (new Dienstleister())->setBezeichnung('Synthetic Owner')->setArtDienstleister('Eigentümer');

        return (new Zahlung())->setBezeichnung('Hausgeld')->setBetrag('100.00')->setDatum(new \DateTime('2025-06-01'))->setDienstleister($partner);
    }

    private function weg(string $name): Weg
    {
        $weg = (new Weg())->setBezeichnung('Synthetic ' . $name)->setAdresse($name);
        $this->manager->persist($weg);
        $this->manager->flush();

        return $weg;
    }

    private function unit(Weg $weg, string $owner): WegEinheit
    {
        return (new WegEinheit())->setWeg($weg)->setNummer('0001')->setBezeichnung('Synthetic unit')->setHauptwohneinheit(true)->setMiteigentuemer($owner)->setMiteigentumsanteile('100/1000');
    }

    private function correction(?Weg $weg): KategorisierungCorrection
    {
        $payment = (new Zahlung())->setBezeichnung('Synthetic')->setBetrag('-1.00')->setDatum(new \DateTime('2025-06-01'));
        $account = (new Kostenkonto())->setNummer(uniqid())->setBezeichnung('Synthetic');
        $category = (new Zahlungskategorie())->setName(uniqid())->setIstPositiverBetrag(false);
        $user = (new User())->setEmail(uniqid() . '@example.invalid')->setPassword('synthetic-hash');
        $correction = (new KategorisierungCorrection())->setZahlung($payment)->setActualKostenkonto($account)->setActualKategorie($category)
            ->setCorrectionType('user_override')->setZahlungBezeichnung('Synthetic')->setZahlungPartner('Synthetic partner')
            ->setZahlungBetrag('-1.00')->setZahlungDatum(new \DateTime('2025-06-01'))->setCreatedAt(new \DateTime())->setCreatedBy($user);
        foreach ([$payment, $account, $category, $user, $correction] as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();
        if (null !== $weg) {
            $this->manager->persist(new LegacyWegAssignment(LegacyWegSource::Zahlung, (int) $payment->getId(), $weg));
            $this->manager->flush();
        }

        return $correction;
    }
}
