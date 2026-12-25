<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\WegMembershipRole;
use App\Controller\ZahlungController;
use App\Entity\LegacyWegAssignment;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegMembershipRecord;
use App\Entity\Zahlung;
use App\Repository\KostenkontoVorschlagRepository;
use App\Repository\LegacyWegAssignmentRepository;
use App\Repository\WegMembershipRecordRepository;
use App\Repository\WegRepository;
use App\Repository\ZahlungRepository;
use App\Security\LegacyWegAccess;
use App\Security\WegMembershipAccess;
use App\Service\ZahlungKategorisierungService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class BulkCategorizationAccessTest extends TestCase
{
    /** @dataProvider readOnlyRoles */
    public function testReadOnlyMembersCannotCategorize(WegMembershipRole $role): void
    {
        $payments = $this->createMock(ZahlungRepository::class);
        $payments->expects(self::never())->method('findUncategorizedForIds');
        $categorizer = $this->createMock(ZahlungKategorisierungService::class);
        $categorizer->expects(self::never())->method('kategorisieren');
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::never())->method('flush');

        $this->expectException(AccessDeniedException::class);
        $this->runBulk([11 => $role], $payments, $categorizer, $manager);
    }

    /** @return iterable<string, array{WegMembershipRole}> */
    public static function readOnlyRoles(): iterable
    {
        yield 'viewer' => [WegMembershipRole::Viewer];
        yield 'property manager' => [WegMembershipRole::PropertyManager];
    }

    public function testOnlyPaymentsOfWritableWegsAreCategorizedWithTheirOwnWeg(): void
    {
        $payment = $this->createMock(Zahlung::class);
        $payment->method('getId')->willReturn(120);
        $payments = $this->createMock(ZahlungRepository::class);
        $payments->expects(self::once())->method('findUncategorizedForIds')->with([120])->willReturn([$payment]);
        $categorizer = $this->createMock(ZahlungKategorisierungService::class);
        $categorizer->expects(self::once())->method('kategorisieren')
            ->with($payment, self::callback(static fn (Weg $weg): bool => 12 === $weg->getId()))->willReturn(true);
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::once())->method('flush');

        $this->runBulk([11 => WegMembershipRole::Viewer, 12 => WegMembershipRole::Accountant], $payments, $categorizer, $manager);
    }

    /** @param array<int, WegMembershipRole> $roles */
    private function runBulk(array $roles, ZahlungRepository $payments, ZahlungKategorisierungService $categorizer, EntityManagerInterface $manager): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(7);
        $user->method('isActive')->willReturn(true);
        $wegs = $records = [];
        foreach ($roles as $id => $role) {
            $wegs[$id] = $this->createMock(Weg::class);
            $wegs[$id]->method('getId')->willReturn($id);
            $records[$id] = new WegMembershipRecord($user, $wegs[$id], [$role]);
        }
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $memberships = $this->createMock(WegMembershipRecordRepository::class);
        $memberships->method('activeForUser')->willReturn(array_values($records));
        $memberships->method('forUserAndWeg')->willReturnCallback(static fn (User $user, Weg $weg): ?WegMembershipRecord => $records[$weg->getId()] ?? null);
        $membershipAccess = new WegMembershipAccess($security, $memberships);
        $wegRepository = $this->createMock(WegRepository::class);
        $wegRepository->method('findBy')->willReturnCallback(static fn (array $criteria): array => array_values(array_intersect_key($wegs, array_flip($criteria['id']))));
        // Synthetic payment IDs are the WEG ID times ten.
        $assignments = $this->createMock(LegacyWegAssignmentRepository::class);
        $assignments->method('sourceIdsForWegs')->willReturnCallback(static fn (LegacyWegSource $type, array $scope): array => array_map(static fn (Weg $weg): int => 10 * (int) $weg->getId(), $scope));
        $assignments->method('forSource')->willReturnCallback(static fn (LegacyWegSource $type, int $id): LegacyWegAssignment => new LegacyWegAssignment($type, $id, $wegs[intdiv($id, 10)]));

        $request = new Request([], ['_token' => 'synthetic']);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $stack = new RequestStack();
        $stack->push($request);
        $csrf = $this->createMock(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturn(true);
        $router = $this->createMock(RouterInterface::class);
        $router->method('generate')->willReturn('/zahlung/');
        $container = new Container();
        $container->set('request_stack', $stack);
        $container->set('security.csrf.token_manager', $csrf);
        $container->set('router', $router);
        $controller = new ZahlungController();
        $controller->setContainer($container);

        $response = $controller->bulkKategorisieren($request, $payments, $categorizer, $manager, new LegacyWegAccess($membershipAccess, $assignments, $wegRepository), $membershipAccess, $this->createMock(KostenkontoVorschlagRepository::class));
        self::assertSame(302, $response->getStatusCode());
    }
}
