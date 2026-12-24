<?php

declare(strict_types=1);

namespace App\Accounting\Value;

use App\Entity\User;
use App\Entity\Weg;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class WegAccess
{
    public static function assertAllowed(User $user, Weg $weg, ?WegMembership $membership, AccountingPermission $permission): void
    {
        if (!$user->isActive() || null === $user->getId() || null === $weg->getId()
            || null === $membership || !$membership->active
            || $membership->userId !== $user->getId() || $membership->wegId !== $weg->getId()) {
            throw new AccessDeniedException('WEG membership required');
        }
        foreach ($membership->roles as $role) {
            if ($role->allows($permission)) {
                return;
            }
        }

        throw new AccessDeniedException('WEG membership permission required');
    }
}
