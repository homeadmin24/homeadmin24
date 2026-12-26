<?php

declare(strict_types=1);

namespace App\Tests\Accounting;

use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryInvoiceLinkRole;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\LegacyAccountingTargetRole;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\Money;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryInvoiceLink;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\Rechnung;
use App\Entity\User;
use App\Entity\Weg;
use PHPUnit\Framework\TestCase;

final class AccountingSourceLinkTest extends TestCase
{
    public function testOneInvoiceCanSupportMultipleStablePositionsAndSeveralInvoicesCanSupportOneEntry(): void
    {
        $weg = new Weg();
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31'));
        $firstEntry = $this->entry($weg, $period, 10000);
        $secondEntry = $this->entry($weg, $period, 20000, AccountingCategory::BankFee);
        $invoiceA = $this->invoice(41);
        $invoiceB = $this->invoice(42);

        $firstLine = new AccountingEntryInvoiceLink($firstEntry, $weg, $invoiceA, AccountingEntryInvoiceLinkRole::CostSource, 'heating', 10000, new \DateTimeImmutable());
        $secondLine = new AccountingEntryInvoiceLink($secondEntry, $weg, $invoiceA, AccountingEntryInvoiceLinkRole::CostSource, 'maintenance', 20000, new \DateTimeImmutable());
        $secondInvoice = new AccountingEntryInvoiceLink($firstEntry, $weg, $invoiceB, AccountingEntryInvoiceLinkRole::SupportingInvoice, 'supplier-credit', null, new \DateTimeImmutable());

        self::assertSame('heating', $firstLine->getPositionKey());
        self::assertSame('maintenance', $secondLine->getPositionKey());
        self::assertSame(10000, $firstLine->getAllocatedAmountMinorUnits());
        self::assertSame($firstEntry, $secondInvoice->getEntry());
    }

    public function testInvoiceLinkRejectsDifferentWeg(): void
    {
        $weg = new Weg();
        $entry = $this->entry($weg, new AccountingPeriod($weg, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31')), 5000);
        $invoice = $this->invoice(12);

        $this->expectException(\DomainException::class);
        new AccountingEntryInvoiceLink($entry, new Weg(), $invoice, AccountingEntryInvoiceLinkRole::CostSource, 'line-1', 5000, new \DateTimeImmutable());
    }

    public function testInvoiceLinkRequiresStablePositionKey(): void
    {
        $weg = new Weg();
        $entry = $this->entry($weg, new AccountingPeriod($weg, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31')), 5000);
        $invoice = $this->invoice(12);
        $this->expectException(\InvalidArgumentException::class);
        new AccountingEntryInvoiceLink($entry, $weg, $invoice, AccountingEntryInvoiceLinkRole::CostSource, '../line', 5000, new \DateTimeImmutable());
    }

    public function testLegacyMappingIdentityIncludesVersionTenantAndStableTargetPosition(): void
    {
        $weg = new Weg();
        $entry = $this->entry($weg, new AccountingPeriod($weg, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31')), 6000);
        $author = new User();
        $mapping = new LegacySourceMapping(LegacyWegSource::Rechnung, 31, 'sha256:version-one', $weg, $entry, LegacyAccountingTargetRole::InvoicePosition, 'part-a', $author, new \DateTimeImmutable());

        self::assertTrue($mapping->hasIdentity(LegacyWegSource::Rechnung, 31, 'sha256:version-one', $weg, LegacyAccountingTargetRole::InvoicePosition, 'part-a'));
        self::assertFalse($mapping->hasIdentity(LegacyWegSource::Rechnung, 31, 'sha256:version-two', $weg, LegacyAccountingTargetRole::InvoicePosition, 'part-a'));
        self::assertFalse($mapping->hasIdentity(LegacyWegSource::Rechnung, 31, 'sha256:version-one', new Weg(), LegacyAccountingTargetRole::InvoicePosition, 'part-a'));
        self::assertFalse($mapping->hasIdentity(LegacyWegSource::Rechnung, 31, 'sha256:version-one', $weg, LegacyAccountingTargetRole::InvoicePosition, 'part-b'));
        self::assertFalse($mapping->hasTarget($this->entry($weg, $entry->getPeriod(), 6000)));
    }

    private function entry(Weg $weg, AccountingPeriod $period, int $amount, AccountingCategory $category = AccountingCategory::OperatingCost): AccountingEntry
    {
        return new AccountingEntry($weg, $period, Money::fromMinorUnits($amount), $category, AccountingEntryType::Expense, new \DateTimeImmutable('2024-05-01'), null, null, null, 'legacy_invoice', null, new \DateTimeImmutable());
    }

    private function invoice(int $id): Rechnung&\PHPUnit\Framework\MockObject\MockObject
    {
        $invoice = $this->createMock(Rechnung::class);
        $invoice->method('getId')->willReturn($id);

        return $invoice;
    }
}
