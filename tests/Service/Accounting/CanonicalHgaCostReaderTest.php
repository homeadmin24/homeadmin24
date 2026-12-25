<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting;

use App\Accounting\Backfill\LegacyBackfillSourceFingerprint;
use App\Accounting\Hga\CentShare;
use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\LegacyAccountingTargetRole;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\Money;
use App\Accounting\Value\ReviewStatus;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\KategorisierungsTyp;
use App\Entity\Kostenkonto;
use App\Entity\LegacyWegAssignment;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegEinheit;
use App\Entity\WegMembershipRecord;
use App\Entity\Zahlung;
use App\Repository\Accounting\BankTransactionRepository;
use App\Repository\Accounting\LegacySourceMappingRepository;
use App\Repository\LegacyWegAssignmentRepository;
use App\Repository\WegMembershipRecordRepository;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\CanonicalHgaCostReader;
use App\Service\Accounting\HgaDistributionRatio;
use App\Service\Hga\Calculation\DistributionService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

final class CanonicalHgaCostReaderTest extends TestCase
{
    public function testAmountComesFromCanonicalEntryAndUnreviewedEntriesRequireExplicitDraft(): void
    {
        [$reader, $period, $entry] = $this->fixture();
        $draft = $reader->read($period, true);
        self::assertSame(12345, $draft['groups']['040100']['total_minor_units']);
        self::assertSame(2346, $draft['units']['0001']['040100']['share_minor_units']);
        $entry->review(ReviewStatus::Confirmed, new \DateTimeImmutable());
        self::assertSame(12345, $reader->read($period)['groups']['040100']['total_minor_units']);
    }

    public function testDefaultReadRejectsProposedEntry(): void
    {
        [$reader, $period] = $this->fixture();
        $this->expectException(\DomainException::class);
        $reader->read($period);
    }

    public function testChangedPaymentAmountIsRejected(): void
    {
        [$reader, $period, , $payment] = $this->fixture();
        $payment->setBetrag('-999.00');
        $this->expectException(\DomainException::class);
        $reader->read($period, true);
    }

    /** @return array{CanonicalHgaCostReader, AccountingPeriod, AccountingEntry, Zahlung} */
    private function fixture(): array
    {
        $weg = (new Weg())->setBezeichnung('Synthetic')->setAdresse('Synthetic');
        $this->id($weg, 3);
        $unit = (new WegEinheit())->setNummer('0001')->setMiteigentumsanteile('190/1000')->setWeg($weg);
        $this->id($unit, 5);
        $weg->addEinheit($unit);
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        $this->id($period, 1);
        $account = (new Kostenkonto())->setNummer('040100')->setBezeichnung('Synthetic cost')->setIsActive(true)->setKategorisierungsTyp(KategorisierungsTyp::UMLAGEFAEHIG_SONSTIGE);
        $this->id($account, 10);
        $payment = (new Zahlung())->setBetrag('-100.00')->setDatum(new \DateTime('2025-06-01'))->setKostenkonto($account);
        $this->id($payment, 20);
        $entry = new AccountingEntry($weg, $period, Money::fromMinorUnits(12345), AccountingCategory::OperatingCost, AccountingEntryType::Expense, new \DateTimeImmutable('2025-06-01'), null, null, null, 'legacy_zahlung', null, new \DateTimeImmutable());
        $this->id($entry, 30);
        $user = new User();
        $this->id($user, 2);
        $mapping = new LegacySourceMapping(LegacyWegSource::Zahlung, 20, LegacyBackfillSourceFingerprint::payment($payment, null, null, []), $weg, $entry, LegacyAccountingTargetRole::PaymentOrigin, 'payment:20', $user, new \DateTimeImmutable());
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('find')->willReturn($payment);
        $mappings = $this->createMock(LegacySourceMappingRepository::class);
        $mappings->method('findBy')->willReturn([$mapping]);
        $assignments = $this->createMock(LegacyWegAssignmentRepository::class);
        $assignments->method('forSource')->willReturn(new LegacyWegAssignment(LegacyWegSource::Zahlung, 20, $weg));
        $transactions = $this->createMock(BankTransactionRepository::class);
        $transactions->method('findBy')->willReturn([]);
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $memberships = $this->createMock(WegMembershipRecordRepository::class);
        $memberships->method('forUserAndWeg')->willReturn(new WegMembershipRecord($user, $weg, [\App\Accounting\Value\WegMembershipRole::Accountant]));
        $access = new WegMembershipAccess($security, $memberships);
        $reader = new CanonicalHgaCostReader($manager, $mappings, $assignments, $transactions, $access, new HgaDistributionRatio($this->createMock(DistributionService::class)), new CentShare());

        return [$reader, $period, $entry, $payment];
    }

    private function id(object $entity, int $id): void
    {
        (new \ReflectionProperty($entity, 'id'))->setValue($entity, $id);
    }
}
