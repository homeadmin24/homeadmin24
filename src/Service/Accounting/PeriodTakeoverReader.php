<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Backfill\LegacyBackfillPreviewPlanner;
use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryInvoiceLinkRole;
use App\Accounting\Value\EntryKind;
use App\Accounting\Value\Money;
use App\Accounting\Value\ReviewStatus;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryEvidence;
use App\Entity\Accounting\AccountingEntryInvoiceLink;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\KategorisierungsTyp;
use App\Entity\Rechnung;
use App\Entity\Zahlung;
use App\Entity\Zahlungskategorie;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Shows which payments and invoices of a period are not entries yet and how invoices and entries belong
 * together. Read-only. Every payment is one entry, because costs count when they are paid. An invoice is
 * linked to the entries of its payments; only an unpaid rest becomes an entry of its own.
 *
 * @phpstan-type EntryRow array{entry: AccountingEntry, kind: EntryKind|null, payment: Zahlung|null, invoice: Rechnung|null, proven: array<string, AccountingEntryEvidence>, complete: bool, state: 'current'|'changed'|'gone'}
 * @phpstan-type LinkPlan array{remove: list<AccountingEntryInvoiceLink>, withdraw: list<AccountingEntry>, add: list<array{invoice: Rechnung, entry: AccountingEntry, amount: int, key: string}>, map: list<array{invoice: Rechnung, entry: AccountingEntry, hash: string}>}
 * @phpstan-type TakeoverState array{
 *     unclear: list<array{type: string, id: int, reason: string}>,
 *     payments: list<array{payment: Zahlung, hash: string, kind: EntryKind|null}>,
 *     changed: list<array{payment: Zahlung, hash: string, entry: AccountingEntry}>,
 *     invoices: list<array{invoice: Rechnung, hash: string, open: Money}>,
 *     entries: list<EntryRow>,
 *     links: LinkPlan
 * }
 */
final readonly class PeriodTakeoverReader
{
    public const string REST = 'rest';

    private const array REASONS = [
        'explicit_weg_assignment_required' => 'Es ist keine WEG zugeordnet.',
        'source_weg_mismatch' => 'Der Vorgang gehört zu einer anderen WEG.',
        'related_weg_mismatch' => 'Einheit oder Rechnung gehören zu einer anderen WEG.',
        'ambiguous_bank_transaction_link' => 'Es sind mehrere Bankumsätze verknüpft.',
        'missing_amount' => 'Der Betrag fehlt.',
        'missing_booking_date' => 'Das Datum fehlt.',
        'invalid_booking_date' => 'Das Datum ist ungültig.',
        'invalid_canonical_amount' => 'Der Betrag ist ungültig.',
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private LegacyPeriodSourceReader $sources,
        private LegacyBackfillPreviewPlanner $planner,
        private EntryEvidenceCheck $evidence,
    ) {
    }

    /** @return TakeoverState */
    public function read(AccountingPeriod $period): array
    {
        $weg = $period->getWeg();
        $plan = $this->planner->build($weg, $period, hash('sha256', self::class), [...$this->sources->invoices($weg), ...$this->sources->payments($weg, $period)]);
        $unclear = [];
        $accepted = ['invoice' => [], 'payment' => []];
        foreach ($plan['rows'] as $row) {
            if ('accepted' === $row['decision']) {
                $accepted[$row['source_type']][$row['source_id']] = $row;
            } elseif ('rejected' === $row['decision'] && 'period_mismatch' !== $row['reason']) {
                $unclear[] = ['type' => $row['source_type'], 'id' => $row['source_id'], 'reason' => self::REASONS[$row['reason']] ?? 'Die Angaben sind nicht eindeutig.'];
            }
        }
        $payments = $this->byId(Zahlung::class, array_keys($accepted['payment']));
        $invoices = $this->byId(Rechnung::class, array_keys($accepted['invoice']));

        $mappings = ['rechnung' => [], 'zahlung' => []];
        $origins = [];
        foreach ($this->entityManager->getRepository(LegacySourceMapping::class)->findBy(['weg' => $weg], ['id' => 'ASC']) as $mapping) {
            if ($mapping->getEntry()->getPeriod()->getId() === $period->getId()) {
                $mappings[$mapping->getSourceType()->value][$mapping->getSourceId()][$mapping->getSourceVersion()] = $mapping->getEntry();
                $origins[(int) $mapping->getEntry()->getId()][$mapping->getSourceType()->value] = $mapping->getSourceId();
            }
        }

        $new = $changed = $paid = $entryByPayment = [];
        foreach ($accepted['payment'] as $id => $row) {
            $payment = $payments[$id];
            $versions = $mappings['zahlung'][$id] ?? [];
            $entry = $versions[$row['source_sha256']] ?? null;
            if ([] === $versions) {
                $new[] = ['payment' => $payment, 'hash' => $row['source_sha256'], 'kind' => $this->suggest($payment)];
            } elseif (null === $entry) {
                $entry = $versions[array_key_last($versions)];
                $changed[] = ['payment' => $payment, 'hash' => $row['source_sha256'], 'entry' => $entry];
            }
            if (null !== $entry) {
                $entryByPayment[$id] = $entry;
            }
            $invoiceId = $payment->getRechnung()?->getId();
            if (null !== $invoiceId && isset($invoices[$invoiceId])) {
                $paid[$invoiceId][$id] = -(int) $row['amount_minor_units'];
            }
        }

        $links = ['remove' => [], 'withdraw' => [], 'add' => [], 'map' => []];
        $existing = [];
        foreach ($this->entityManager->getRepository(AccountingEntryInvoiceLink::class)->findBy(['weg' => $weg], ['id' => 'ASC']) as $link) {
            if (AccountingEntryInvoiceLinkRole::SupportingInvoice === $link->getRole() || $link->getEntry()->getPeriod()->getId() !== $period->getId()) {
                continue;
            }
            $invoiceId = (int) $link->getInvoice()->getId();
            if (isset($invoices[$invoiceId])) {
                $existing[$invoiceId][$link->getPositionKey()] = $link;
            } else {
                $links['remove'][] = $link;
            }
        }

        $open = [];
        foreach ($accepted['invoice'] as $id => $row) {
            $invoice = $invoices[$id];
            $rest = $row['amount_minor_units'] - array_sum($paid[$id] ?? []);
            $wanted = [];
            foreach ($paid[$id] ?? [] as $paymentId => $amount) {
                if (isset($entryByPayment[$paymentId])) {
                    $wanted['payment:' . $paymentId] = ['invoice' => $invoice, 'entry' => $entryByPayment[$paymentId], 'amount' => $amount, 'key' => 'payment:' . $paymentId];
                }
            }
            $target = [] === $wanted ? null : $wanted[array_key_first($wanted)]['entry'];
            foreach ($existing[$id] ?? [] as $key => $link) {
                $entry = $link->getEntry();
                if (isset($wanted[$key]) && $entry->getId() === $wanted[$key]['entry']->getId() && $link->getAllocatedAmountMinorUnits() === $wanted[$key]['amount']) {
                    unset($wanted[$key]);
                } elseif (self::REST === $key && $rest > 0 && $entry->getAmount()->minorUnits() === $rest && $entry->getBookingDate()->format('Y-m-d') === $row['booking_date']
                    && \in_array($entry->getReviewStatus(), [ReviewStatus::Proposed, ReviewStatus::Confirmed], true)) {
                    $target ??= $entry;
                    $rest = 0;
                } else {
                    $links['remove'][] = $link;
                    if (self::REST === $key && ReviewStatus::Rejected !== $entry->getReviewStatus()) {
                        $links['withdraw'][] = $entry;
                    }
                }
            }
            array_push($links['add'], ...array_values($wanted));
            if (null !== $target && !isset($mappings['rechnung'][$id][$row['source_sha256']])) {
                $links['map'][] = ['invoice' => $invoice, 'entry' => $target, 'hash' => $row['source_sha256']];
            }
            if ($rest > 0) {
                $open[] = ['invoice' => $invoice, 'hash' => $row['source_sha256'], 'open' => Money::fromMinorUnits($rest)];
            } elseif ($rest < 0) {
                $unclear[] = ['type' => 'invoice', 'id' => $id, 'reason' => 'Die Zahlungen sind höher als der Rechnungsbetrag.'];
            }
        }

        $entries = $this->entityManager->getRepository(AccountingEntry::class)->findBy(['period' => $period], ['bookingDate' => 'ASC', 'id' => 'ASC']);
        $proven = $this->evidence->proven($entries);
        $changedEntries = array_map(static fn (array $row): ?int => $row['entry']->getId(), $changed);
        $rows = [];
        foreach ($entries as $entry) {
            $id = (int) $entry->getId();
            $paymentId = $origins[$id]['zahlung'] ?? null;
            $invoiceId = null === $paymentId ? ($origins[$id]['rechnung'] ?? null) : null;
            $payment = $payments[$paymentId ?? 0] ?? null;
            $invoice = $invoices[$invoiceId ?? 0] ?? null;
            $rows[] = [
                'entry' => $entry,
                'kind' => $this->kind($entry),
                'payment' => $payment,
                'invoice' => $invoice,
                'proven' => $proven[$id] ?? [],
                'complete' => EntryEvidenceCheck::isComplete($proven[$id] ?? []),
                'state' => match (true) {
                    (null !== $paymentId && null === $payment) || (null !== $invoiceId && null === $invoice) => 'gone',
                    \in_array($id, $changedEntries, true) => 'changed',
                    default => 'current',
                },
            ];
        }

        return ['unclear' => $unclear, 'payments' => $new, 'changed' => $changed, 'invoices' => $open, 'entries' => $rows, 'links' => $links];
    }

    public function kind(AccountingEntry $entry): ?EntryKind
    {
        return match ($entry->getCategory()) {
            AccountingCategory::OperatingCost => EntryKind::Cost,
            AccountingCategory::Income => EntryKind::Income,
            AccountingCategory::Reserve => EntryKind::Reserve,
            AccountingCategory::Transfer => EntryKind::Transfer,
            default => null,
        };
    }

    /** A preselection only; the person taking the payment over decides. */
    private function suggest(Zahlung $payment): ?EntryKind
    {
        if (Zahlungskategorie::NAME_UMBUCHUNG === $payment->getHauptkategorie()?->getName()) {
            return EntryKind::Transfer;
        }
        $type = $payment->getKostenkonto()?->getKategorisierungsTyp();
        if (null !== $type && KategorisierungsTyp::EINNAHMEN !== $type) {
            return EntryKind::Cost;
        }

        return (float) $payment->getBetrag() > 0 ? EntryKind::Income : null;
    }

    /**
     * @template T of Zahlung|Rechnung
     *
     * @param class-string<T> $class
     * @param list<int>       $ids
     *
     * @return array<int, T>
     */
    private function byId(string $class, array $ids): array
    {
        $found = [];
        foreach ([] === $ids ? [] : $this->entityManager->getRepository($class)->findBy(['id' => $ids]) as $source) {
            $found[(int) $source->getId()] = $source;
        }

        return $found;
    }
}
