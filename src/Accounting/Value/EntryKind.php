<?php

declare(strict_types=1);

namespace App\Accounting\Value;

/** The choices a person has when taking over a payment, each with its category, type and sign. */
enum EntryKind: string
{
    public function category(): AccountingCategory
    {
        return match ($this) {
            self::Cost => AccountingCategory::OperatingCost,
            self::Income => AccountingCategory::Income,
            self::Reserve => AccountingCategory::Reserve,
            self::Transfer => AccountingCategory::Transfer,
        };
    }

    public function type(): AccountingEntryType
    {
        return match ($this) {
            self::Cost => AccountingEntryType::Expense,
            self::Income => AccountingEntryType::Income,
            self::Reserve => AccountingEntryType::ReserveMovement,
            self::Transfer => AccountingEntryType::Transfer,
        };
    }

    /** Costs are positive when money leaves the account; everything else keeps the bank sign. */
    public function amount(?string $bankMovement): Money
    {
        return self::Cost === $this
            ? LegacyPaymentAmount::costFromBankMovement($bankMovement)
            : LegacyPaymentAmount::bankMovement($bankMovement);
    }

    public function label(): string
    {
        return match ($this) {
            self::Cost => 'Kosten',
            self::Income => 'Einnahme',
            self::Reserve => 'Rücklage',
            self::Transfer => 'Umbuchung',
        };
    }
    case Cost = 'cost';
    case Income = 'income';
    case Reserve = 'reserve';
    case Transfer = 'transfer';
}
