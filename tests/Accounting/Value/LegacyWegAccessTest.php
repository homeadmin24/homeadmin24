<?php

declare(strict_types=1);

namespace App\Tests\Accounting\Value;

use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\WegMembershipRole;
use App\Entity\LegacyWegAssignment;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegMembershipRecord;
use App\Repository\LegacyWegAssignmentRepository;
use App\Repository\WegMembershipRecordRepository;
use App\Repository\WegRepository;
use App\Security\LegacyWegAccess;
use App\Security\WegMembershipAccess;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class LegacyWegAccessTest extends TestCase
{
    public function testUnassignedLegacySourceIsDenied(): void
    {
        $assignments = $this->createMock(LegacyWegAssignmentRepository::class);
        $assignments->method('forSource')->willReturn(null);

        $this->expectException(AccessDeniedException::class);
        $this->access($this->user(7), null, $assignments)->assertAllowed(LegacyWegSource::Zahlung, 12, AccountingPermission::Read);
    }

    public function testAssignedSourceRequiresMembershipInExactWeg(): void
    {
        $user = $this->user(7);
        $weg = $this->weg(11);
        $assignment = new LegacyWegAssignment(LegacyWegSource::Rechnung, 12, $weg);
        $assignments = $this->createMock(LegacyWegAssignmentRepository::class);
        $assignments->method('forSource')->willReturn($assignment);
        $foreignMembership = new WegMembershipRecord($user, $this->weg(13), [WegMembershipRole::Admin]);

        $this->expectException(AccessDeniedException::class);
        $this->access($user, $foreignMembership, $assignments)->assertAllowed(LegacyWegSource::Rechnung, 12, AccountingPermission::Read);
    }

    public function testMatchingMembershipAllowsAssignedSource(): void
    {
        $user = $this->user(7);
        $weg = $this->weg(11);
        $assignment = new LegacyWegAssignment(LegacyWegSource::Zahlung, 12, $weg);
        $assignments = $this->createMock(LegacyWegAssignmentRepository::class);
        $assignments->method('forSource')->willReturn($assignment);

        self::assertSame($weg, $this->access($user, new WegMembershipRecord($user, $weg, [WegMembershipRole::Viewer]), $assignments)
            ->assertAllowed(LegacyWegSource::Zahlung, 12, AccountingPermission::Read));
    }

    private function access(User $user, ?WegMembershipRecord $membership, LegacyWegAssignmentRepository $assignments): LegacyWegAccess
    {
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $memberships = $this->createMock(WegMembershipRecordRepository::class);
        $memberships->method('forUserAndWeg')->willReturn($membership);
        $wegRepository = $this->createMock(WegRepository::class);

        return new LegacyWegAccess(new WegMembershipAccess($security, $memberships), $assignments, $wegRepository);
    }

    private function user(int $id): User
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
