<?php

declare(strict_types=1);

namespace App\Accounting\Value;

enum WegMembershipRole: string
{
    public function allows(AccountingPermission $permission): bool
    {
        return AccountingPermission::Read === $permission
            || self::Accountant === $this || self::Admin === $this;
    }
    case Viewer = 'viewer';
    case Accountant = 'accountant';
    case PropertyManager = 'property_manager';
    case Admin = 'admin';
}
