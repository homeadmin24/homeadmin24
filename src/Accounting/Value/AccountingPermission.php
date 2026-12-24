<?php

declare(strict_types=1);

namespace App\Accounting\Value;

enum AccountingPermission: string
{
    case Read = 'read';
    case Write = 'write';
}
