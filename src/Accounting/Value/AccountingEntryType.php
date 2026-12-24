<?php

declare(strict_types=1);

namespace App\Accounting\Value;

enum AccountingEntryType: string
{
    case Expense = 'expense';
    case Income = 'income';
    case Transfer = 'transfer';
    case ReserveMovement = 'reserve_movement';
}
