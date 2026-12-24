<?php

declare(strict_types=1);

namespace App\Accounting\Value;

enum AccountingEntryInvoiceLinkRole: string
{
    case CostSource = 'cost_source';
    case CreditNote = 'credit_note';
    case SupportingInvoice = 'supporting_invoice';
}
