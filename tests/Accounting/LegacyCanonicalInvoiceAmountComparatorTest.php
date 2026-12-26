<?php

declare(strict_types=1);

namespace App\Tests\Accounting;

use App\Accounting\Comparison\LegacyCanonicalInvoiceAmountComparator;
use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryInvoiceLinkRole;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\Money;
use App\Accounting\Value\ReviewStatus;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryInvoiceLink;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Rechnung;
use App\Entity\Weg;
use PHPUnit\Framework\TestCase;

final class LegacyCanonicalInvoiceAmountComparatorTest extends TestCase
{
    public function testSplitPositionsAndUnallocatedAmountsProduceDistinctResults(): void
    {
        $weg = $this->id((new Weg())->setBezeichnung('Synthetic WEG')->setAdresse('Synthetic address'), 1);
        $period = $this->id(new AccountingPeriod($weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31')), 11);
        $otherPeriod = $this->id(new AccountingPeriod($weg, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31')), 12);
        $otherWeg = $this->id((new Weg())->setBezeichnung('Other WEG')->setAdresse('Other address'), 2);
        $otherTenantPeriod = $this->id(new AccountingPeriod($otherWeg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31')), 21);

        $links = [
            $this->link(1, $weg, $period, 6000, 6000, 'split-1'),
            $this->link(1, $weg, $period, 4000, 4000, 'split-2'),
            $this->link(2, $weg, $period, 6000, 6000, 'short-1'),
            $this->link(2, $weg, $period, 3000, 3000, 'short-2'),
            $this->link(4, $weg, $period, 6000, null, 'unknown-1'),
            $this->link(4, $weg, $period, 4000, null, 'unknown-2'),
            $this->link(5, $weg, $period, 10000, null, 'single'),
            $this->link(6, $weg, $otherPeriod, 10000, 10000, 'other-year'),
            $this->link(7, $otherWeg, $otherTenantPeriod, 10000, 10000, 'other-tenant'),
            $this->link(8, $weg, $period, 10000, 10000, 'support', AccountingEntryInvoiceLinkRole::SupportingInvoice),
            $this->link(9, $weg, $period, 10000, 10000, 'proposed', AccountingEntryInvoiceLinkRole::CostSource, false),
        ];
        $rows = [];
        foreach (range(1, 9) as $sourceId) {
            $rows[] = ['decision' => 'accepted', 'source_type' => 'invoice', 'source_id' => $sourceId, 'amount_minor_units' => 10000];
        }
        $rows[] = ['decision' => 'rejected', 'source_type' => 'invoice', 'source_id' => 10, 'amount_minor_units' => 10000];
        $rows[] = ['decision' => 'accepted', 'source_type' => 'payment', 'source_id' => 10, 'amount_minor_units' => -10000];

        self::assertSame([
            'checked' => 9,
            'matched' => 2,
            'differences' => [
                ['source_type' => 'invoice', 'source_id' => 2, 'code' => 'invoice_amount_mismatch'],
                ['source_type' => 'invoice', 'source_id' => 3, 'code' => 'invoice_positions_missing'],
                ['source_type' => 'invoice', 'source_id' => 4, 'code' => 'invoice_allocation_unknown'],
                ['source_type' => 'invoice', 'source_id' => 6, 'code' => 'period_mismatch'],
                ['source_type' => 'invoice', 'source_id' => 7, 'code' => 'tenant_mismatch'],
                ['source_type' => 'invoice', 'source_id' => 8, 'code' => 'invoice_positions_missing'],
                ['source_type' => 'invoice', 'source_id' => 9, 'code' => 'entry_not_confirmed'],
            ],
        ], (new LegacyCanonicalInvoiceAmountComparator())->compare($period, ['weg_id' => 1, 'period_id' => 11, 'rows' => $rows], $links));
    }

    private function link(int $invoiceId, Weg $weg, AccountingPeriod $period, int $entryAmount, ?int $allocated, string $key, AccountingEntryInvoiceLinkRole $role = AccountingEntryInvoiceLinkRole::CostSource, bool $confirmed = true): AccountingEntryInvoiceLink
    {
        $invoice = $this->id((new Rechnung())->setBetragMitSteuern('100.00'), $invoiceId);
        $entry = new AccountingEntry($weg, $period, Money::fromMinorUnits($entryAmount), AccountingCategory::OperatingCost, AccountingEntryType::Expense, new \DateTimeImmutable('2025-06-01'), null, null, null, 'synthetic_invoice', null, new \DateTimeImmutable());
        if ($confirmed) {
            $entry->review(ReviewStatus::Confirmed, new \DateTimeImmutable());
        }

        return new AccountingEntryInvoiceLink($entry, $weg, $invoice, $role, $key, $allocated, new \DateTimeImmutable());
    }

    /** @template T of object
     * @param T $entity
     *
     * @return T
     */
    private function id(object $entity, int $id): object
    {
        (new \ReflectionProperty($entity, 'id'))->setValue($entity, $id);

        return $entity;
    }
}
