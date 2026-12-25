<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Value\AccountingEntryField;
use App\Accounting\Value\EvidenceSourceType;
use App\Accounting\Value\Money;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryEvidence;
use Doctrine\ORM\EntityManagerInterface;

/** An amount or date counts as proven only while the reviewed value still equals the entry. */
final readonly class EntryEvidenceCheck
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * @param list<AccountingEntry> $entries
     *
     * @return array<int, array<string, AccountingEntryEvidence>> by entry ID and field
     */
    public function proven(array $entries): array
    {
        $proven = [];
        foreach ([] === $entries ? [] : $this->entityManager->getRepository(AccountingEntryEvidence::class)->findBy(['entry' => $entries], ['id' => 'ASC']) as $link) {
            if ($this->matches($link)) {
                $proven[(int) $link->getEntry()->getId()][$link->getField()->value] = $link;
            }
        }

        return $proven;
    }

    /** @param array<string, AccountingEntryEvidence> $fields */
    public static function isComplete(array $fields): bool
    {
        return isset($fields[AccountingEntryField::Amount->value], $fields[AccountingEntryField::BookingDate->value]);
    }

    private function matches(AccountingEntryEvidence $link): bool
    {
        $reference = $link->getEvidenceReference();
        $value = $reference->getExtractedValue();
        // A stored document without a reviewed value proves nothing about the field.
        if (null === $value || EvidenceSourceType::LegacyIncomplete === $reference->getSourceType()) {
            return false;
        }
        if (AccountingEntryField::BookingDate === $link->getField()) {
            return $value === $link->getEntry()->getBookingDate()->format('Y-m-d');
        }
        if (AccountingEntryField::Amount === $link->getField()) {
            try {
                // Bank rows carry the sign of the account, cost entries the opposite one.
                return abs(Money::fromCanonical($value)->minorUnits()) === abs($link->getEntry()->getAmount()->minorUnits());
            } catch (\InvalidArgumentException|\OverflowException) {
                return false;
            }
        }

        return true;
    }
}
