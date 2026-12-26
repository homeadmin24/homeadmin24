<?php

declare(strict_types=1);

namespace App\Accounting\Value;

enum LegacyWegSource: string
{
    case Zahlung = 'zahlung';
    case Rechnung = 'rechnung';
}
