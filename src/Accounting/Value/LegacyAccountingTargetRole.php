<?php

declare(strict_types=1);

namespace App\Accounting\Value;

enum LegacyAccountingTargetRole: string
{
    case InvoicePosition = 'invoice_position';
    case PaymentOrigin = 'payment_origin';
}
