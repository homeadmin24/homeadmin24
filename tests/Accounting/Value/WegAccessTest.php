<?php

declare(strict_types=1);

namespace App\Tests\Accounting\Value;

use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\WegAccess;
use App\Accounting\Value\WegMembership;
use App\Accounting\Value\WegMembershipRole;
use App\Entity\User;
use App\Entity\Weg;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class WegAccessTest extends TestCase
{
    public function testMembershipRoleMatrix(): void
    {
        foreach (WegMembershipRole::cases() as $role) {
            $membership = new WegMembership(7, 11, [$role]);
            WegAccess::assertAllowed($this->user(7), $this->weg(11), $membership, AccountingPermission::Read);
            $this->addToAssertionCount(1);
            $canWrite = \in_array($role, [WegMembershipRole::Accountant, WegMembershipRole::Admin], true);
            if ($canWrite) {
                WegAccess::assertAllowed($this->user(7), $this->weg(11), $membership, AccountingPermission::Write);
                $this->addToAssertionCount(1);
            } else {
                $this->assertDenied($this->user(7), $this->weg(11), $membership, AccountingPermission::Write);
            }
        }
    }

    public function testForeignMissingInactiveAndTransientSubjectsFailClosed(): void
    {
        $member = new WegMembership(7, 11, [WegMembershipRole::Admin]);
        $this->assertDenied($this->user(7), $this->weg(12), $member);
        $this->assertDenied($this->user(8), $this->weg(11), $member);
        $this->assertDenied($this->user(7), $this->weg(11), null);
        $this->assertDenied($this->user(7, false), $this->weg(11), $member);
        $this->assertDenied($this->user(null), $this->weg(11), $member);
        $this->assertDenied($this->user(7), $this->weg(null), $member);
        $this->assertDenied($this->user(7), $this->weg(11), new WegMembership(7, 11, [WegMembershipRole::Admin], false));
        $this->assertDenied($this->user(7), $this->weg(11), new WegMembership(7, 11, []));
    }

    public function testGlobalSuperadminDoesNotReplaceMembership(): void
    {
        $user = $this->user(7);
        $user->method('getRoles')->willReturn([User::ROLE_SUPER_ADMIN, User::ROLE_WEG_ADMIN]);
        $this->assertDenied($user, $this->weg(11), null);
    }

    public function testInvalidMembershipIdentityRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new WegMembership(7, 0, [WegMembershipRole::Viewer]);
    }

    private function user(?int $id, bool $active = true): User&MockObject
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('isActive')->willReturn($active);

        return $user;
    }

    private function weg(?int $id): Weg
    {
        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn($id);

        return $weg;
    }

    private function assertDenied(User $user, Weg $weg, ?WegMembership $member, AccountingPermission $permission = AccountingPermission::Read): void
    {
        try {
            WegAccess::assertAllowed($user, $weg, $member, $permission);
            $this->fail('Unauthorized WEG access accepted');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
    }
}
