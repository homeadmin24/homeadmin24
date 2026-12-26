<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Accounting\Value\EntryKind;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\WegMembershipRole;
use App\Controller\AbrechnungsperiodeVorschauController;
use App\Entity\Accounting\AccountingHgaInputSnapshot;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\KategorisierungsTyp;
use App\Entity\Kostenkonto;
use App\Entity\LegacyWegAssignment;
use App\Entity\Umlageschluessel;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegEinheit;
use App\Entity\WegMembershipRecord;
use App\Entity\WegWirtschaftsplanConfig;
use App\Entity\Zahlung;
use App\Service\Accounting\PeriodTakeoverService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/** Uses the page on an in-memory database: what is missing, creating a version, and who may do it. */
final class AbrechnungsperiodeVorschauTest extends KernelTestCase
{
    /**
     * @runInSeparateProcess
     *
     * @preserveGlobalState disabled
     */
    public function testAVersionIsCreatedOnlyFromCompleteEntries(): void
    {
        foreach (['DATABASE_URL' => 'sqlite:///:memory:', 'AI_ENABLED' => 'false'] as $name => $value) {
            putenv($name . '=' . $value);
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
        self::bootKernel();
        $manager = $this->manager();
        self::assertTrue($manager->getConnection()->getParams()['memory'] ?? false);
        foreach ((new SchemaTool($manager))->getCreateSchemaSql($manager->getMetadataFactory()->getAllMetadata()) as $statement) {
            // Keeps the notation of an amount as in MySQL.
            $manager->getConnection()->executeStatement((string) preg_replace('/NUMERIC\(10, 2\)/', 'VARCHAR(12)', $statement));
        }

        $weg = (new Weg())->setBezeichnung('Synthetic WEG')->setAdresse('Synthetic address');
        $weg->addEinheit((new WegEinheit())->setNummer('0001')->setBezeichnung('Synthetic unit')->setHauptwohneinheit(true)->setMiteigentuemer('Synthetic owner')->setMieter('Synthetic tenant')->setMiteigentumsanteile('1000/1000'));
        $key = (new Umlageschluessel())->setSchluessel('05*')->setBezeichnung('MEA')->setGesamtumlage('1.000,000');
        $account = (new Kostenkonto())->setNummer('050400')->setBezeichnung('Bankgebühren')->setKategorisierungsTyp(KategorisierungsTyp::NICHT_UMLAGEFAEHIG)->setUmlageschluessel($key);
        $users = [];
        foreach (['accountant', 'viewer', 'stranger'] as $name) {
            $users[$name] = (new User())->setEmail($name . '@example.test')->setPassword('unused')->setFirstName('A')->setLastName($name);
        }
        $current = new AccountingPeriod($weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        $previous = new AccountingPeriod($weg, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31'));
        // Paid in 2025 but assigned to 2024: the owner statement 2025 counts it, its entry belongs to 2024.
        $cost = (new Zahlung())->setDatum(new \DateTime('2025-06-01'))->setBezeichnung('Bank')->setBetrag('-100.00')->setKostenkonto($account);
        $late = (new Zahlung())->setDatum(new \DateTime('2025-01-05'))->setBezeichnung('Bank')->setBetrag('-23.45')->setKostenkonto($account)->setAbrechnungsjahrZuordnung(2024);
        $old = (new Zahlung())->setDatum(new \DateTime('2024-03-01'))->setBezeichnung('Bank')->setBetrag('-7.00')->setKostenkonto($account);
        $this->save($weg, ...$weg->getEinheiten(), ...array_values($users), ...[$key, $account, $current, $previous, $cost, $late, $old, new WegWirtschaftsplanConfig($weg, 2025, []), new WegWirtschaftsplanConfig($weg, 2026, [])]);
        $this->save(new WegMembershipRecord($users['accountant'], $weg, [WegMembershipRole::Accountant]), new WegMembershipRecord($users['viewer'], $weg, [WegMembershipRole::Viewer]));
        foreach ([$cost, $late, $old] as $payment) {
            $this->save(new LegacyWegAssignment(LegacyWegSource::Zahlung, (int) $payment->getId(), $weg));
        }
        $this->login($users['accountant']);

        $page = $this->page($current);
        self::assertStringContainsString('Was noch fehlt', $page);
        self::assertStringContainsString('Abrechnungsjahr 2024', $page);
        self::assertStringContainsString('Abrechnungsjahr 2025', $page);
        self::assertStringNotContainsString('Vorschau erzeugen', $page);
        $this->create($current);
        self::assertStringContainsString('Es fehlen noch Buchungen', $this->page($current));
        self::assertSame(0, $this->stored());

        // The unrelated payment of 2024 is not needed for 2025.
        $takeover = self::getContainer()->get(PeriodTakeoverService::class);
        self::assertInstanceOf(PeriodTakeoverService::class, $takeover);
        $takeover->take($current, [(int) $cost->getId() => EntryKind::Cost], []);
        $takeover->take($previous, [(int) $late->getId() => EntryKind::Cost], []);
        self::assertStringContainsString('Vorschau erzeugen', $this->page($current));
        $this->create($current, 'wrong');
        self::assertSame(0, $this->stored());
        $this->page($current);

        $this->create($current);
        $page = $this->page($current);
        self::assertStringContainsString('Die Vorschau wurde erzeugt.', $page);
        self::assertStringContainsString('/abrechnung/accounting/1/0001/mieter', $page);
        self::assertStringContainsString('Enthält 2 Buchungen', $page);
        self::assertStringContainsString('Buchungen noch nicht geprüft', $page);
        $this->create($current);
        self::assertStringContainsString('schon als Version 1 gespeichert', $this->page($current));
        self::assertSame(1, $this->stored());

        // A changed payment has to be updated first, the stored version stays.
        $this->save($cost->setBetrag('-110.00'));
        self::assertStringContainsString('Nach der Übernahme geändert', $this->page($current));
        $takeover->refresh($current, [(int) $cost->getId()]);
        $this->create($current);
        self::assertSame(2, $this->stored());

        // A version that cannot be calculated is not kept.
        $manager->getConnection()->executeStatement("UPDATE weg_einheit SET miteigentumsanteile = 'unbekannt'");
        $this->create($current);
        self::assertStringContainsString('Es wurde nichts gespeichert.', $this->page($current));
        self::assertSame(2, $this->stored());

        $this->login($users['viewer']);
        self::assertStringNotContainsString('Vorschau erzeugen', $this->page($current));
        $this->assertDenied(fn () => $this->create($current));
        $this->login($users['stranger']);
        $this->assertDenied(fn () => $this->page($current));
    }

    private function page(AccountingPeriod $period): string
    {
        return (string) $this->controller()->index($period)->getContent();
    }

    private function create(AccountingPeriod $period, ?string $token = null): void
    {
        $tokens = self::getContainer()->get(CsrfTokenManagerInterface::class);
        self::assertInstanceOf(CsrfTokenManagerInterface::class, $tokens);
        $request = new Request(request: ['_token' => $token ?? $tokens->getToken('abrechnungsperiode_' . $period->getId())->getValue()]);
        $this->controller()->create($request, $period, new NullLogger());
    }

    private function assertDenied(\Closure $action): void
    {
        try {
            $action();
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);

            return;
        }
        self::fail('Access must be denied.');
    }

    private function login(User $user): void
    {
        $requests = self::getContainer()->get(RequestStack::class);
        $tokens = self::getContainer()->get(TokenStorageInterface::class);
        self::assertInstanceOf(RequestStack::class, $requests);
        self::assertInstanceOf(TokenStorageInterface::class, $tokens);
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requests->push($request);
        $tokens->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function stored(): int
    {
        return $this->manager()->getRepository(AccountingHgaInputSnapshot::class)->count([]);
    }

    private function controller(): AbrechnungsperiodeVorschauController
    {
        $controller = self::getContainer()->get(AbrechnungsperiodeVorschauController::class);
        self::assertInstanceOf(AbrechnungsperiodeVorschauController::class, $controller);

        return $controller;
    }

    private function manager(): EntityManagerInterface
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }

    private function save(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->manager()->persist($entity);
        }
        $this->manager()->flush();
    }
}
