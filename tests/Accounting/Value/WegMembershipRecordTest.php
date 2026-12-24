<?php

declare(strict_types=1);

namespace App\Tests\Accounting\Value;

use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\WegAccess;
use App\Accounting\Value\WegMembershipRole;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegMembershipRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class WegMembershipRecordTest extends TestCase
{
    public function testPersistedMembershipSnapshotGrantsOnlyItsWegAndRole(): void
    {
        $user = $this->user(7);
        $weg = $this->weg(11);
        $record = new WegMembershipRecord($user, $weg, [WegMembershipRole::Viewer, WegMembershipRole::Viewer]);

        self::assertSame([WegMembershipRole::Viewer], $record->getRoles());
        WegAccess::assertAllowed($user, $weg, $record->toSnapshot(), AccountingPermission::Read);
        $this->expectException(AccessDeniedException::class);
        WegAccess::assertAllowed($user, $this->weg(12), $record->toSnapshot(), AccountingPermission::Read);
    }

    public function testDeactivatedMembershipFailsClosed(): void
    {
        $user = $this->user(7);
        $weg = $this->weg(11);
        $record = new WegMembershipRecord($user, $weg, [WegMembershipRole::Admin]);
        $record->setActive(false);

        $this->expectException(AccessDeniedException::class);
        WegAccess::assertAllowed($user, $weg, $record->toSnapshot(), AccountingPermission::Read);
    }

    public function testEmptyRoleAssignmentIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new WegMembershipRecord($this->user(7), $this->weg(11), []);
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
