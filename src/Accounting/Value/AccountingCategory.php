<?php

declare(strict_types=1);

namespace App\Accounting\Value;

enum AccountingCategory: string
{
    case OperatingCost = 'operating_cost';
    case Income = 'income';
    case BankFee = 'bank_fee';
    case Refund = 'refund';
    case Reserve = 'reserve';
    case Transfer = 'transfer';
}
