<?php

declare(strict_types=1);

namespace App\Tests\Accounting;

use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryField;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\EvidenceSourceType;
use App\Accounting\Value\Money;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryEvidence;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\DocumentVersion;
use App\Entity\Accounting\EvidenceReference;
use App\Entity\User;
use App\Entity\Weg;
use PHPUnit\Framework\TestCase;

final class AccountingEvidenceTest extends TestCase
{
    public function testOneImmutableDocumentVersionCanSupportSeveralEntryFields(): void
    {
        $weg = $this->weg(11);
        $author = $this->author(7);
        $hash = str_repeat('a', 64);
        $version = $this->createMock(DocumentVersion::class);
        $version->method('getId')->willReturn(3);
        $version->method('getWeg')->willReturn($weg);
        $version->method('getSha256')->willReturn($hash);
        $reference = new EvidenceReference(
            $weg,
            EvidenceSourceType::DocumentVersion,
            $version,
            'page=2;bbox=10,20,30,40',
            '123.45',
            'invoice-parser',
            '2.1',
            null,
            $hash,
            null,
            $author,
            new \DateTimeImmutable('2026-10-21T12:00:00+00:00'),
        );
        $entry = $this->entry($weg);

        $amountEvidence = new AccountingEntryEvidence($entry, $reference, AccountingEntryField::Amount, new \DateTimeImmutable());
        $categoryEvidence = new AccountingEntryEvidence($entry, $reference, AccountingEntryField::Category, new \DateTimeImmutable());

        self::assertSame('123.45', $amountEvidence->getEvidenceReference()->getExtractedValue());
        self::assertSame(AccountingEntryField::Amount, $amountEvidence->getField());
        self::assertSame(AccountingEntryField::Category, $categoryEvidence->getField());
        self::assertNull($reference->getConfidenceBasisPoints(), 'Confidence stays unknown unless explicitly supplied.');
    }

    public function testCsvManualDerivedAndIncompleteLegacyEvidenceRetainTheirSourceKind(): void
    {
        $weg = $this->weg(11);
        $author = $this->author(7);
        $csvHash = str_repeat('b', 64);
        $csv = new EvidenceReference($weg, EvidenceSourceType::CsvImport, null, 'row=17;column=amount', '50.00', 'csv-import', '1', 9800, $csvHash, null, $author, new \DateTimeImmutable());
        $manual = new EvidenceReference($weg, EvidenceSourceType::Manual, null, 'operator note', 'verified by owner', null, null, null, null, null, $author, new \DateTimeImmutable());
        $derived = new EvidenceReference($weg, EvidenceSourceType::Derived, null, 'formula=amount*share', '12.50', 'allocation-formula', 'v3', null, null, null, $author, new \DateTimeImmutable());
        $incomplete = new EvidenceReference($weg, EvidenceSourceType::LegacyIncomplete, null, null, null, null, null, null, null, 'Original file is unavailable.', $author, new \DateTimeImmutable());

        self::assertSame(EvidenceSourceType::CsvImport, $csv->getSourceType());
        self::assertSame('row=17;column=amount', $csv->getLocator());
        self::assertSame(EvidenceSourceType::Manual, $manual->getSourceType());
        self::assertSame(EvidenceSourceType::Derived, $derived->getSourceType());
        self::assertNull($incomplete->getExtractedValue());
        self::assertSame('Original file is unavailable.', $incomplete->getAbsenceReason());
        self::assertNull($incomplete->getConfidenceBasisPoints());
    }

    public function testMissingValuesNeedAnExplicitReasonAndConfidenceMustBeBounded(): void
    {
        $weg = $this->weg(11);
        $author = $this->author(7);
        try {
            new EvidenceReference($weg, EvidenceSourceType::Manual, null, null, null, null, null, null, null, null, $author, new \DateTimeImmutable());
            self::fail('Missing value without reason must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('absence reason', $exception->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        new EvidenceReference($weg, EvidenceSourceType::Manual, null, null, 'value', 'manual', '1', 10001, null, null, $author, new \DateTimeImmutable());
    }

    public function testCrossWegDocumentAndEntryLinksAreRejected(): void
    {
        $weg = $this->weg(11);
        $otherWeg = $this->weg(12);
        $author = $this->author(7);
        $version = $this->createMock(DocumentVersion::class);
        $version->method('getWeg')->willReturn($otherWeg);
        $version->method('getSha256')->willReturn(str_repeat('a', 64));
        try {
            new EvidenceReference($weg, EvidenceSourceType::DocumentVersion, $version, null, '123.45', 'parser', '1', null, str_repeat('a', 64), null, $author, new \DateTimeImmutable());
            self::fail('Cross-WEG document version must be rejected');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('same WEG', $exception->getMessage());
        }

        $reference = new EvidenceReference($weg, EvidenceSourceType::Manual, null, null, '123.45', null, null, null, null, null, $author, new \DateTimeImmutable());
        $this->expectException(\DomainException::class);
        new AccountingEntryEvidence($this->entry($otherWeg), $reference, AccountingEntryField::Amount, new \DateTimeImmutable());
    }

    private function entry(Weg $weg): AccountingEntry
    {
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31'));

        return new AccountingEntry($weg, $period, Money::fromCanonical('123.45'), AccountingCategory::OperatingCost, AccountingEntryType::Expense, new \DateTimeImmutable('2026-05-12'), null, null, null, 'synthetic', null, new \DateTimeImmutable());
    }

    private function weg(int $id): Weg
    {
        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn($id);

        return $weg;
    }

    private function author(int $id): User
    {
        $author = $this->createMock(User::class);
        $author->method('getId')->willReturn($id);

        return $author;
    }
}
