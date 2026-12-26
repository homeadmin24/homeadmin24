<?php

declare(strict_types=1);

namespace App\Security;

use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\WegAccess;
use App\Entity\User;
use App\Entity\Weg;
use App\Repository\WegMembershipRecordRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class WegMembershipAccess
{
    public function __construct(
        private Security $security,
        private WegMembershipRecordRepository $memberships,
    ) {
    }

    public function assertAllowed(Weg $weg, AccountingPermission $permission): void
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedException('Authenticated user required');
        }
        $record = $this->memberships->forUserAndWeg($user, $weg);
        WegAccess::assertAllowed($user, $weg, $record?->toSnapshot(), $permission);
    }

    /** @return list<int> */
    public function readableWegIds(): array
    {
        return $this->wegIdsFor(AccountingPermission::Read);
    }

    /** @return list<int> */
    public function writableWegIds(): array
    {
        return $this->wegIdsFor(AccountingPermission::Write);
    }

    /** @return list<int> */
    private function wegIdsFor(AccountingPermission $permission): array
    {
        $user = $this->security->getUser();
        if (!$user instanceof User || !$user->isActive() || null === $user->getId()) {
            return [];
        }
        $ids = [];
        foreach ($this->memberships->activeForUser($user) as $record) {
            $wegId = $record->getWeg()->getId();
            if (null !== $wegId && array_any($record->getRoles(), static fn ($role): bool => $role->allows($permission))) {
                $ids[] = $wegId;
            }
        }

        return array_values(array_unique($ids));
    }
}
