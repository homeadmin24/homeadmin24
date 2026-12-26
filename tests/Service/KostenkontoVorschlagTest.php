<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\ReviewStatus;
use App\Entity\Dienstleister;
use App\Entity\KategorisierungCorrection;
use App\Entity\KategorisierungsTyp;
use App\Entity\Kostenkonto;
use App\Entity\KostenkontoVorschlag;
use App\Entity\LegacyWegAssignment;
use App\Entity\User;
use App\Entity\Weg;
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

final class KostenkontoVorschlagTest extends TestCase
{
    private EntityManager $manager;
    private ManagerRegistry $registry;
    private Weg $weg;
    private User $user;
    private Dienstleister $partner;
    private Kostenkonto $account;

    /** @var list<array<array-key, mixed>> */
    private array $aiCalls = [];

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

        $this->weg = (new Weg())->setBezeichnung('Synthetic')->setAdresse('Synthetic');
        $this->user = (new User())->setEmail('synthetic@example.invalid')->setPassword('synthetic-hash');
        $this->partner = (new Dienstleister())->setBezeichnung('Synthetic Partner')->setArtDienstleister('Synthetic');
        $this->account = $this->account('900001');
        foreach ([$this->weg, $this->user, $this->partner] as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();
    }

    public function testPaymentWithPartnerGetsASuggestionWithHistoryOfItsOwnWeg(): void
    {
        $foreignWeg = (new Weg())->setBezeichnung('Other')->setAdresse('Other');
        $this->manager->persist($foreignWeg);
        $this->manager->flush();
        $this->payment('own history', $this->weg, $this->account);
        $this->payment('foreign history', $foreignWeg, $this->account);
        $this->payment('unassigned history', null, $this->account);
        $this->payment('too old', $this->weg, $this->account, '-2 years');
        $payment = $this->payment('unclear', $this->weg);

        self::assertFalse($this->service()->kategorisieren($payment, $this->weg));
        $this->manager->flush();
        $this->manager->refresh($payment);

        self::assertNull($payment->getKostenkonto(), 'AI must not write the account.');
        self::assertCount(1, $this->aiCalls);
        self::assertSame([[
            'date' => new \DateTime('-1 month')->format('Y-m-d'), 'purpose' => 'own history', 'partner' => 'Synthetic Partner',
            'amount' => '-10.50', 'kategorie' => '900001 - Synthetic',
        ]], $this->aiCalls[0]);
        $open = $this->suggestions()->openByZahlungId([$payment]);
        self::assertSame([$payment->getId()], array_keys($open));
        self::assertSame($this->account, $open[$payment->getId()]->getKostenkonto());

        $this->service()->kategorisieren($payment, $this->weg);
        self::assertCount(1, $this->aiCalls, 'An open suggestion is not requested again.');
    }

    public function testConfirmationWritesTheAccountOnceAndRecordsWhoDecided(): void
    {
        $this->account->setKategorisierungsTyp(KategorisierungsTyp::RUECKLAGENZUFUEHRUNG);
        $suggestion = $this->suggestion();
        $payment = $suggestion->getZahlung();
        $this->service()->bestaetigeVorschlag($suggestion, $this->user);
        $this->manager->flush();
        $this->manager->refresh($payment);
        $this->manager->refresh($suggestion);

        self::assertSame($this->account, $payment->getKostenkonto());
        self::assertSame('ruecklage', $payment->getBankkontoTyp());
        self::assertSame(ReviewStatus::Confirmed, $suggestion->getStatus());
        self::assertSame($this->user, $suggestion->getDecidedBy());
        self::assertNotNull($suggestion->getDecidedAt());
        self::assertSame([], $this->suggestions()->openByZahlungId([$payment]));

        $payment->setKostenkonto(null);
        $this->expectException(\DomainException::class);
        $this->service()->bestaetigeVorschlag($suggestion, $this->user);
    }

    public function testRejectedAccountIsNotSuggestedAgain(): void
    {
        $suggestion = $this->suggestion();
        $suggestion->reject($this->user);
        $this->manager->flush();
        $this->service()->kategorisieren($suggestion->getZahlung(), $this->weg);
        $this->manager->flush();

        self::assertNull($suggestion->getZahlung()->getKostenkonto());
        self::assertCount(1, $this->suggestions()->findAll());
    }

    public function testManuallyChosenAccountIsNeverOverwritten(): void
    {
        $suggestion = $this->suggestion();
        $manual = $this->account('900002');
        $suggestion->getZahlung()->setKostenkonto($manual);

        try {
            $this->service()->bestaetigeVorschlag($suggestion, $this->user);
            self::fail('Confirmation must be refused.');
        } catch (\DomainException) {
            self::assertSame($manual, $suggestion->getZahlung()->getKostenkonto());
            self::assertSame(ReviewStatus::Proposed, $suggestion->getStatus());
        }
    }

    public function testInactiveOrDisallowedAccountsAreNeitherSuggestedNorConfirmed(): void
    {
        $suggestion = $this->suggestion();
        $category = (new Zahlungskategorie())->setName('Synthetic')->setIstPositiverBetrag(false)->setFieldConfig(['kostenkonto_filter' => ['999999']]);
        $this->manager->persist($category);
        $suggestion->getZahlung()->setHauptkategorie($category);
        $this->assertRefused($suggestion);

        $suggestion->getZahlung()->setHauptkategorie(null);
        $this->account->setIsActive(false);
        $this->assertRefused($suggestion);

        $payment = $this->payment('unclear', $this->weg);
        $this->service()->kategorisieren($payment, $this->weg);
        $this->manager->flush();
        self::assertSame([], $this->suggestions()->openByZahlungId([$payment]));
    }

    public function testLearningExamplesUseTheFieldsOfThePrompt(): void
    {
        $category = (new Zahlungskategorie())->setName('Synthetic')->setIstPositiverBetrag(false);
        $this->manager->persist($category);
        $payment = $this->payment('corrected', $this->weg, $this->account);
        $correction = (new KategorisierungCorrection())->setZahlung($payment)->setActualKostenkonto($this->account)->setActualKategorie($category)
            ->setSuggestedKostenkonto($this->account('900002'))->setCorrectionType('user_override')->setZahlungBezeichnung('corrected')
            ->setZahlungPartner('Synthetic Partner')->setZahlungBetrag('-10.50')->setZahlungDatum(new \DateTime())->setCreatedBy($this->user);
        $this->manager->persist($correction);
        $this->manager->flush();

        $examples = (new \ReflectionMethod(ZahlungKategorisierungService::class, 'getLearningExamples'))->invoke($this->service(), $payment, $this->weg);
        $ollama = (new \ReflectionClass(OllamaService::class))->newInstanceWithoutConstructor();
        $prompt = (new \ReflectionMethod(OllamaService::class, 'formatLearningExamples'))->invoke($ollama, $examples);
        self::assertStringContainsString('"corrected" bei "Synthetic Partner" (-10.50 EUR) → 900001 - Synthetic (korrigiert von 900002)', $prompt);

        $history = (new \ReflectionMethod(ZahlungKategorisierungService::class, 'getHistoricalPayments'))->invoke($this->service(), $this->payment('unclear', $this->weg), $this->weg);
        $prompt = (new \ReflectionMethod(OllamaService::class, 'formatHistoricalData'))->invoke($ollama, $history);
        self::assertStringContainsString('"corrected" bei "Synthetic Partner" (-10.50 EUR) → 900001 - Synthetic', $prompt);
    }

    private function assertRefused(KostenkontoVorschlag $suggestion): void
    {
        try {
            $this->service()->bestaetigeVorschlag($suggestion, $this->user);
            self::fail('Confirmation must be refused.');
        } catch (\DomainException) {
            self::assertNull($suggestion->getZahlung()->getKostenkonto());
        }
    }

    private function service(): ZahlungKategorisierungService
    {
        $ai = $this->createMock(OllamaService::class);
        $ai->method('isEnabled')->willReturn(true);
        $ai->method('suggestKostenkonto')->willReturnCallback(function (string $text, string $partner, float $amount, array $history): array {
            $this->aiCalls[] = $history;

            return ['kostenkonto' => '900001', 'confidence' => 0.8, 'reasoning' => 'Synthetic reason'];
        });

        return new ZahlungKategorisierungService(
            $this->createMock(ZahlungskategorieRepository::class),
            new KostenkontoRepository($this->registry),
            $this->manager,
            new ZahlungRepository($this->registry),
            new KategorisierungCorrectionRepository($this->registry),
            $ai,
            new NullLogger(),
            $this->suggestions(),
            true,
        );
    }

    private function suggestions(): KostenkontoVorschlagRepository
    {
        return new KostenkontoVorschlagRepository($this->registry);
    }

    private function suggestion(): KostenkontoVorschlag
    {
        $suggestion = new KostenkontoVorschlag($this->payment('unclear', $this->weg), $this->account, 0.8, 'Synthetic reason');
        $this->manager->persist($suggestion);
        $this->manager->flush();

        return $suggestion;
    }

    private function account(string $number): Kostenkonto
    {
        $account = (new Kostenkonto())->setNummer($number)->setBezeichnung('Synthetic')->setIsActive(true);
        $this->manager->persist($account);
        $this->manager->flush();

        return $account;
    }

    private function payment(string $text, ?Weg $weg, ?Kostenkonto $account = null, string $date = '-1 month'): Zahlung
    {
        $payment = (new Zahlung())->setBezeichnung($text)->setBetrag('-10.50')->setDatum(new \DateTime($date))->setDienstleister($this->partner)->setKostenkonto($account);
        $this->manager->persist($payment);
        $this->manager->flush();
        if (null !== $weg) {
            $this->manager->persist(new LegacyWegAssignment(LegacyWegSource::Zahlung, (int) $payment->getId(), $weg));
            $this->manager->flush();
        }

        return $payment;
    }
}
