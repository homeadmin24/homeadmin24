<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Accounting\Value\WegMembershipRole;
use App\Controller\CanonicalHgaController;
use App\Entity\Accounting\AccountingHgaInputSnapshot;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegEinheit;
use App\Entity\WegMembershipRecord;
use App\Entity\WegWirtschaftsplanConfig;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** Serves the stored preview from an in-memory database, for owners and for tenants. */
final class CanonicalHgaPreviewTest extends KernelTestCase
{
    /**
     * @runInSeparateProcess
     *
     * @preserveGlobalState disabled
     */
    public function testOwnerAndTenantPreviewAreServedOnlyToMembers(): void
    {
        foreach (['DATABASE_URL' => 'sqlite:///:memory:', 'AI_ENABLED' => 'false'] as $name => $value) {
            putenv($name . '=' . $value);
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        self::assertTrue($manager->getConnection()->getParams()['memory'] ?? false);
        (new SchemaTool($manager))->createSchema($manager->getMetadataFactory()->getAllMetadata());

        $weg = (new Weg())->setBezeichnung('Synthetic WEG')->setAdresse('Synthetic address');
        $weg->addEinheit((new WegEinheit())->setNummer('0001')->setBezeichnung('Synthetic unit')->setHauptwohneinheit(true)->setMiteigentuemer('Synthetic owner')->setMieter('Synthetic tenant')->setMiteigentumsanteile('1000/1000'));
        $member = (new User())->setEmail('member@example.test')->setPassword('unused')->setFirstName('A')->setLastName('Member');
        $stranger = (new User())->setEmail('stranger@example.test')->setPassword('unused')->setFirstName('A')->setLastName('Stranger');
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        foreach ([$weg, ...$weg->getEinheiten(), $member, $stranger, $period, new WegMembershipRecord($member, $weg, [WegMembershipRole::Accountant])] as $entity) {
            $manager->persist($entity);
        }
        foreach ([2025, 2026] as $year) {
            $manager->persist(new WegWirtschaftsplanConfig($weg, $year, []));
        }
        $manager->flush();
        $tables = [];
        foreach (['weg', 'weg_einheit', 'weg_wirtschaftsplan_config'] as $table) {
            $tables[$table] = $manager->getConnection()->fetchAllAssociative('SELECT * FROM ' . $table);
        }
        $snapshot = new AccountingHgaInputSnapshot($period, 'hga-input-v1', ['weg_id' => $weg->getId(), 'year' => 2025, 'tables' => $tables, 'accounting_payments' => [], 'blockers' => []], ['source' => 'synthetic'], $member, new \DateTimeImmutable());
        $manager->persist($snapshot);
        $manager->flush();
        $id = (int) $snapshot->getId();

        $controller = self::getContainer()->get(CanonicalHgaController::class);
        $tokens = self::getContainer()->get(TokenStorageInterface::class);
        $requests = self::getContainer()->get(RequestStack::class);
        self::assertInstanceOf(CanonicalHgaController::class, $controller);
        self::assertInstanceOf(TokenStorageInterface::class, $tokens);
        self::assertInstanceOf(RequestStack::class, $requests);
        $requests->push(new Request());
        $tokens->setToken(new UsernamePasswordToken($member, 'main', $member->getRoles()));

        $owner = $controller->preview($id, '0001');
        $tenant = $controller->previewMieter($id, '0001');
        self::assertStringContainsString('Hausgeldabrechnung 2025', (string) $owner->getContent());
        self::assertStringContainsString('Betriebskostenabrechnung 2025', (string) $tenant->getContent());
        self::assertStringContainsString('Synthetic tenant', (string) $tenant->getContent());
        foreach ([$owner, $tenant] as $response) {
            self::assertStringContainsString('Accounting-Entwurf', (string) $response->getContent());
            self::assertSame($snapshot->getSha256(), $response->headers->get('X-Accounting-Input-SHA256'));
        }

        try {
            $controller->previewMieter($id, '0002');
            self::fail('An unknown unit must not be shown.');
        } catch (NotFoundHttpException) {
        }

        $tokens->setToken(new UsernamePasswordToken($stranger, 'main', $stranger->getRoles()));
        $this->expectException(AccessDeniedException::class);
        $controller->previewMieter($id, '0001');
    }
}
