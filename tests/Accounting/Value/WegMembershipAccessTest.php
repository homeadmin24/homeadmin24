<?php

declare(strict_types=1);

namespace App\Tests\Accounting\Value;

use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\WegMembershipRole;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegMembershipRecord;
use App\Repository\WegMembershipRecordRepository;
use App\Security\WegMembershipAccess;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class WegMembershipAccessTest extends TestCase
{
    public function testMissingMembershipDeniesEvenGlobalAdministrator(): void
    {
        $user = $this->user(7);
        $user->method('getRoles')->willReturn([User::ROLE_SUPER_ADMIN]);
        $weg = $this->weg(11);
        $memberships = $this->createMock(WegMembershipRecordRepository::class);
        $memberships->method('forUserAndWeg')->with($user, $weg)->willReturn(null);

        $this->expectException(AccessDeniedException::class);
        $this->access($user, $memberships)->assertAllowed($weg, AccountingPermission::Read);
    }

    public function testForeignMembershipCannotAuthorizeRequestedWeg(): void
    {
        $user = $this->user(7);
        $record = new WegMembershipRecord($user, $this->weg(12), [WegMembershipRole::Admin]);
        $memberships = $this->createMock(WegMembershipRecordRepository::class);
        $memberships->method('forUserAndWeg')->willReturn($record);

        $this->expectException(AccessDeniedException::class);
        $this->access($user, $memberships)->assertAllowed($this->weg(11), AccountingPermission::Read);
    }

    public function testReadableIdsUseOnlyActiveMemberships(): void
    {
        $user = $this->user(7);
        $active = new WegMembershipRecord($user, $this->weg(11), [WegMembershipRole::Viewer]);
        $inactive = new WegMembershipRecord($user, $this->weg(12), [WegMembershipRole::Admin]);
        $inactive->setActive(false);
        $memberships = $this->createMock(WegMembershipRecordRepository::class);
        $memberships->method('activeForUser')->with($user)->willReturn([$active]);

        self::assertSame([11], $this->access($user, $memberships)->readableWegIds());
    }

    public function testWritableIdsExcludeReadOnlyMemberships(): void
    {
        $user = $this->user(7);
        $viewer = new WegMembershipRecord($user, $this->weg(11), [WegMembershipRole::Viewer]);
        $accountant = new WegMembershipRecord($user, $this->weg(12), [WegMembershipRole::Accountant]);
        $memberships = $this->createMock(WegMembershipRecordRepository::class);
        $memberships->method('activeForUser')->with($user)->willReturn([$viewer, $accountant]);

        self::assertSame([11, 12], $this->access($user, $memberships)->readableWegIds());
        self::assertSame([12], $this->access($user, $memberships)->writableWegIds());
    }

    private function access(User $user, WegMembershipRecordRepository $memberships): WegMembershipAccess
    {
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);

        return new WegMembershipAccess($security, $memberships);
    }

    private function user(int $id): User&MockObject
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('isActive')->willReturn(true);

        return $user;
    }

    private function weg(int $id): Weg
    {
        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn($id);

        return $weg;
    }
}
