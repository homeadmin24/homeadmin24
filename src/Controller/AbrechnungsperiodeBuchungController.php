<?php

declare(strict_types=1);

namespace App\Controller;

use App\Accounting\Exception\PeriodTakeoverConflict;
use App\Accounting\Value\AccountingPeriodReadiness;
use App\Accounting\Value\AccountingPeriodStatus;
use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\EntryKind;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Dokument;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\PeriodTakeoverReader;
use App\Service\Accounting\PeriodTakeoverService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Takes payments and invoices of a period over as entries, records evidence and confirms them. */
#[Route('/abrechnungsperioden/{id}/buchungen', requirements: ['id' => '\d+'])]
final class AbrechnungsperiodeBuchungController extends AbstractController
{
    public function __construct(
        private readonly WegMembershipAccess $wegAccess,
        private readonly PeriodTakeoverService $takeover,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('', name: 'app_abrechnungsperiode_buchungen', methods: ['GET'])]
    public function index(AccountingPeriod $period, PeriodTakeoverReader $reader, AccountingPeriodReadiness $readiness): Response
    {
        $weg = $period->getWeg();
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Read);
        $closed = AccountingPeriodStatus::Closed === $period->getStatus();

        return $this->render('abrechnungsperiode/buchungen.html.twig', [
            'period' => $period,
            'state' => $reader->read($period),
            'blockers' => $closed ? [] : $readiness->blockers($period),
            'editable' => !$closed && \in_array($weg->getId(), $this->wegAccess->writableWegIds(), true),
            'kinds' => EntryKind::cases(),
            'documents' => $this->entityManager->getRepository(Dokument::class)->findBy(['weg' => $weg], ['id' => 'DESC']),
        ]);
    }

    #[Route('', name: 'app_abrechnungsperiode_buchungen_action', methods: ['POST'])]
    public function change(Request $request, AccountingPeriod $period): Response
    {
        $this->wegAccess->assertAllowed($period->getWeg(), AccountingPermission::Write);
        if (!$this->isCsrfTokenValid('abrechnungsperiode_' . $period->getId(), $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungültiges CSRF-Token.');
        } else {
            try {
                $this->addFlash('success', $this->run($request, $period));
            } catch (PeriodTakeoverConflict $conflict) {
                $this->addFlash('error', $conflict->getMessage());
            } catch (\DomainException) {
                $this->addFlash('error', 'Die Buchungen wurden inzwischen geändert. Bitte die Seite neu laden.');
            }
        }

        return $this->redirectToRoute('app_abrechnungsperiode_buchungen', ['id' => $period->getId()], Response::HTTP_SEE_OTHER);
    }

    private function run(Request $request, AccountingPeriod $period): string
    {
        $entries = $this->ids($request, 'buchungen');
        $action = $request->request->getString('aktion');
        // Buttons next to a single entry carry its ID.
        [$action, $entry] = array_pad(explode(':', $action, 2), 2, '');

        return match ($action) {
            'uebernehmen' => \sprintf('Als Buchung übernommen: %d', $this->takeover->take($period, $this->kinds($request), $this->ids($request, 'rechnungen'))),
            'aktualisieren' => \sprintf('Aktualisiert: %d', $this->takeover->refresh($period, $this->ids($request, 'zahlungen'))),
            'bankauszug' => $this->counted('Im Bankauszug gefunden', $this->takeover->proveByBankExport($period, $entries), $entries),
            'nachweis' => $this->counted('Nachweis gespeichert', $this->proveManually($request, $period, $entries), $entries),
            'bestaetigen' => $this->counted('Bestätigt', $this->takeover->confirm($period, $entries), $entries),
            'zurueckweisen' => $this->reject($request, $period, (int) $entry),
            'vorschlagen' => $this->propose($request, $period, (int) $entry),
            default => throw new PeriodTakeoverConflict('Unbekannte Aktion.'),
        };
    }

    /** @param list<int> $entries */
    private function proveManually(Request $request, AccountingPeriod $period, array $entries): int
    {
        if (!$request->request->getBoolean('verglichen')) {
            throw new PeriodTakeoverConflict('Bitte bestätigen, dass Betrag und Datum verglichen wurden.');
        }
        $documentId = $request->request->getInt('dokument');
        $document = 0 === $documentId ? null : $this->entityManager->find(Dokument::class, $documentId);
        if (0 !== $documentId && null === $document) {
            throw new PeriodTakeoverConflict('Das Dokument wurde nicht gefunden.');
        }

        return $this->takeover->proveManually($period, $entries, $document, $request->request->getString('fundstelle'));
    }

    private function reject(Request $request, AccountingPeriod $period, int $entry): string
    {
        $this->takeover->reject($period, $entry, $this->reason($request, $entry));

        return \sprintf('Buchung %d wurde zurückgewiesen.', $entry);
    }

    private function propose(Request $request, AccountingPeriod $period, int $entry): string
    {
        $kind = EntryKind::tryFrom((string) ($request->request->all('neue_art')[$entry] ?? '')) ?? throw new PeriodTakeoverConflict('Bitte die Art der Buchung wählen.');
        $this->takeover->propose($period, $entry, $kind, $this->reason($request, $entry));

        return \sprintf('Buchung %d muss neu bestätigt werden.', $entry);
    }

    private function reason(Request $request, int $entry): string
    {
        $reason = mb_trim((string) ($request->request->all('grund')[$entry] ?? ''));
        if ('' === $reason || mb_strlen($reason) > 1000) {
            throw new PeriodTakeoverConflict('Bitte einen Grund mit höchstens 1000 Zeichen angeben.');
        }

        return $reason;
    }

    /** @return array<int, EntryKind> */
    private function kinds(Request $request): array
    {
        $chosen = $request->request->all('art');
        $kinds = [];
        foreach ($this->ids($request, 'zahlungen') as $id) {
            $kinds[$id] = EntryKind::tryFrom((string) ($chosen[$id] ?? '')) ?? throw new PeriodTakeoverConflict(\sprintf('Bitte für Zahlung %d eine Art wählen.', $id));
        }

        return $kinds;
    }

    /** @param list<int> $selected */
    private function counted(string $label, int $done, array $selected): string
    {
        return \sprintf('%s: %d von %d ausgewählten Buchungen', $label, $done, \count($selected));
    }

    /** @return list<int> */
    private function ids(Request $request, string $field): array
    {
        return array_values(array_unique(array_map(intval(...), array_filter($request->request->all($field), is_numeric(...)))));
    }
}
