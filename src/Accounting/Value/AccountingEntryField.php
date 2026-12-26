<?php

declare(strict_types=1);

namespace App\Accounting\Value;

enum AccountingEntryField: string
{
    case Amount = 'amount';
    case Currency = 'currency';
    case Category = 'category';
    case EntryType = 'entry_type';
    case BookingDate = 'booking_date';
    case ServiceStart = 'service_start';
    case ServiceEnd = 'service_end';
    case Supplier = 'supplier';
}
