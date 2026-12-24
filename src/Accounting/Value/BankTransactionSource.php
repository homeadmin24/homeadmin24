<?php

declare(strict_types=1);

namespace App\Accounting\Value;

enum BankTransactionSource: string
{
    case Csv = 'csv';
    case Mt940 = 'mt940';
    case Camt053 = 'camt053';
}
